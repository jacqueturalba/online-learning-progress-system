<?php

namespace App\Http\Controllers;

use App\Models\Category;
use App\Models\Lesson;
use App\Support\StudentLessonAccess;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class MemberLearningExperienceController extends Controller
{
    public function index(Request $request)
    {
        abort_unless($request->user()->role === 'member', 403);
        $memberId = $request->user()->id;
        $categories = Category::query()->where('is_active', true)->with(['lessons' => fn ($query) => $query->where('is_published', true)])
            ->orderBy('sort_order')->orderBy('id')->get();
        $allowed = array_fill_keys(StudentLessonAccess::allowedLessonIds($memberId, $categories, true), true);
        $categories = $categories->map(function (Category $category) use ($memberId, $allowed) {
            $completedCount = DB::table('member_lesson_progress')->where('member_id', $memberId)->whereIn('lesson_id', $category->lessons->pluck('id'))->where('is_completed', true)->count();
            $lessons = $category->lessons->map(function (Lesson $lesson) use ($memberId, $allowed) {
                $progress = DB::table('member_lesson_progress')->where('member_id', $memberId)->where('lesson_id', $lesson->id)->first();
                $realization = DB::table('member_realizations')->where('member_id', $memberId)->where('lesson_id', $lesson->id)->first();
                return [
                    'id' => $lesson->id, 'thumbnail_url' => $lesson->thumbnail_path ? Storage::disk('public')->url($lesson->thumbnail_path) : null,
                    'title' => $lesson->title, 'description' => $lesson->description, 'video_stream_url' => null,
                    'has_video' => (bool) $lesson->video_path, 'duration_seconds' => $lesson->duration_seconds,
                    'required_watch_percentage' => (int) ($lesson->required_watch_percentage ?? 50), 'sort_order' => $lesson->sort_order,
                    'is_unlocked' => isset($allowed[$lesson->id]), 'realization_submitted' => (bool) $realization,
                    'realization_questions' => $realization?->questions, 'realization_text' => $realization?->realization,
                    'progress' => $progress ? ['last_position_seconds' => $progress->last_position_seconds,
                        'furthest_position_seconds' => $progress->furthest_position_seconds, 'verified_watched_intervals' => json_decode($progress->verified_watched_intervals ?: '[]', true),
                        'watched_seconds' => $progress->watched_seconds, 'progress_percentage' => $progress->progress_percentage,
                        'is_completed' => (bool) $progress->is_completed, 'last_watched_at' => $progress->last_watched_at, 'sync_revision' => (int) $progress->sync_revision] : null,
                ];
            });
            $total = $lessons->count();
            return ['id' => $category->id, 'name' => $category->name, 'description' => $category->description,
                'thumbnail_url' => $category->thumbnail_path ? Storage::disk('public')->url($category->thumbnail_path) : null,
                'background_color' => $category->background_color, 'enable_first_lesson_access' => $category->enable_first_lesson_access,
                'unlock_all_lessons' => $category->unlock_all_lessons, 'completed_lessons' => $completedCount, 'total_lessons' => $total,
                'progress_percentage' => $total ? round($completedCount / $total * 100, 1) : 0, 'lessons' => $lessons];
        });
        return response()->json(['categories' => $categories, 'enrollment' => ['eligible' => false, 'requirement_enabled' => false,
            'category_name' => null, 'lesson_number' => 0, 'status' => 'not_started', 'revision_reason' => null], 'milestone' => null], 200, ['Cache-Control' => 'private, no-store']);
    }

    public function saveProgress(Request $request, Lesson $lesson)
    {
        abort_unless($request->user()->role === 'member', 403);
        $memberId = $request->user()->id;
        abort_unless(StudentLessonAccess::allows($memberId, $lesson->id, true), 404);
        $data = $request->validate([
            'position_seconds' => ['required', 'integer', 'min:0'], 'is_playing' => ['required', 'boolean'],
            'sync' => ['sometimes', 'required', 'array'], 'sync.update_id' => ['required_with:sync', 'string', 'max:100'],
            'sync.playback_session_id' => ['required_with:sync', 'string', 'max:100', 'regex:/^[A-Za-z0-9-]+$/'],
            'sync.sequence' => ['required_with:sync', 'integer', 'min:1'], 'sync.base_revision' => ['required_with:sync', 'integer', 'min:0'],
            'sync.watched_intervals' => ['sometimes', 'array', 'max:500'], 'sync.watched_intervals.*' => ['array', 'size:2'],
            'sync.watched_intervals.*.0' => ['numeric', 'min:0'], 'sync.watched_intervals.*.1' => ['numeric', 'gt:0'],
        ]);
        $duration = (int) $lesson->duration_seconds;
        abort_if($duration < 1, 422, 'Set the lesson duration before recording progress.');
        $now = now(); $position = min($data['position_seconds'], $duration); $sync = $data['sync'] ?? null; $syncOutcome = 'saved';
        $progress = DB::transaction(function () use ($memberId, $lesson, $data, $duration, $position, $now, $sync, &$syncOutcome) {
            if ($sync) {
                $duplicate = DB::table('member_lesson_progress_sync_updates')->where('update_id', $sync['update_id'])->first();
                if ($duplicate) {
                    abort_unless((int) $duplicate->member_id === (int) $memberId && (int) $duplicate->lesson_id === (int) $lesson->id, 409, 'This synchronization ID is already in use.');
                    $syncOutcome = $duplicate->outcome === 'accepted' ? 'duplicate' : ($duplicate->outcome === 'stale-sequence' ? 'stale' : 'conflict');
                    return DB::table('member_lesson_progress')->where('member_id', $memberId)->where('lesson_id', $lesson->id)->firstOrFail();
                }
            }
            $progress = DB::table('member_lesson_progress')->where('member_id', $memberId)->where('lesson_id', $lesson->id)->lockForUpdate()->first();
            if ($sync && $progress) {
                $sameSession = hash_equals((string) ($progress->last_sync_session_id ?? ''), (string) $sync['playback_session_id']);
                $staleSequence = ($sameSession && (int) $sync['sequence'] <= (int) ($progress->last_sync_sequence ?? 0))
                    || DB::table('member_lesson_progress_sync_updates')->where('member_id', $memberId)->where('lesson_id', $lesson->id)
                        ->where('playback_session_id', $sync['playback_session_id'])->where('sequence', $sync['sequence'])->exists();
                $revisionConflict = (int) ($progress->sync_revision ?? 0) !== (int) $sync['base_revision'] && !$sameSession;
                if ($staleSequence || $revisionConflict) {
                    $unverified = $this->mergeUnverifiedIntervals(json_decode($progress->unverified_watched_intervals ?: '[]', true) ?: [], $sync['watched_intervals'] ?? [], $duration);
                    DB::table('member_lesson_progress')->where('id', $progress->id)->update(['unverified_watched_intervals' => json_encode($unverified), 'updated_at' => $now]);
                    $syncOutcome = $staleSequence ? 'stale' : 'conflict';
                    $this->recordSyncUpdate($memberId, $lesson->id, $sync, $syncOutcome, (int) $progress->sync_revision, $now);
                    return DB::table('member_lesson_progress')->where('id', $progress->id)->first();
                }
            }
            $intervals = json_decode($progress->verified_watched_intervals ?? '[]', true) ?: [];
            $previous = (int) ($progress->last_position_seconds ?? 0);
            $elapsed = $progress?->last_watched_at ? max(0, $now->getTimestamp() - strtotime($progress->last_watched_at)) : 0;
            if (($progress->is_playing ?? false) && $position > $previous && $position - $previous <= ($elapsed * 2) + 2) {
                $end = min($position, $previous + min($elapsed, $position - $previous, 15));
                if ($end > $previous) $intervals[] = [$previous, $end];
            }
            usort($intervals, fn ($a, $b) => $a[0] <=> $b[0]); $merged = [];
            foreach ($intervals as $item) { $last = count($merged) - 1; if ($last >= 0 && $item[0] <= $merged[$last][1] + 1) $merged[$last][1] = max($merged[$last][1], $item[1]); else $merged[] = $item; }
            $watched = max((int) ($progress->watched_seconds ?? 0), array_sum(array_map(fn ($item) => max(0, $item[1] - $item[0]), $merged)));
            $realized = DB::table('member_realizations')->where('member_id', $memberId)->where('lesson_id', $lesson->id)->exists();
            $complete = $watched >= (int) ceil($duration * ((int) ($lesson->required_watch_percentage ?? 50) / 100)) && $realized;
            $unverified = $this->mergeUnverifiedIntervals(json_decode($progress->unverified_watched_intervals ?? '[]', true) ?: [], $sync['watched_intervals'] ?? [], $duration);
            $revision = (int) ($progress->sync_revision ?? 0) + 1;
            $values = ['last_position_seconds' => $position, 'furthest_position_seconds' => max((int) ($progress->furthest_position_seconds ?? 0), $previous, $position),
                'watched_seconds' => $watched, 'progress_percentage' => round(min(100, $watched / $duration * 100), 2),
                'verified_watched_intervals' => json_encode($merged), 'started_at' => $progress->started_at ?? $now,
                'last_watched_at' => $now, 'is_playing' => $data['is_playing'], 'is_completed' => (bool) ($progress->is_completed ?? false) || $complete,
                'completed_at' => ($progress->completed_at ?? null) ?: ($complete ? $now : null), 'sync_revision' => $revision,
                'unverified_watched_intervals' => json_encode($unverified), 'updated_at' => $now];
            if ($sync) { $values['last_sync_session_id'] = $sync['playback_session_id']; $values['last_sync_sequence'] = $sync['sequence']; }
            if (!$progress) { $values['member_id'] = $memberId; $values['lesson_id'] = $lesson->id; $values['created_at'] = $now; DB::table('member_lesson_progress')->insert($values); }
            else DB::table('member_lesson_progress')->where('id', $progress->id)->update($values);
            $progress = DB::table('member_lesson_progress')->where('member_id', $memberId)->where('lesson_id', $lesson->id)->first();
            if ($sync) { $syncOutcome = 'accepted'; $this->recordSyncUpdate($memberId, $lesson->id, $sync, 'accepted', $revision, $now); }
            return $progress;
        });
        return response()->json(['progress' => $progress, 'sync' => $sync ? [
            'status' => $syncOutcome, 'acknowledged' => true, 'update_id' => $sync['update_id'],
            'revision' => (int) $progress->sync_revision, 'position_accepted' => in_array($syncOutcome, ['accepted', 'duplicate'], true),
            'watched_intervals_verified' => false,
        ] : null]);
    }

    private function mergeUnverifiedIntervals(array $intervals, array $incoming, int $duration): array
    {
        foreach ($incoming as $interval) {
            if (!is_array($interval) || count($interval) !== 2 || !is_numeric($interval[0]) || !is_numeric($interval[1])) continue;
            $start = max(0, min($duration, (int) floor((float) $interval[0])));
            $end = max(0, min($duration, (int) ceil((float) $interval[1])));
            if ($end > $start) $intervals[] = [$start, $end];
        }
        usort($intervals, fn ($a, $b) => $a[0] <=> $b[0]); $merged = [];
        foreach ($intervals as $interval) { $last = count($merged) - 1; if ($last >= 0 && $interval[0] <= $merged[$last][1] + 1) $merged[$last][1] = max($merged[$last][1], $interval[1]); else $merged[] = $interval; }
        return array_slice($merged, 0, 1000);
    }

    private function recordSyncUpdate(int $memberId, int $lessonId, array $sync, string $outcome, int $revision, $now): void
    {
        DB::table('member_lesson_progress_sync_updates')->insert([
            'update_id' => $sync['update_id'], 'member_id' => $memberId, 'lesson_id' => $lessonId,
            'playback_session_id' => $sync['playback_session_id'], 'sequence' => $sync['sequence'], 'outcome' => $outcome,
            'ack_revision' => $revision, 'created_at' => $now, 'updated_at' => $now,
        ]);
    }

    public function saveRealization(Request $request, Lesson $lesson)
    {
        abort_unless($request->user()->role === 'member', 403);
        $memberId = $request->user()->id;
        abort_unless(StudentLessonAccess::allows($memberId, $lesson->id, true), 404);
        $data = $request->validate(['realization' => ['required', 'string', 'min:3', 'max:20000'], 'questions' => ['nullable', 'string', 'max:10000']]);
        $now = now();
        DB::table('member_realizations')->updateOrInsert(['member_id' => $memberId, 'lesson_id' => $lesson->id],
            ['realization' => trim($data['realization']), 'questions' => trim($data['questions'] ?? '') ?: null, 'submitted_at' => $now, 'updated_at' => $now, 'created_at' => $now]);
        $progress = DB::table('member_lesson_progress')->where('member_id', $memberId)->where('lesson_id', $lesson->id)->first();
        if ($progress && !$progress->is_completed && $lesson->duration_seconds) {
            $coverage = max((int) $progress->watched_seconds, array_sum(array_map(fn ($item) => max(0, $item[1] - $item[0]), json_decode($progress->verified_watched_intervals ?: '[]', true) ?: [])));
            if ($coverage >= (int) ceil($lesson->duration_seconds * ((int) ($lesson->required_watch_percentage ?? 50) / 100))) DB::table('member_lesson_progress')->where('id', $progress->id)->update(['is_completed' => true, 'completed_at' => $now, 'updated_at' => $now]);
        }
        return response()->json(['realization' => DB::table('member_realizations')->where('member_id', $memberId)->where('lesson_id', $lesson->id)->first()]);
    }
}
