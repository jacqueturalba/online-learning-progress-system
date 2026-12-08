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
            'report' => ['required', 'in:category_progress'], 'category_id' => ['nullable', 'integer', 'exists:categories,id'],
            'batch_id' => ['nullable', 'string', 'regex:/^(none|[1-9][0-9]*)$/'],
            'date_from' => ['nullable', 'date_format:Y-m-d'], 'date_to' => ['nullable', 'date_format:Y-m-d'],
            'page' => ['nullable', 'integer', 'min:1'], 'format' => ['nullable', 'in:xlsx'],
        ]);
        if (($filters['date_from'] ?? null) && ($filters['date_to'] ?? null) && $filters['date_to'] < $filters['date_from']) {
            throw ValidationException::withMessages(['date_to' => 'The end date must be on or after the start date.']);
        }
        $memberId = (int) $request->user()->id;
        $completion = DB::table('student_lesson_progress as lp')->join('lessons as ll', 'll.id', '=', 'lp.lesson_id')
            ->where('lp.is_completed', true)->select('lp.student_id', 'll.category_id')
            ->selectRaw('COUNT(DISTINCT lp.lesson_id) as completed_lessons')->selectRaw('MAX(lp.last_watched_at) as last_activity')
            ->groupBy('lp.student_id', 'll.category_id');
        $lessonTotals = DB::table('lessons')->select('category_id')->selectRaw('COUNT(*) as total_lessons')->groupBy('category_id');
        $query = DB::table('student_category_progress as scp')
            ->join('users as u', 'u.id', '=', 'scp.student_id')->join('categories as c', 'c.id', '=', 'scp.category_id')
            ->leftJoin('pace_groups as pg', 'pg.code', '=', 'u.pace_group')
            ->leftJoinSub($completion, 'cc', fn ($join) => $join->on('cc.student_id', '=', 'scp.student_id')->on('cc.category_id', '=', 'scp.category_id'))
            ->leftJoinSub($lessonTotals, 'lt', 'lt.category_id', '=', 'scp.category_id')
            ->where('u.is_learner', true)->where('u.referred_by_member_id', $memberId);
        CurrentBatchScope::join($query, 'scp.student_id');
        if (! empty($filters['category_id'])) $query->where('scp.category_id', (int) $filters['category_id']);
        if (! empty($filters['date_from'])) $query->where('scp.started_at', '>=', $filters['date_from'].' 00:00:00');
        if (! empty($filters['date_to'])) $query->where('scp.started_at', '<', $filters['date_to'].' 23:59:59');
        CurrentBatchScope::filter($query, $filters['batch_id'] ?? null);
        $query->orderBy('c.sort_order')->orderBy('c.id')->orderBy('u.name')->orderBy('u.id')
            ->select(['scp.id', 'u.id as student_id', 'u.name as student_name', 'u.pseudocode', 'u.pace_group', 'pg.weekly_target', 'c.name as category_name'])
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
