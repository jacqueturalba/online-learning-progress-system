<?php

namespace App\Services;

use App\Models\Category;
use App\Models\User;
use App\Models\ZoomBatch;
use App\Support\StudentLessonAccess;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

/** Pace cards use the existing current automatic pace group; date filters affect activity metrics only. */
class PaceReportService
{
    public function report(User $actor, bool $memberMode, array $filters): array
    {
        app(StudentPaceGroupAssigner::class)->recalculateAll();
        $roster = User::query()->where('is_learner', true)
            ->when($memberMode, fn ($query) => $query->where('referred_by_member_id', $actor->id))
            ->when(trim((string) ($filters['search'] ?? '')) !== '', function ($query) use ($filters): void {
                $term = '%'.trim($filters['search']).'%';
                $query->where(fn ($search) => $search->where('name', 'like', $term)->orWhere('email', 'like', $term)->orWhere('pseudocode', 'like', $term));
            })
            ->when(isset($filters['batch_id']), function ($query) use ($filters): void {
                if ($filters['batch_id'] === 'none') {
                    $query->whereNotExists(fn ($membership) => $membership->selectRaw('1')->from('zoom_batch_memberships as pace_roster_batch')
                        ->whereColumn('pace_roster_batch.student_id', 'users.id')->where('pace_roster_batch.status', 'active'));
                } else {
                    $query->whereExists(fn ($membership) => $membership->selectRaw('1')->from('zoom_batch_memberships as pace_roster_batch')
                        ->whereColumn('pace_roster_batch.student_id', 'users.id')->where('pace_roster_batch.status', 'active')
                        ->where('pace_roster_batch.zoom_batch_id', (int) $filters['batch_id'])
                        ->whereNotExists(fn ($newer) => $newer->selectRaw('1')->from('zoom_batch_memberships as newer_pace_roster_batch')
                            ->whereColumn('newer_pace_roster_batch.student_id', 'pace_roster_batch.student_id')->where('newer_pace_roster_batch.status', 'active')
                            ->whereColumn('newer_pace_roster_batch.id', '>', 'pace_roster_batch.id')));
                }
            })
            ->orderBy('name')->orderBy('id')->get(['id', 'name', 'email', 'pseudocode', 'pace_group']);

        $studentIds = $roster->pluck('id');
        $batches = ZoomBatch::withTrashed()->whereIn('id', DB::table('zoom_batch_memberships')->whereIn('student_id', $studentIds)->select('zoom_batch_id'))
            ->orderBy('name')->get(['id', 'name', 'deleted_at']);
        $activeMemberships = DB::table('zoom_batch_memberships as m')->join('zoom_batches as b', 'b.id', '=', 'm.zoom_batch_id')
            ->whereIn('m.student_id', $studentIds)->where('m.status', 'active')
            ->whereNotExists(fn ($newer) => $newer->selectRaw('1')->from('zoom_batch_memberships as newer')
                ->whereColumn('newer.student_id', 'm.student_id')->where('newer.status', 'active')->whereColumn('newer.id', '>', 'm.id'))
            ->get(['m.student_id', 'm.zoom_batch_id as batch_id', 'b.name as batch_name'])->keyBy('student_id');

        $categories = Category::query()->where('is_active', true)->whereNull('deleted_at')->orderBy('sort_order')->orderBy('id')
            ->with(['lessons' => fn ($lessons) => $lessons->where('is_published', true)->whereNull('deleted_at')->orderBy('sort_order')->orderBy('id')])->get();
        $availableLessonIds = $categories->flatMap(fn ($category) => $category->lessons->pluck('id'))->unique()->values();
        $progress = $studentIds->isEmpty() || $availableLessonIds->isEmpty() ? collect() : DB::table('student_lesson_progress as p')
            ->join('lessons as l', 'l.id', '=', 'p.lesson_id')->whereIn('p.student_id', $studentIds)->whereIn('l.id', $availableLessonIds)
            ->groupBy('p.student_id')->select('p.student_id')
            ->selectRaw('COUNT(DISTINCT CASE WHEN p.is_completed = 1 THEN p.lesson_id END) as completed_lessons')
            ->selectRaw('MAX(CASE WHEN p.last_watched_at IS NOT NULL OR p.progress_percentage > 0 OR p.is_completed = 1 THEN 1 ELSE 0 END) as has_started')
            ->selectRaw('MAX(CASE WHEN p.last_watched_at IS NOT NULL OR p.completed_at IS NOT NULL THEN COALESCE(p.last_watched_at, p.completed_at) END) as historical_last_activity')
            ->selectRaw('MAX(CASE WHEN (? IS NULL OR COALESCE(p.last_watched_at, p.completed_at) >= ?) AND (? IS NULL OR COALESCE(p.last_watched_at, p.completed_at) < ?) THEN COALESCE(p.last_watched_at, p.completed_at) END) as last_activity', [isset($filters['date_from']) ? $filters['date_from'].' 00:00:00' : null, isset($filters['date_from']) ? $filters['date_from'].' 00:00:00' : null, isset($filters['date_to']) ? date('Y-m-d', strtotime($filters['date_to'].' +1 day')).' 00:00:00' : null, isset($filters['date_to']) ? date('Y-m-d', strtotime($filters['date_to'].' +1 day')).' 00:00:00' : null])
            ->selectRaw('COUNT(DISTINCT CASE WHEN p.is_completed = 1 AND p.completed_at >= ? AND p.completed_at < ? THEN p.lesson_id END) as period_completed', [($filters['date_from'] ?? '0001-01-01').' 00:00:00', isset($filters['date_to']) ? date('Y-m-d', strtotime($filters['date_to'].' +1 day')).' 00:00:00' : '9999-12-31 00:00:00'])
            ->get()->keyBy('student_id');

        $rows = $roster->map(function (User $student) use ($activeMemberships, $categories, $availableLessonIds, $progress): array {
            $allowed = StudentLessonAccess::allowedLessonIds((int) $student->id, $categories);
            $hasAccess = $allowed !== [];
            $activity = $progress->get($student->id);
            $started = (bool) ($activity->has_started ?? false);
            $completed = (int) ($activity->completed_lessons ?? 0);
            $totalLessons = $availableLessonIds->count();
            $group = in_array($student->pace_group, ['A', 'B', 'C', 'D'], true) ? $student->pace_group : null;
            $status = !$hasAccess ? 'no_access' : (!$started ? 'not_started' : ($group ? 'pace_'.$group : 'not_grouped'));
            return [
                'student_id' => (int) $student->id, 'student_name' => $student->name, 'email' => $student->email,
                'pseudocode' => $student->pseudocode, 'batch_id' => $activeMemberships->get($student->id)?->batch_id,
                'batch_name' => $activeMemberships->get($student->id)?->batch_name ?? 'No batch assigned',
                'completed_lessons' => $completed, 'total_lessons' => $totalLessons,
                'progress_percentage' => $totalLessons > 0 ? round($completed * 100 / $totalLessons, 1) : 0,
                'period_completed_lessons' => (int) ($activity->period_completed ?? 0),
                'pace_group' => $group, 'pace_status' => $status, 'has_access' => $hasAccess,
                'has_started' => $started, 'completed' => $totalLessons > 0 && $completed >= $totalLessons,
                'last_activity' => $activity->last_activity ?? null, 'historical_last_activity' => $activity->historical_last_activity ?? null,
            ];
        });

        if (isset($filters['pace_filter'])) {
            $pace = $filters['pace_filter'];
            $rows = $rows->filter(fn (array $row): bool => match ($pace) {
                'not_started' => $row['pace_status'] === 'not_started',
                'no_access' => $row['pace_status'] === 'no_access',
                'A', 'B', 'C', 'D' => $row['pace_group'] === $pace,
                default => true,
            })->values();
        }

        $summary = ['total_students' => $rows->count(), 'pace_a' => $rows->where('pace_group', 'A')->count(),
            'pace_b' => $rows->where('pace_group', 'B')->count(), 'pace_c' => $rows->where('pace_group', 'C')->count(),
            'pace_d' => $rows->where('pace_group', 'D')->count(),
            'not_started' => $rows->where('pace_status', 'not_started')->count(),
            'no_access' => $rows->where('pace_status', 'no_access')->count(), 'completed' => $rows->where('completed', true)->count()];

        $sort = $filters['sort'] ?? 'student_name'; $direction = $filters['direction'] ?? 'asc';
        $rows = $direction === 'desc' ? $rows->sortByDesc($sort)->values() : $rows->sortBy($sort)->values();
        $allRows = $rows;
        $page = (int) ($filters['page'] ?? 1); $perPage = (int) ($filters['per_page'] ?? 25);
        $paginator = new LengthAwarePaginator($rows->forPage($page, $perPage)->values(), $rows->count(), $perPage, $page,
            ['path' => request()->url(), 'query' => request()->query()]);

        return ['rows' => $paginator, 'all_rows' => $allRows, 'summary' => $summary, 'batches' => $batches];
    }
}
