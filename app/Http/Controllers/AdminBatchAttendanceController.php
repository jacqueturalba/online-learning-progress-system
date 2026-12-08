<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Models\ZoomAttendanceOccurrence;
use App\Models\ZoomAttendanceOccurrenceStudent;
use App\Models\ZoomAttendanceRecord;
use App\Models\ZoomAttendanceSetting;
use App\Models\ZoomBatch;
use App\Models\ZoomBatchMembership;
use App\Services\ReportXlsxExporter;
use App\Services\ZoomAttendanceClassifier;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Validation\ValidationException;

class AdminBatchAttendanceController extends Controller
{
    public function settings()
    {
        $settings = ZoomAttendanceSetting::query()->first() ?? ZoomAttendanceSetting::query()->create([]);
        return response()->json(['settings' => $settings]);
    }

    public function updateSettings(Request $request)
    {
        $data = $request->validate(['present_threshold' => ['required','integer','min:1','max:100'], 'late_threshold' => ['required','integer','min:0','max:99']]);
        if ($data['present_threshold'] <= $data['late_threshold']) throw ValidationException::withMessages(['present_threshold' => 'Present threshold must be higher than Late threshold.']);
        $settings = ZoomAttendanceSetting::query()->first() ?? new ZoomAttendanceSetting();
        $settings->fill($data)->save();
        return response()->json(['settings' => $settings, 'message' => 'Thresholds saved. Historical attendance was not recalculated.']);
    }

    public function index(Request $request, ReportXlsxExporter $exporter)
    {
        $filters = $request->validate(['batch_id' => ['nullable','integer','exists:zoom_batches,id'], 'date_from' => ['nullable','date_format:Y-m-d'], 'date_to' => ['nullable','date_format:Y-m-d'], 'page' => ['nullable','integer','min:1'], 'per_page' => ['nullable','integer',\Illuminate\Validation\Rule::in([25,50,100,500])], 'format' => ['nullable','in:xlsx,csv']]);
        $batches = ZoomBatch::withTrashed()->withCount(['memberships as student_count'])->orderBy('name')->get(['id','name','status','deleted_at','start_date','end_date']);
        $settings = ZoomAttendanceSetting::query()->first() ?? ZoomAttendanceSetting::query()->create([]);
        $batch = isset($filters['batch_id']) ? ZoomBatch::withTrashed()->findOrFail($filters['batch_id']) : null;
        if ($batch?->start_date && (isset($filters['date_from']) || isset($filters['date_to']))) {
            $filters['date_from'] = max($filters['date_from'] ?? $batch->start_date->toDateString(), $batch->start_date->toDateString());
            $latest = $batch->end_date?->toDateString() ?? now()->toDateString();
            $filters['date_to'] = min($filters['date_to'] ?? $latest, $latest);
            if ($filters['date_to'] < $filters['date_from']) throw ValidationException::withMessages(['date_to' => 'The selected period does not overlap this batch.']);
        }
        if (($filters['date_from'] ?? null) && ($filters['date_to'] ?? null) && $filters['date_to'] < $filters['date_from']) throw ValidationException::withMessages(['date_to' => 'The end date must be on or after the start date.']);
        $occurrences = $batch ? ZoomAttendanceOccurrence::query()->whereHas('session', fn ($q) => $q->where('zoom_batch_id', $batch->id))
            ->when($filters['date_from'] ?? null, fn ($query, $date) => $query->whereDate('started_at', '>=', $date))
            ->when($filters['date_to'] ?? null, fn ($query, $date) => $query->whereDate('started_at', '<=', $date))
            ->with('session:id,title,zoom_batch_id')->orderBy('started_at')->orderBy('id')->get() : collect();
        $page = max(1, (int) ($filters['page'] ?? 1));
        $membershipQuery = $batch ? ZoomBatchMembership::query()->where('zoom_batch_id', $batch->id) : null;
        $membershipTotal = $membershipQuery ? (clone $membershipQuery)->distinct()->count('student_id') : 0;
        if (($filters['format'] ?? null) === 'xlsx') {
            $memberships = $membershipQuery?->with('student.enrollmentForms')->orderBy('joined_at')->get()->unique('student_id') ?? collect();
        } else {
            $studentPage = $membershipQuery
                ? (clone $membershipQuery)->select('student_id')->distinct()->orderBy('student_id')->paginate((int) ($filters['per_page'] ?? 25))->withQueryString()
                : new LengthAwarePaginator([], 0, (int) ($filters['per_page'] ?? 25), $page, ['path' => $request->url(), 'query' => $request->query()]);
            $studentIds = $studentPage->getCollection()->pluck('student_id');
            $memberships = $studentIds->isEmpty() ? collect() : ZoomBatchMembership::query()->with('student.enrollmentForms')
                ->where('zoom_batch_id', $batch->id)->whereIn('student_id', $studentIds)->orderBy('joined_at')->get()->unique('student_id');
        }
        $codeSummaries = $occurrences->isNotEmpty() ? ZoomAttendanceOccurrenceStudent::query()->whereIn('occurrence_id', $occurrences->pluck('id'))
            ->select('occurrence_id', 'attendance_code')->selectRaw('COUNT(*) as amount')->groupBy('occurrence_id', 'attendance_code')->get()->groupBy('occurrence_id') : collect();
        $codesQuery = $occurrences->isNotEmpty() ? ZoomAttendanceOccurrenceStudent::query()->whereIn('occurrence_id', $occurrences->pluck('id')) : null;
        if ($codesQuery && ($filters['format'] ?? null) !== 'xlsx') $codesQuery->whereIn('student_id', $memberships->pluck('student_id'));
        $codes = $codesQuery ? $codesQuery->get()->keyBy(fn ($row) => $row->occurrence_id.'|'.$row->student_id) : collect();
        $meetingColumns = $occurrences->map(fn ($occurrence) => [
            'id' => $occurrence->id, 'uuid' => $occurrence->meeting_uuid, 'meeting' => $occurrence->session?->title,
            'started_at' => $occurrence->started_at, 'duration_seconds' => $occurrence->duration_seconds,
            'participants_detected' => $occurrence->participants_detected, 'synced_at' => $occurrence->synced_at,
            'sync_status' => $occurrence->sync_status, 'summary' => $this->summaryFor($occurrence->id, $codeSummaries),
        ])->values();
        $rows = $memberships->map(function (ZoomBatchMembership $membership) use ($occurrences, $codes, $batch): array {
            $student = $membership->student;
            $form = $student->enrollmentForms->sortByDesc('revision')->first();
            $attendance = [];
            foreach ($occurrences as $occurrence) {
                $entry = $codes->get($occurrence->id.'|'.$student->id);
                $attendance['occurrence_'.$occurrence->id] = $entry?->attendance_code;
            }
            return ['batch_no' => $batch->name, 'id_no' => $student->id, 'student_id' => $student->id, 'student_name' => $student->name,
                'gender' => data_get($form?->data, 'gender', '—'), 'birthday' => data_get($form?->data, 'birthday', '—'), 'pseudocode' => $student->pseudocode,
                ...$attendance];
        })->values();

        if (in_array(($filters['format'] ?? null), ['xlsx', 'csv'], true)) {
            abort_unless($batch, 422, 'Select a batch before exporting.');
            $columns = [
                ['key' => 'batch_no', 'label' => 'Batch No.'], ['key' => 'id_no', 'label' => 'ID No.'], ['key' => 'student_name', 'label' => 'Name'],
                ['key' => 'gender', 'label' => 'Gender'], ['key' => 'birthday', 'label' => 'Birthday'], ['key' => 'pseudocode', 'label' => 'Pseudocode'],
            ];
            foreach ($meetingColumns as $column) $columns[] = ['key' => 'occurrence_'.$column['id'], 'label' => $column['started_at'] ? $column['started_at']->format('Y-m-d H:i') : 'Occurrence'];
            $summary = [];
            foreach ($meetingColumns as $column) foreach ($column['summary'] as $code => $count) $summary[''.$column['started_at'].' · '.$code] = $count;
            if ($filters['format'] === 'csv') return app(\App\Services\ReportCsvExporter::class)->download('batch-meeting-attendance.csv', $columns, $rows);
            return $exporter->download('batch-meeting-attendance.xlsx', 'Batch Meeting Attendance', $columns, $rows, ['Batch' => $batch->name, 'From' => $filters['date_from'] ?? 'All', 'To' => $filters['date_to'] ?? 'All'], $summary);
        }

        $pageRows = new LengthAwarePaginator($rows, $membershipTotal, 25, $page, ['path' => $request->url(), 'query' => $request->query()]);
        return response()->json(['batches' => $batches, 'batch' => $batch ? ['id' => $batch->id, 'name' => $batch->name, 'start_date' => $batch->start_date?->toDateString(), 'end_date' => $batch->end_date?->toDateString()] : null,
            'occurrences' => $meetingColumns, 'rows' => $pageRows, 'settings' => $settings]);
    }

