<?php

namespace App\Http\Controllers;

use App\Models\Category;
use App\Models\ZoomBatch;
use App\Models\ZoomSession;
use Carbon\Carbon;
use Illuminate\Database\Query\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use App\Services\ReportXlsxExporter;
use App\Support\HistoricalBatchScope;
use Illuminate\Validation\ValidationException;

class AdminReportController extends Controller
{
    private const REPORTS = ['lesson_completion', 'student_completion', 'category_progress', 'realizations', 'pace_report', 'transfers', 'meeting_attendance', 'members'];

    public function __invoke(Request $request)
    {
        $filters = $request->validate([
            'report' => ['required', 'string', 'in:'.implode(',', self::REPORTS)],
            'category_id' => ['nullable', 'integer', 'exists:categories,id'],
            'batch_id' => ['nullable', 'string', 'regex:/^(none|[1-9][0-9]*)$/'],
            'batch_basis' => ['nullable', 'in:current,activity'],
            'meeting_id' => ['nullable', 'integer', 'min:1'],
            'occurrence_uuid' => ['nullable', 'string', 'max:191'],
            'date_from' => ['nullable', 'date_format:Y-m-d'],
            'date_to' => ['nullable', 'date_format:Y-m-d'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', \Illuminate\Validation\Rule::in([25, 50, 100, 500])],
            'format' => ['nullable', 'in:xlsx,csv'],
            'status' => ['nullable', 'in:all,matched,unmatched'],
            'pace_group' => ['nullable', 'string', 'max:16'],
            'search' => ['nullable', 'string', 'max:120'],
            'columns' => ['nullable', 'string', 'max:1000'],
            'pace_filter' => ['nullable', 'in:A,B,C,D,not_started,no_access'],
            'sort' => ['nullable', 'in:student_name,completed_lessons,progress_percentage,last_activity,pace_group,pace_status'],
            'direction' => ['nullable', 'in:asc,desc'],
            'member_group' => ['nullable', 'string', 'max:100'],
            'member_region' => ['nullable', 'string', 'max:100'],
        ]);

        if (isset($filters['pace_group']) && $filters['pace_group'] !== 'none'
            && ! DB::table('pace_groups')->where('code', $filters['pace_group'])->exists()) {
            throw ValidationException::withMessages(['pace_group' => 'Choose a valid pace group or No Pace Group.']);
        }

        if (isset($filters['batch_basis']) && ! $this->supportsBatchBasis($filters['report'])) {
            throw ValidationException::withMessages(['batch_basis' => 'This report only supports its report-specific batch basis.']);
        }
        if ($this->supportsBatchBasis($filters['report'])) {
            $filters['batch_basis'] ??= $this->defaultBatchBasis($filters['report']);
        }

        if (($filters['batch_basis'] ?? null) === 'activity') {
            $this->constrainBatchDateRange($filters);
        }
        if (($filters['date_from'] ?? null) && ($filters['date_to'] ?? null) && $filters['date_to'] < $filters['date_from']) {
            throw ValidationException::withMessages(['date_to' => 'The end date must be on or after the start date.']);
        }

        if ($filters['report'] === 'transfers') {
            return app(AdminTransferAnalysisController::class)->index($request);
        }

        if ($filters['report'] === 'pace_report') {
            $data = app(\App\Services\PaceReportService::class)->report($request->user(), false, $filters);
            $columns = [
                ['key' => 'student_name', 'label' => 'Student'], ['key' => 'student_id', 'label' => 'Student ID', 'type' => 'number'],
                ['key' => 'pseudocode', 'label' => 'Pseudocode'], ['key' => 'batch_name', 'label' => 'Current batch'],
                ['key' => 'completed_lessons', 'label' => 'Completed lessons', 'type' => 'number'],
                ['key' => 'progress_percentage', 'label' => 'Progress percent', 'type' => 'number'],
                ['key' => 'pace_status', 'label' => 'Pace group'], ['key' => 'period_completed_lessons', 'label' => 'Completed in date range', 'type' => 'number'],
                ['key' => 'last_activity', 'label' => 'Last activity in date range', 'type' => 'date'], ['key' => 'historical_last_activity', 'label' => 'Historical last activity', 'type' => 'date'],
            ];
            if (($filters['format'] ?? null) === 'csv') return app(\App\Services\ReportCsvExporter::class)->download('pace-report.csv', $columns, $data['all_rows']);
            if (($filters['format'] ?? null) === 'xlsx') return app(ReportXlsxExporter::class)->download('pace-report.xlsx', 'Pace Report', $columns, $data['all_rows'], [
                'Batch ID' => $filters['batch_id'] ?? 'All', 'Pace filter' => $filters['pace_filter'] ?? 'All',
                'Search' => $filters['search'] ?? 'All', 'From' => $filters['date_from'] ?? 'All', 'To' => $filters['date_to'] ?? 'All',
            ], $data['summary']);
            return response()->json(['report' => 'pace_report', 'rows' => $data['rows'], 'summary' => $data['summary'],
                'filters' => ['batches' => $data['batches'], 'categories' => [], 'lessons' => [], 'pace_groups' => []]]);
        }

        if ($filters['report'] === 'meeting_attendance') {
            $attendance = $this->meetingAttendance($filters);
            if (($filters['format'] ?? null) === 'csv') return app(\App\Services\ReportCsvExporter::class)->download('meeting-attendance.csv', $this->attendanceColumns(), $attendance['rows']);
            if (($filters['format'] ?? null) === 'xlsx') {
                $summary = [
                    'Meeting occurrences' => $attendance['occurrence_count'],
                    'Matched participant records' => $attendance['matched_count'],
                    'Unmatched participant records' => $attendance['unmatched_count'],
                    'Total attendance duration' => $this->durationText($attendance['total_duration_seconds']),
                ];
                foreach ($attendance['meeting_summaries'] as $meeting) {
                    $date = $meeting['occurrence_date']?->format('Y-m-d H:i') ?? 'Date not set';
                    $summary['Meeting: '.$meeting['meeting_title'].' · '.$date] = 'Batch: '.$meeting['batch_name'].'; matched: '.$meeting['matched'].'; unmatched: '.$meeting['unmatched'].'; duration: '.$this->durationText($meeting['duration_seconds']);
                }
                foreach ($attendance['batch_summaries'] as $batch) {
                    $summary['Batch: '.$batch['batch_name']] = 'Occurrences: '.$batch['occurrences'].'; matched: '.$batch['matched'].'; unmatched: '.$batch['unmatched'].'; duration: '.$this->durationText($batch['duration_seconds']);
                }
                return app(ReportXlsxExporter::class)->download('meeting-attendance.xlsx', 'Meeting Attendance', $this->attendanceColumns(), $attendance['rows'], $this->attendanceFilterLabels($filters), $summary);
            }
            $page = max(1, (int) ($filters['page'] ?? 1));
            $pageRows = new LengthAwarePaginator($attendance['rows']->forPage($page, 25)->values(), $attendance['rows']->count(), 25, $page, ['path' => $request->url(), 'query' => $request->query()]);
            return response()->json([
                'report' => $filters['report'], 'rows' => $pageRows,
                'filters' => $this->filterOptions($filters),
                'attendance_summary' => [
                    'occurrence_count' => $attendance['occurrence_count'],
                    'matched_count' => $attendance['matched_count'],
                    'unmatched_count' => $attendance['unmatched_count'],
                    'total_duration_seconds' => $attendance['total_duration_seconds'],
                    'batches' => $attendance['batch_summaries'],
                    'meetings' => $attendance['meeting_summaries'],
                ],
            ]);
        }

        if ($filters['report'] === 'members') {
            $members = DB::table('users')->where('role', 'member')
                ->when(trim((string) ($filters['search'] ?? '')) !== '', function ($query) use ($filters): void {
                    $term = '%'.trim($filters['search']).'%';
                    $query->where(fn ($search) => $search->where('name', 'like', $term)->orWhere('email', 'like', $term)->orWhere('serial_no', 'like', $term));
                })
                ->when(isset($filters['member_group']), function ($query) use ($filters): void {
                    $filters['member_group'] === 'none' ? $query->where(fn ($q) => $q->whereNull('user_group')->orWhere('user_group', '')) : $query->where('user_group', $filters['member_group']);
                })
                ->when(isset($filters['member_region']), function ($query) use ($filters): void {
                    $filters['member_region'] === 'none' ? $query->where(fn ($q) => $q->whereNull('region')->orWhere('region', '')) : $query->where('region', $filters['member_region']);
                })
                ->orderBy('name')->orderBy('id')->select(['id', 'name', 'email', 'serial_no', 'created_at'])
                ->selectRaw("COALESCE(NULLIF(user_group, ''), '—') as user_group, COALESCE(NULLIF(region, ''), '—') as region")
                ->selectSub(DB::table('users as students')->selectRaw('COUNT(*)')->whereColumn('students.referred_by_member_id', 'users.id')->where('students.is_learner', true), 'invited_students');
            $memberColumns = [
                ['key' => 'name', 'label' => 'Member'], ['key' => 'email', 'label' => 'Email'], ['key' => 'serial_no', 'label' => 'Member serial'],
                ['key' => 'user_group', 'label' => 'Group'], ['key' => 'region', 'label' => 'Region'],
                ['key' => 'invited_students', 'label' => 'Invited students', 'type' => 'number'], ['key' => 'created_at', 'label' => 'Created', 'type' => 'date'],
            ];
            if (($filters['format'] ?? null) === 'csv') return app(\App\Services\ReportCsvExporter::class)->download('members.csv', $memberColumns, $members->get());
            if (($filters['format'] ?? null) === 'xlsx') return app(ReportXlsxExporter::class)->download('members.xlsx', 'Members', $memberColumns, $members->get());
            $groups = DB::table('users')->where('role', 'member')->whereNotNull('user_group')->where('user_group', '<>', '')->distinct()->orderBy('user_group')->pluck('user_group')->values();
            $regions = DB::table('users')->where('role', 'member')->whereNotNull('region')->where('region', '<>', '')->distinct()->orderBy('region')->pluck('region')->values();
            return response()->json(['report' => 'members', 'rows' => $members->paginate((int) ($filters['per_page'] ?? 25))->withQueryString(), 'filters' => ['categories' => [], 'batches' => [], 'lessons' => [], 'meetings' => [], 'pace_groups' => [], 'member_groups' => $groups, 'member_regions' => $regions]]);
        }

        $query = match ($filters['report']) {
            'lesson_completion' => $this->lessonCompletion($filters),
            'student_completion' => $this->studentCompletion($filters),
            'category_progress' => $this->categoryProgress($filters),
            'realizations' => $this->realizations($filters),
            default => abort(404),
        };

        $exportColumns = $this->exportColumns($filters);
        if (($filters['format'] ?? null) === 'csv') return app(\App\Services\ReportCsvExporter::class)->download($filters['report'].'.csv', $exportColumns, $query->get());
        if (($filters['format'] ?? null) === 'xlsx') {
            return app(ReportXlsxExporter::class)->download($filters['report'].'.xlsx', $this->reportTitle($filters['report']), $exportColumns, $query->get(), $this->reportFilterLabels($filters));
        }

        return response()->json([
            'report' => $filters['report'],
            'rows' => $query->paginate((int) ($filters['per_page'] ?? 25))->withQueryString(),
            'transfer_summary' => null,
            'filters' => $this->filterOptions($filters),
        ]);
    }

    private function lessonCompletion(array $filters)
    {
        $query = DB::table('student_lesson_progress as p')
            ->join('lessons as l', 'l.id', '=', 'p.lesson_id')
            ->join('categories as c', 'c.id', '=', 'l.category_id')
            ->join('users as u', 'u.id', '=', 'p.student_id')
            ->leftJoin('zoom_batch_memberships as current_report_membership', function ($join): void {
                $join->on('current_report_membership.student_id', '=', 'u.id')->where('current_report_membership.status', 'active')
                    ->whereNotExists(function (Builder $newer): void {
                        $newer->selectRaw('1')->from('zoom_batch_memberships as newer_current_report_membership')
                            ->whereColumn('newer_current_report_membership.student_id', 'current_report_membership.student_id')
                            ->where('newer_current_report_membership.status', 'active')
                            ->whereColumn('newer_current_report_membership.id', '>', 'current_report_membership.id');
                    });
            })
            ->leftJoin('zoom_batches as current_report_batch', 'current_report_batch.id', '=', 'current_report_membership.zoom_batch_id')
            ->where('u.is_learner', true)->where('p.is_completed', true)->whereNotNull('p.completed_at');
        HistoricalBatchScope::join($query, 'p.student_id', 'p.completed_at');
        $this->applyCategory($query, $filters, 'l.category_id');
        $this->applyDates($query, $filters, 'p.completed_at');
        $this->applyLearningBatchFilter($query, $filters, 'p.student_id');
        $this->applyProgressFilters($query, $filters, 'lesson_completion');

        return $query->groupBy('l.id', 'l.title', 'l.sort_order', 'l.category_id', 'c.name', 'report_batch_membership.zoom_batch_id', 'report_batch.name', 'current_report_membership.zoom_batch_id', 'current_report_batch.name')
            ->orderBy('c.name')->orderBy('l.sort_order')->orderBy('l.id')
            ->select(['l.id as lesson_id', 'l.title as lesson_title', 'l.category_id', 'c.name as category_name'])
            ->addSelect('report_batch_membership.zoom_batch_id as activity_batch_id')->selectRaw("COALESCE(report_batch.name, 'Unavailable') as activity_batch_name")
            ->addSelect('current_report_membership.zoom_batch_id as current_batch_id')->selectRaw("COALESCE(current_report_batch.name, 'No batch assigned') as current_batch_name")
            ->selectRaw('COUNT(DISTINCT p.student_id) as completed_students')
            ->selectRaw('MAX(p.completed_at) as latest_completion')
            ->orderBy('report_batch.name');
    }

    private function studentCompletion(array $filters)
    {
        $query = DB::table('student_lesson_progress as p')
            ->join('lessons as l', 'l.id', '=', 'p.lesson_id')
            ->join('categories as c', 'c.id', '=', 'l.category_id')
            ->join('users as u', 'u.id', '=', 'p.student_id')
            ->leftJoin('pace_groups as pg', 'pg.code', '=', 'u.pace_group')
            ->where('u.is_learner', true)->where('p.is_completed', true)->whereNotNull('p.completed_at');
        HistoricalBatchScope::join($query, 'p.student_id', 'p.completed_at');
        $this->applyCategory($query, $filters, 'l.category_id');
        $this->applyDates($query, $filters, 'p.completed_at');
        $this->applyLearningBatchFilter($query, $filters, 'u.id');
        $this->applyProgressFilters($query, $filters, 'student_completion');

        return $query->groupBy('u.id', 'u.name', 'u.pseudocode', 'u.pace_group', 'pg.weekly_target', 'report_batch_membership.zoom_batch_id', 'report_batch.name')
            ->orderBy('u.name')->orderBy('u.id')->orderBy('report_batch.name')
            ->select(['u.id as student_id', 'u.name as student_name', 'u.pseudocode', 'u.pace_group', 'pg.weekly_target'])
            ->addSelect('report_batch_membership.zoom_batch_id as activity_batch_id')->selectRaw("COALESCE(report_batch.name, 'Unavailable') as activity_batch_name")
            ->selectSub($this->currentBatchName('u.id'), 'current_batch_name')->selectSub($this->currentBatchId('u.id'), 'current_batch_id')
            ->selectRaw('COUNT(DISTINCT p.lesson_id) as completed_lessons')
            ->selectRaw('MAX(p.completed_at) as last_completion')
            ;
    }

    private function categoryProgress(array $filters)
    {
        $completionCounts = DB::table('student_lesson_progress as lp')
            ->join('lessons as ll', 'll.id', '=', 'lp.lesson_id')
            ->where('lp.is_completed', true)
            ->select('lp.student_id', 'll.category_id')
            ->selectRaw('COUNT(DISTINCT lp.lesson_id) as completed_lessons')
            ->selectRaw('MAX(lp.last_watched_at) as last_activity')
            ->groupBy('lp.student_id', 'll.category_id');

        $query = DB::table('users as u')
            ->crossJoin('categories as c')
            ->leftJoin('student_category_progress as scp', fn ($join) => $join->on('scp.student_id', '=', 'u.id')->on('scp.category_id', '=', 'c.id'))
            ->leftJoin('pace_groups as pg', 'pg.code', '=', 'u.pace_group')
            ->leftJoin('zoom_batch_memberships as report_batch_membership', function ($join): void {
                $join->on('report_batch_membership.student_id', '=', 'u.id')->whereNotNull('scp.started_at')
                    ->whereRaw('report_batch_membership.joined_at <= scp.started_at')
                    ->where(fn ($ended) => $ended->whereNull('report_batch_membership.ended_at')->orWhereRaw('report_batch_membership.ended_at > scp.started_at'));
            })
            ->leftJoin('zoom_batches as report_batch', 'report_batch.id', '=', 'report_batch_membership.zoom_batch_id')
            ->leftJoinSub($completionCounts, 'cc', function ($join): void {
                $join->on('cc.student_id', '=', 'u.id')->on('cc.category_id', '=', 'c.id');
            })
            ->leftJoinSub(DB::table('lessons')->where('is_published', true)->select('category_id')->selectRaw('COUNT(*) as total_lessons')->groupBy('category_id'), 'lt', 'lt.category_id', '=', 'c.id')
            ->where('u.is_learner', true)
            ->where(fn ($eligible) => $eligible->whereExists(fn ($lesson) => $lesson->selectRaw('1')->from('lessons as eligible_lesson')->whereColumn('eligible_lesson.category_id', 'c.id')->where('eligible_lesson.is_published', true))
                ->orWhereExists(fn ($history) => $history->selectRaw('1')->from('student_category_progress as eligible_history')->whereColumn('eligible_history.category_id', 'c.id')));
        $this->applyCategory($query, $filters, 'c.id');
        $this->applyLearningBatchFilter($query, $filters, 'u.id');
        $this->applyProgressFilters($query, $filters, 'category_progress');

        return $query->orderBy('c.sort_order')->orderBy('c.id')->orderBy('u.name')->orderBy('u.id')->orderBy('report_batch.name')
            ->selectRaw('COALESCE(scp.id, -CAST(u.id AS SIGNED) - CAST(c.id AS SIGNED)) as id')
            ->addSelect(['u.id as student_id', 'u.name as student_name', 'u.pseudocode', 'u.pace_group', 'pg.weekly_target', 'c.name as category_name'])
            ->addSelect('report_batch_membership.zoom_batch_id as activity_batch_id')->selectRaw("COALESCE(report_batch.name, 'Unavailable') as activity_batch_name")
            ->selectSub($this->currentBatchName('u.id'), 'current_batch_name')->selectSub($this->currentBatchId('u.id'), 'current_batch_id')
            ->selectRaw('COALESCE(cc.completed_lessons, 0) as completed_lessons')
            ->selectRaw('COALESCE(lt.total_lessons, 0) as total_lessons')
            ->selectRaw('CASE WHEN COALESCE(lt.total_lessons, 0) = 0 THEN 0 ELSE ROUND(COALESCE(cc.completed_lessons, 0) * 100.0 / lt.total_lessons, 1) END as progress_percentage')
            ->addSelect('cc.last_activity')
            ;
    }

    private function realizations(array $filters)
    {
        $query = DB::table('student_realizations as r')
            ->join('users as u', 'u.id', '=', 'r.student_id')
            ->join('lessons as l', 'l.id', '=', 'r.lesson_id')
            ->join('categories as c', 'c.id', '=', 'l.category_id')
            ->where('u.is_learner', true);
        HistoricalBatchScope::join($query, 'r.student_id', 'r.submitted_at');
        $this->applyCategory($query, $filters, 'l.category_id');
        $this->applyDates($query, $filters, 'r.submitted_at');
        $this->applyLearningBatchFilter($query, $filters, 'r.student_id');
        $this->applyProgressFilters($query, $filters, 'realizations');

        return $query->groupBy('c.id', 'c.name', 'l.id', 'l.title', 'u.id', 'u.name', 'u.pseudocode', 'report_batch_membership.zoom_batch_id', 'report_batch.name')
            ->orderBy('c.name')->orderBy('l.title')->orderBy('u.name')->orderBy('u.id')->orderBy('report_batch.name')
            ->select(['c.id as category_id', 'c.name as category_name', 'l.id as lesson_id', 'l.title as lesson_title', 'u.id as student_id', 'u.name as student_name', 'u.pseudocode'])
            ->addSelect('report_batch_membership.zoom_batch_id as activity_batch_id')->selectRaw("COALESCE(report_batch.name, 'Unavailable') as activity_batch_name")
            ->selectSub($this->currentBatchName('u.id'), 'current_batch_name')->selectSub($this->currentBatchId('u.id'), 'current_batch_id')
            ->selectRaw('COUNT(r.id) as realization_count')
            ->selectRaw('MAX(r.submitted_at) as latest_submission')
            ;
    }

    private function filterOptions(array $filters): array
    {
        $sessions = ZoomSession::query()->whereNotNull('zoom_meeting_id')
            ->when(($filters['report'] ?? null) === 'meeting_attendance', fn ($query) => $query->whereHas('attendanceRecords'))
            ->when(! empty($filters['category_id']), fn ($query) => $query->where('category_id', (int) $filters['category_id']))
            ->when(($filters['batch_id'] ?? null) === 'none', fn ($query) => $query->whereNull('zoom_batch_id'))
            ->when(! empty($filters['batch_id']) && $filters['batch_id'] !== 'none', fn ($query) => $query->where('zoom_batch_id', (int) $filters['batch_id']))
            ->with(['zoomBatch', 'attendanceRecords:id,zoom_session_id,zoom_meeting_uuid,raw_data,joined_at'])->orderBy('title')->orderBy('scheduled_at')->get();

        return [
            'categories' => Category::withTrashed()->orderBy('sort_order')->orderBy('id')->get(['id', 'name', 'deleted_at']),
            'batches' => ZoomBatch::withTrashed()->orderBy('name')->get(['id', 'name', 'deleted_at', 'start_date', 'end_date']),
            'meetings' => $sessions->map(fn (ZoomSession $session) => ['id' => $session->id, 'title' => $session->title, 'batch_id' => $session->zoom_batch_id,
                'occurrence_dates' => ($filters['report'] ?? null) === 'meeting_attendance'
                    ? $session->attendanceRecords->map(fn ($record) => data_get($record->raw_data, 'occurrence_start_time') ?: $record->joined_at?->toIso8601String())->filter()->unique()->sort()->values()
                    : [],
                'occurrences' => ($filters['report'] ?? null) === 'meeting_attendance'
                    ? $session->attendanceRecords->groupBy('zoom_meeting_uuid')->map(fn ($records, $uuid) => ['uuid' => $uuid,
                        'started_at' => $records->map(fn ($record) => data_get($record->raw_data, 'occurrence_start_time'))->filter()->first() ?: $records->first()?->joined_at?->toIso8601String()])
                        ->filter(fn ($occurrence) => is_string($occurrence['uuid']) && $occurrence['uuid'] !== '')
                        ->sortBy('started_at')->values()
                    : [],
            ])->values(),
            'pace_groups' => app(AdminPaceGroupController::class)->options(),
        ];
    }

    private function meetingAttendance(array $filters): array
    {
        $query = DB::table('zoom_attendance_records as ar')
            ->join('zoom_sessions as zs', 'zs.id', '=', 'ar.zoom_session_id')
            ->leftJoin('zoom_batches as zb', 'zb.id', '=', 'zs.zoom_batch_id')
            ->leftJoin('categories as cat', 'cat.id', '=', 'zs.category_id')
            ->leftJoin('users as u', 'u.id', '=', 'ar.student_id')
            ->when(! empty($filters['category_id']), fn ($q) => $q->where('zs.category_id', (int) $filters['category_id']))
            ->when($filters['meeting_id'] ?? null, fn ($q, $id) => $q->where('zs.id', $id))
            ->when($filters['occurrence_uuid'] ?? null, fn ($q, $uuid) => $q->where('ar.zoom_meeting_uuid', $uuid))
            ->when(($filters['status'] ?? 'all') === 'matched', fn ($q) => $q->whereIn('ar.match_status', ['matched', 'manually_matched']))
            ->when(($filters['status'] ?? 'all') === 'unmatched', fn ($q) => $q->where('ar.match_status', 'unmatched'))
            ->when($filters['date_from'] ?? null, fn ($q, $date) => $q->where('ar.joined_at', '>=', Carbon::parse($date, config('app.timezone'))->startOfDay()->utc()))
            ->when($filters['date_to'] ?? null, fn ($q, $date) => $q->where('ar.joined_at', '<=', Carbon::parse($date, config('app.timezone'))->endOfDay()->utc()))
            ;

        if (isset($filters['batch_id'])) {
            if (($filters['batch_basis'] ?? 'activity') === 'activity') {
                $filters['batch_id'] === 'none'
                    ? $query->whereNull('zs.zoom_batch_id')
                    : $query->where('zs.zoom_batch_id', (int) $filters['batch_id']);
            } else {
                $query->whereNotNull('ar.student_id');
                $this->applyCurrentBatchFilter($query, $filters['batch_id'], 'ar.student_id');
            }
        }

        $records = $query
            ->select([
                'ar.id', 'ar.zoom_meeting_uuid', 'ar.student_id', 'ar.registrant_id', 'ar.participant_id', 'ar.participant_pseudocode',
                'ar.participant_name', 'ar.participant_email', 'ar.joined_at', 'ar.left_at', 'ar.duration_seconds', 'ar.match_status', 'ar.matching_method', 'ar.raw_data',
                'zs.id as session_id', 'zs.title as meeting_title', 'zs.scheduled_at as meeting_scheduled_at', 'zs.recurrence_config',
                'zs.zoom_batch_id as batch_id', 'zb.name as batch_name', 'zs.category_id', 'cat.name as category_name', 'u.name as student_name', 'u.pseudocode as student_pseudocode',
            ])->selectSub($this->currentBatchName('u.id'), 'current_batch_name')
            ->selectSub($this->currentBatchId('u.id'), 'current_batch_id')
            ->orderBy('zs.id')->orderBy('ar.zoom_meeting_uuid')->orderBy('ar.joined_at')->get();

        $groups = $records->groupBy(function ($record): string {
            $matched = in_array($record->match_status, ['matched', 'manually_matched'], true) && $record->student_id !== null;
            $identity = $matched ? 'student:'.$record->student_id
                : ($record->registrant_id ? 'registrant:'.$record->registrant_id
                    : ($record->participant_id ? 'participant:'.$record->participant_id
                        : ($record->participant_pseudocode ? 'pseudocode:'.$record->participant_pseudocode : 'record:'.$record->id)));
            return $record->session_id.'|'.$record->zoom_meeting_uuid.'|'.$identity;
        });

        $rows = $groups->map(function ($segments): array {
            $first = $segments->first();
            $occurrenceStart = data_get(json_decode((string) $first->raw_data, true) ?: [], 'occurrence_start_time');
            $startValue = $occurrenceStart ?: $first->joined_at;
            $start = $startValue ? Carbon::parse($startValue, config('app.timezone'))->timezone(config('app.timezone')) : null;
            $schedule = $this->meetingSchedule($first->meeting_scheduled_at, $first->recurrence_config);
            $joins = $segments->pluck('joined_at')->filter()->map(fn ($value) => Carbon::parse($value));
            $leaves = $segments->pluck('left_at')->filter()->map(fn ($value) => Carbon::parse($value));
            $matched = in_array($first->match_status, ['matched', 'manually_matched'], true) && $first->student_id !== null;
            return [
                'batch_id' => $first->batch_id,
                'batch_name' => $first->batch_name ?: 'No batch assigned',
                'current_batch_id' => $first->current_batch_id,
                'current_batch_name' => $first->student_name ? ($first->current_batch_name ?: 'No batch assigned') : 'Unavailable',
                'category_name' => $first->category_name ?: 'No category assigned',
                'meeting_id' => $first->session_id,
                'meeting_title' => $first->meeting_title,
                'occurrence_uuid' => $first->zoom_meeting_uuid,
                'occurrence_date' => $start,
                'meeting_schedule' => $schedule,
                'student_name' => $matched ? ($first->student_name ?: 'Student') : ($first->participant_name ?: 'Unmatched participant'),
                'participant_name' => $first->participant_name,
                'pseudocode' => $first->participant_pseudocode ?: ($matched ? $first->student_pseudocode : null),
                'attendance_status' => $matched ? 'Matched' : 'Unmatched',
                'matching_method' => $first->matching_method,
                'join_time' => $joins->isNotEmpty() ? $joins->min() : null,
                'leave_time' => $leaves->isNotEmpty() ? $leaves->max() : null,
                'total_duration_seconds' => $segments->sum(fn ($segment) => (int) $segment->duration_seconds),
                'number_of_joins' => $segments->count(),
                'registrant_id' => $first->registrant_id,
                'participant_id' => $first->participant_id,
                'participant_email' => $first->participant_email,
                'segments' => $segments->map(fn ($segment) => ['joined_at' => $segment->joined_at, 'left_at' => $segment->left_at, 'duration_seconds' => (int) $segment->duration_seconds])->values()->all(),
            ];
        })->filter(function ($row) use ($filters): bool {
            if (! $row['occurrence_date'] && (isset($filters['date_from']) || isset($filters['date_to']))) return false;
            $occurrenceDate = $row['occurrence_date']?->timezone(config('app.timezone'))->toDateString();
            return (! isset($filters['date_from']) || $occurrenceDate >= $filters['date_from'])
                && (! isset($filters['date_to']) || $occurrenceDate <= $filters['date_to']);
        })->sortBy(fn ($row) => ($row['occurrence_date']?->timestamp ?? 0).'|'.$row['batch_name'].'|'.$row['student_name'])->values();

        $matchedCount = $rows->where('attendance_status', 'Matched')->count();
        $unmatchedCount = $rows->where('attendance_status', 'Unmatched')->count();
        $batchSummaries = $rows->groupBy(fn ($row) => ($row['batch_id'] ?? 'none').'|'.$row['batch_name'])->map(fn ($items) => [
            'batch_id' => $items->first()['batch_id'], 'batch_name' => $items->first()['batch_name'],
            'occurrences' => $items->groupBy(fn ($row) => $row['meeting_id'].'|'.$row['occurrence_uuid'])->count(),
            'matched' => $items->where('attendance_status', 'Matched')->count(),
            'unmatched' => $items->where('attendance_status', 'Unmatched')->count(),
            'duration_seconds' => $items->sum('total_duration_seconds'),
        ])->values();
        $meetingSummaries = $rows->groupBy(fn ($row) => $row['meeting_id'].'|'.$row['occurrence_uuid'])->map(fn ($items) => [
            'meeting_id' => $items->first()['meeting_id'], 'meeting_title' => $items->first()['meeting_title'],
            'batch_name' => $items->first()['batch_name'], 'occurrence_date' => $items->first()['occurrence_date'],
            'matched' => $items->where('attendance_status', 'Matched')->count(),
            'unmatched' => $items->where('attendance_status', 'Unmatched')->count(),
            'duration_seconds' => $items->sum('total_duration_seconds'),
        ])->values();

        return [
            'rows' => $rows, 'matched_count' => $matchedCount, 'unmatched_count' => $unmatchedCount,
            'occurrence_count' => $rows->groupBy(fn ($row) => $row['meeting_id'].'|'.$row['occurrence_uuid'])->count(),
            'total_duration_seconds' => $rows->sum('total_duration_seconds'),
            'batch_summaries' => $batchSummaries, 'meeting_summaries' => $meetingSummaries,
        ];
    }

    private function meetingSchedule($scheduledAt, $recurrence): string
    {
        if (! $scheduledAt) return 'Schedule not set';
        $recurrence = is_array($recurrence) ? $recurrence : (json_decode((string) $recurrence, true) ?: []);
        $frequency = $recurrence['frequency'] ?? 'one_time';
        $time = Carbon::parse($scheduledAt)->format('H:i');
        if ($frequency === 'one_time') return Carbon::parse($scheduledAt)->format('Y-m-d H:i');
        return ucfirst((string) $frequency).' · '.$time.' · '.($recurrence['timezone'] ?? 'Zoom timezone');
    }

    private function attendanceColumns(): array
    {
        return [
            ['key' => 'current_batch_name', 'label' => 'Current batch'], ['key' => 'current_batch_id', 'label' => 'Current batch ID', 'type' => 'number'],
            ['key' => 'batch_name', 'label' => 'Activity batch'], ['key' => 'category_name', 'label' => 'Category'], ['key' => 'batch_id', 'label' => 'Activity batch ID', 'type' => 'number'],
            ['key' => 'meeting_title', 'label' => 'Meeting'], ['key' => 'occurrence_date', 'label' => 'Occurrence date', 'type' => 'date'],
            ['key' => 'meeting_schedule', 'label' => 'Meeting schedule'], ['key' => 'student_name', 'label' => 'Student'], ['key' => 'participant_name', 'label' => 'Zoom participant name'],
            ['key' => 'pseudocode', 'label' => 'Pseudocode'], ['key' => 'attendance_status', 'label' => 'Attendance status'],
            ['key' => 'join_time', 'label' => 'Join time', 'type' => 'date'], ['key' => 'leave_time', 'label' => 'Leave time', 'type' => 'date'],
            ['key' => 'total_duration_seconds', 'label' => 'Total duration', 'type' => 'duration'], ['key' => 'number_of_joins', 'label' => 'Number of joins', 'type' => 'number'],
            ['key' => 'registrant_id', 'label' => 'Zoom registrant ID'],
            ['key' => 'matching_method', 'label' => 'Matching method'],
            ['key' => 'participant_id', 'label' => 'Zoom participant ID'], ['key' => 'participant_email', 'label' => 'Participant email'],
        ];
    }

    private function applyProgressFilters(Builder $query, array $filters, string $report): void
    {
        if (isset($filters['pace_group'])) {
            $query->where(function (Builder $pace) use ($filters): void {
                if ($filters['pace_group'] === 'none') {
                    $pace->whereNull('u.pace_group')->orWhere('u.pace_group', '');
                } else {
                    $pace->where('u.pace_group', $filters['pace_group']);
                }
            });
        }

        $term = trim((string) ($filters['search'] ?? ''));
        if ($term === '') return;
        $like = '%'.mb_strtolower($term).'%';
        $fields = match ($report) {
            'lesson_completion' => ['c.name', 'l.title', 'report_batch.name', 'current_report_batch.name'],
            'student_completion' => ['u.name', 'u.email', 'u.serial_no', 'u.pseudocode', 'c.name', 'l.title', 'report_batch.name'],
            'category_progress' => ['u.name', 'u.email', 'u.serial_no', 'u.pseudocode', 'c.name', 'report_batch.name'],
            'realizations' => ['u.name', 'u.email', 'u.serial_no', 'u.pseudocode', 'c.name', 'l.title', 'report_batch.name'],
            default => [],
        };
        $query->where(function (Builder $search) use ($fields, $like, $report): void {
            foreach ($fields as $field) $search->orWhereRaw("LOWER(COALESCE({$field}, '')) LIKE ?", [$like]);
            if ($report !== 'lesson_completion') {
                $search->orWhereExists(function (Builder $currentBatch) use ($like): void {
                    $currentBatch->selectRaw('1')->from('zoom_batch_memberships as search_membership')
                        ->join('zoom_batches as search_batch', 'search_batch.id', '=', 'search_membership.zoom_batch_id')
                        ->whereColumn('search_membership.student_id', 'u.id')->where('search_membership.status', 'active')
                        ->whereRaw("LOWER(COALESCE(search_batch.name, '')) LIKE ?", [$like]);
                });
            }
            if ($report === 'category_progress') {
                $search->orWhereExists(function (Builder $lessonSearch) use ($like): void {
                    $lessonSearch->selectRaw('1')->from('student_lesson_progress as search_progress')
                        ->join('lessons as search_lesson', 'search_lesson.id', '=', 'search_progress.lesson_id')
                        ->whereColumn('search_progress.student_id', 'u.id')->whereColumn('search_lesson.category_id', 'c.id')
                        ->whereRaw("LOWER(COALESCE(search_lesson.title, '')) LIKE ?", [$like]);
                });
            }
        });
    }

    private function exportColumns(array $filters): array
    {
        $columns = $this->columnsFor($filters['report']);
        if (! in_array($filters['report'], ['student_completion', 'category_progress'], true) || ! isset($filters['columns'])) return $columns;
        $keys = array_values(array_filter(explode(',', $filters['columns']), fn ($key) => $key !== ''));
        $available = array_column($columns, 'key');
        if ($keys === [] || count($keys) !== count(array_unique($keys)) || array_diff($keys, $available)) {
            throw ValidationException::withMessages(['columns' => 'Choose one or more valid report columns.']);
        }
        return array_values(array_map(fn ($key) => $columns[array_search($key, $available, true)], $keys));
    }

    private function columnsFor(string $report): array
    {
        $columns = match ($report) {
            'lesson_completion' => [
                ['key' => 'category_name', 'label' => 'Category'], ['key' => 'lesson_title', 'label' => 'Lesson'],
                ['key' => 'completed_students', 'label' => 'Students completed', 'type' => 'number'], ['key' => 'latest_completion', 'label' => 'Latest completion', 'type' => 'date'],
            ],
            'student_completion' => [
                ['key' => 'pseudocode', 'label' => 'Pseudocode header'], ['key' => 'student_name', 'label' => 'Student'], ['key' => 'pace_group', 'label' => 'Pace group'],
                ['key' => 'weekly_target', 'label' => 'Weekly target', 'type' => 'number'], ['key' => 'completed_lessons', 'label' => 'Lessons completed', 'type' => 'number'], ['key' => 'last_completion', 'label' => 'Last completion', 'type' => 'date'],
            ],
            'category_progress' => [
                ['key' => 'pseudocode', 'label' => 'Pseudocode header'], ['key' => 'student_name', 'label' => 'Student'], ['key' => 'category_name', 'label' => 'Category'],
                ['key' => 'pace_group', 'label' => 'Pace group'], ['key' => 'weekly_target', 'label' => 'Weekly target', 'type' => 'number'],
                ['key' => 'completed_lessons', 'label' => 'Completed', 'type' => 'number'], ['key' => 'total_lessons', 'label' => 'Lessons', 'type' => 'number'],
                ['key' => 'progress_percentage', 'label' => 'Progress percent', 'type' => 'number'], ['key' => 'last_activity', 'label' => 'Last activity', 'type' => 'date'],
            ],
            default => [
                ['key' => 'category_name', 'label' => 'Category'], ['key' => 'lesson_title', 'label' => 'Lesson'], ['key' => 'student_name', 'label' => 'Student'],
                ['key' => 'pseudocode', 'label' => 'Pseudocode'], ['key' => 'realization_count', 'label' => 'Submissions', 'type' => 'number'], ['key' => 'latest_submission', 'label' => 'Latest submission', 'type' => 'date'],
            ],
        };
        $batchColumnPosition = in_array($report, ['student_completion', 'category_progress'], true) ? 1 : 0;
        array_splice($columns, $batchColumnPosition, 0, [
            ['key' => 'current_batch_name', 'label' => 'Current batch'], ['key' => 'current_batch_id', 'label' => 'Current batch ID', 'type' => 'number'],
            ['key' => 'activity_batch_name', 'label' => 'Activity batch'], ['key' => 'activity_batch_id', 'label' => 'Activity batch ID', 'type' => 'number'],
        ]);
        return $columns;
    }

    private function currentBatchName(string $studentColumn): Builder
    {
        return DB::table('zoom_batch_memberships as current_membership')
            ->join('zoom_batches as current_batch', 'current_batch.id', '=', 'current_membership.zoom_batch_id')
            ->whereColumn('current_membership.student_id', $studentColumn)->where('current_membership.status', 'active')
            ->orderByDesc('current_membership.id')->limit(1)->select('current_batch.name');
    }

    private function currentBatchId(string $studentColumn): Builder
    {
        return DB::table('zoom_batch_memberships as current_membership')
            ->whereColumn('current_membership.student_id', $studentColumn)->where('current_membership.status', 'active')
            ->orderByDesc('current_membership.id')->limit(1)->select('current_membership.zoom_batch_id');
    }

    private function reportTitle(string $report): string
    {
        return match ($report) {
            'lesson_completion' => 'Category Lesson Completion', 'student_completion' => 'Student Lesson Completion',
            'category_progress' => 'Category Student Progress', 'realizations' => 'Realization Report', default => 'Admin Report',
        };
    }

    private function reportFilterLabels(array $filters): array
    {
        $labels = ['Category ID' => $filters['category_id'] ?? 'All', 'Batch ID' => $filters['batch_id'] ?? 'All'];
        if (isset($filters['batch_basis'])) $labels['Batch filter based on'] = ucfirst($filters['batch_basis']).' Batch';
        return $labels + [
            'Pace group' => ($filters['pace_group'] ?? null) === 'none' ? 'No Pace Group' : ($filters['pace_group'] ?? 'All'),
            'Search' => $filters['search'] ?? 'All', 'From' => $filters['date_from'] ?? 'All', 'To' => $filters['date_to'] ?? 'All'];
    }

    private function attendanceFilterLabels(array $filters): array
    {
        return ['Category ID' => $filters['category_id'] ?? 'All', 'Batch ID' => $filters['batch_id'] ?? 'All',
            'Batch filter based on' => ucfirst($filters['batch_basis'] ?? 'activity').' Batch', 'Meeting ID' => $filters['meeting_id'] ?? 'All',
            'From' => $filters['date_from'] ?? 'All', 'To' => $filters['date_to'] ?? 'All', 'Attendance status' => $filters['status'] ?? 'all'];
    }

    private function supportsBatchBasis(string $report): bool
    {
        return in_array($report, ['lesson_completion', 'student_completion', 'category_progress', 'realizations', 'meeting_attendance'], true);
    }

    private function defaultBatchBasis(string $report): string
    {
        return in_array($report, ['student_completion', 'category_progress'], true) ? 'current' : 'activity';
    }

    private function applyLearningBatchFilter(Builder $query, array $filters, string $studentColumn): void
    {
        if (! isset($filters['batch_id'])) return;

        if (($filters['batch_basis'] ?? 'activity') === 'activity') {
            HistoricalBatchScope::filter($query, $filters['batch_id']);
            return;
        }

        $this->applyCurrentBatchFilter($query, $filters['batch_id'], $studentColumn);
    }

    private function applyCurrentBatchFilter(Builder $query, string $batchId, string $studentColumn): void
    {
        if ($batchId === 'none') {
            $query->whereNotExists(fn (Builder $membership) => $membership->selectRaw('1')->from('zoom_batch_memberships as current_filter_membership')
                ->whereColumn('current_filter_membership.student_id', $studentColumn)->where('current_filter_membership.status', 'active'));
            return;
        }

        $query->whereExists(fn (Builder $membership) => $membership->selectRaw('1')->from('zoom_batch_memberships as current_filter_membership')
            ->whereColumn('current_filter_membership.student_id', $studentColumn)->where('current_filter_membership.status', 'active')
            ->where('current_filter_membership.zoom_batch_id', (int) $batchId)
            ->whereNotExists(fn (Builder $newer) => $newer->selectRaw('1')->from('zoom_batch_memberships as newer_current_filter_membership')
                ->whereColumn('newer_current_filter_membership.student_id', 'current_filter_membership.student_id')->where('newer_current_filter_membership.status', 'active')
                ->whereColumn('newer_current_filter_membership.id', '>', 'current_filter_membership.id')));
    }

    private function durationText(int $seconds): string
    {
        return sprintf('%02d:%02d:%02d', intdiv($seconds, 3600), intdiv($seconds % 3600, 60), $seconds % 60);
    }

    private function applyCategory(Builder $query, array $filters, string $column): void
    {
        if (isset($filters['category_id'])) {
            $query->where($column, $filters['category_id']);
        }
    }

    private function applyDates(Builder $query, array $filters, string $column): void
    {
        if (isset($filters['date_from'])) {
            $query->where($column, '>=', $filters['date_from'].' 00:00:00');
        }
        if (isset($filters['date_to'])) {
            $query->where($column, '<', Carbon::parse($filters['date_to'])->addDay()->startOfDay());
        }
    }

    private function constrainBatchDateRange(array &$filters): void
    {
        $batchId = $filters['batch_id'] ?? null;
        if (! $batchId || $batchId === 'none' || (! isset($filters['date_from']) && ! isset($filters['date_to']))) return;
        $batch = ZoomBatch::withTrashed()->find((int) $batchId);
        if (! $batch?->start_date) return;
        $from = $filters['date_from'] ?? $batch->start_date->toDateString();
        $latestAllowed = $batch->end_date?->toDateString() ?? Carbon::today(config('app.timezone'))->toDateString();
        $to = $filters['date_to'] ?? $latestAllowed;
        $filters['date_from'] = max($from, $batch->start_date->toDateString());
        $filters['date_to'] = min($to, $latestAllowed);
    }
}
