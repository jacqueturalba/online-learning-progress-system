<?php

namespace App\Http\Controllers;

use App\Models\Category;
use App\Models\ZoomBatch;
use App\Support\CurrentBatchScope;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class MemberReportController extends Controller
{
    public function __invoke(Request $request)
    {
        $filters = $request->validate([
            'report' => ['required', 'in:category_progress,pace_report'], 'category_id' => ['nullable', 'integer', 'exists:categories,id'],
            'batch_id' => ['nullable', 'string', 'regex:/^(none|[1-9][0-9]*)$/'],
            'date_from' => ['nullable', 'date_format:Y-m-d'], 'date_to' => ['nullable', 'date_format:Y-m-d'],
            'page' => ['nullable', 'integer', 'min:1'], 'per_page' => ['nullable', 'integer', \Illuminate\Validation\Rule::in([25, 50, 100, 500])],
            'search' => ['nullable', 'string', 'max:120'], 'pace_filter' => ['nullable', 'in:A,B,C,D,not_started,no_access'],
            'sort' => ['nullable', 'in:student_name,completed_lessons,progress_percentage,last_activity,pace_group,pace_status'],
            'direction' => ['nullable', 'in:asc,desc'], 'format' => ['nullable', 'in:xlsx,csv'],
        ]);
        if (($filters['date_from'] ?? null) && ($filters['date_to'] ?? null) && $filters['date_to'] < $filters['date_from']) {
            throw ValidationException::withMessages(['date_to' => 'The end date must be on or after the start date.']);
        }
        if ($filters['report'] === 'pace_report') {
            $data = app(\App\Services\PaceReportService::class)->report($request->user(), true, $filters);
            $columns = [
                ['key' => 'student_name', 'label' => 'Student'], ['key' => 'student_id', 'label' => 'Student ID', 'type' => 'number'],
                ['key' => 'pseudocode', 'label' => 'Pseudocode'], ['key' => 'batch_name', 'label' => 'Current batch'],
                ['key' => 'completed_lessons', 'label' => 'Completed lessons', 'type' => 'number'],
                ['key' => 'progress_percentage', 'label' => 'Progress percent', 'type' => 'number'],
                ['key' => 'pace_status', 'label' => 'Pace group'], ['key' => 'period_completed_lessons', 'label' => 'Completed in date range', 'type' => 'number'],
                ['key' => 'last_activity', 'label' => 'Last activity in date range', 'type' => 'date'], ['key' => 'historical_last_activity', 'label' => 'Historical last activity', 'type' => 'date'],
            ];
            if (($filters['format'] ?? null) === 'csv') return app(\App\Services\ReportCsvExporter::class)->download('pace-report.csv', $columns, $data['all_rows']);
            if (($filters['format'] ?? null) === 'xlsx') return app(\App\Services\ReportXlsxExporter::class)->download('pace-report.xlsx', 'Pace Report', $columns, $data['all_rows']);
            return response()->json(['report' => 'pace_report', 'rows' => $data['rows'], 'summary' => $data['summary'],
                'filters' => ['batches' => $data['batches'], 'categories' => [], 'lessons' => [], 'pace_groups' => []]]);
        }
        $memberId = (int) $request->user()->id;
        $completion = DB::table('student_lesson_progress as lp')->join('lessons as ll', 'll.id', '=', 'lp.lesson_id')
            ->where('lp.is_completed', true)->select('lp.student_id', 'll.category_id')
            ->selectRaw('COUNT(DISTINCT lp.lesson_id) as completed_lessons')->selectRaw('MAX(lp.last_watched_at) as last_activity')
            ->groupBy('lp.student_id', 'll.category_id');
        $lessonTotals = DB::table('lessons')->select('category_id')->selectRaw('COUNT(*) as total_lessons')->groupBy('category_id');
        $query = DB::table('users as u')->crossJoin('categories as c')
            ->leftJoin('student_category_progress as scp', fn ($join) => $join->on('scp.student_id', '=', 'u.id')->on('scp.category_id', '=', 'c.id'))
            ->leftJoin('pace_groups as pg', 'pg.code', '=', 'u.pace_group')
            ->leftJoinSub($completion, 'cc', fn ($join) => $join->on('cc.student_id', '=', 'scp.student_id')->on('cc.category_id', '=', 'scp.category_id'))
            ->leftJoinSub($lessonTotals, 'lt', 'lt.category_id', '=', 'c.id')
            ->where('u.is_learner', true)->where('u.referred_by_member_id', $memberId)
            ->where(fn ($eligible) => $eligible->whereExists(fn ($lesson) => $lesson->selectRaw('1')->from('lessons as eligible_lesson')->whereColumn('eligible_lesson.category_id', 'c.id')->where('eligible_lesson.is_published', true))
                ->orWhereExists(fn ($history) => $history->selectRaw('1')->from('student_category_progress as eligible_history')->whereColumn('eligible_history.category_id', 'c.id')->whereColumn('eligible_history.student_id', 'u.id')));
        CurrentBatchScope::join($query, 'u.id');
        if (! empty($filters['category_id'])) $query->where('c.id', (int) $filters['category_id']);
        CurrentBatchScope::filter($query, $filters['batch_id'] ?? null);
        if (trim((string) ($filters['search'] ?? '')) !== '') {
            $term = '%'.mb_strtolower(trim($filters['search'])).'%';
            $query->where(fn ($search) => $search->whereRaw("LOWER(COALESCE(u.name,'')) LIKE ?", [$term])->orWhereRaw("LOWER(COALESCE(u.email,'')) LIKE ?", [$term])
                ->orWhereRaw("LOWER(COALESCE(u.pseudocode,'')) LIKE ?", [$term])->orWhereRaw("LOWER(COALESCE(u.serial_no,'')) LIKE ?", [$term])->orWhereRaw("LOWER(COALESCE(c.name,'')) LIKE ?", [$term]));
        }
        $query->orderBy('c.sort_order')->orderBy('c.id')->orderBy('u.name')->orderBy('u.id')
            ->selectRaw('COALESCE(scp.id, u.id * -1 - c.id) as id')->addSelect(['u.id as student_id', 'u.name as student_name', 'u.pseudocode', 'u.pace_group', 'pg.weekly_target', 'c.name as category_name'])
            ->addSelect('report_batch_membership.zoom_batch_id as batch_id')->selectRaw("COALESCE(report_batch.name, 'No batch assigned') as batch_name")
            ->selectRaw('COALESCE(cc.completed_lessons, 0) as completed_lessons')->selectRaw('COALESCE(lt.total_lessons, 0) as total_lessons')
            ->selectRaw('CASE WHEN COALESCE(lt.total_lessons, 0) = 0 THEN 0 ELSE ROUND(COALESCE(cc.completed_lessons, 0) * 100.0 / lt.total_lessons, 1) END as progress_percentage')
            ->addSelect('cc.last_activity');
        $studentIds = DB::table('users')->where('is_learner', true)->where('referred_by_member_id', $memberId)->select('id');
        $categoryIds = DB::table('student_category_progress')->whereIn('student_id', $studentIds)->select('category_id')->distinct();
        $categories = Category::withTrashed()->whereIn('id', $categoryIds)->orderBy('sort_order')->orderBy('id')->get(['id', 'name', 'deleted_at']);
        $batches = ZoomBatch::withTrashed()->whereIn('id', DB::table('zoom_batch_memberships')->whereIn('student_id', $studentIds)->select('zoom_batch_id'))->orderBy('name')->get(['id', 'name', 'deleted_at']);
        if (($filters['format'] ?? null) === 'xlsx') return app(\App\Services\ReportXlsxExporter::class)->download('member-category-progress.xlsx', 'Lesson', [
            ['key' => 'batch_name', 'label' => 'Batch'], ['key' => 'category_name', 'label' => 'Category'], ['key' => 'student_name', 'label' => 'Student'],
            ['key' => 'completed_lessons', 'label' => 'Completed'], ['key' => 'total_lessons', 'label' => 'Lessons'], ['key' => 'progress_percentage', 'label' => 'Progress'], ['key' => 'last_activity', 'label' => 'Last activity'],
        ], $query->get());
        return response()->json(['report' => 'category_progress', 'rows' => $query->paginate(25)->withQueryString(), 'filters' => ['categories' => $categories, 'batches' => $batches, 'lessons' => [], 'pace_groups' => []]]);
    }
}