    private function summaryFor(int $occurrenceId, $codes): array
    {
        $summary = ['O' => 0, 'X' => 0, 'L' => 0, 'M' => 0, 'Review' => 0];
        foreach ($codes->get($occurrenceId, collect()) as $row) if (isset($summary[$row->attendance_code])) $summary[$row->attendance_code] = (int) $row->amount;
        return $summary;
    }

    public function updateManual(Request $request, ZoomAttendanceOccurrence $occurrence, User $student)
    {
        $data = $request->validate(['attendance_code' => ['required','in:M']]);
        $batchId = $occurrence->session?->zoom_batch_id;
        abort_unless($batchId && ZoomBatchMembership::query()->where('zoom_batch_id', $batchId)->where('student_id', $student->id)->exists(), 404);
        $attendance = ZoomAttendanceOccurrenceStudent::query()->firstOrNew(['occurrence_id' => $occurrence->id, 'student_id' => $student->id]);
        $attendance->fill(['attendance_code' => $data['attendance_code'], 'is_manual' => true, 'updated_by' => $request->user()->id, 'manually_updated_at' => now()])->save();
        return response()->json(['attendance' => $attendance->fresh(), 'message' => 'Attendance marked as make-up / catch-up.']);
    }

    public function recalculate(Request $request, ZoomAttendanceClassifier $classifier)
    {
        $data = $request->validate(['batch_id' => ['nullable','integer','exists:zoom_batches,id']]);
        $occurrences = ZoomAttendanceOccurrence::query()->whereHas('session', fn ($q) => $q->when(isset($data['batch_id']), fn ($query) => $query->where('zoom_batch_id', $data['batch_id'])))->get();
        foreach ($occurrences as $occurrence) $classifier->classify($occurrence, true);
        return response()->json(['recalculated_occurrences' => $occurrences->count(), 'message' => 'Attendance recalculated using current thresholds. Manual M overrides were cleared.']);
    }
}
