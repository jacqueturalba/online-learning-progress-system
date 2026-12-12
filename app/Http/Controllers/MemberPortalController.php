<?php

namespace App\Http\Controllers;

use App\Models\Category;
use App\Models\Lesson;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use App\Support\StudentLessonAccess;

class MemberPortalController extends Controller
{
    public function dashboard(Request $request)
    {
        $member = $request->user();
        abort_unless($member->role === 'member' && filled($member->serial_no) && filled($member->referral_code), 403);
        $students = User::query()->where('is_learner', true)->where('referred_by_member_id', $member->id);
        $studentIds = (clone $students)->select('id');
        $activitySince = now()->subDays(30);
        $activity = DB::table('student_lesson_progress as p')->whereIn('p.student_id', $studentIds);
        $completed = DB::table('student_lesson_progress as p')->whereIn('p.student_id', $studentIds)->where('p.is_completed', true)->count();
        $recent = (clone $students)->withCount(['lessonProgress as completed_lessons' => fn ($query) => $query->where('is_completed', true)])
            ->addSelect(['last_activity' => DB::table('student_lesson_progress as p')->selectRaw('MAX(p.last_watched_at)')->whereColumn('p.student_id', 'users.id')])
            ->orderByDesc('last_activity')->orderBy('name')->limit(100)->get(['id', 'name', 'created_at']);
        $active = (clone $students)->whereHas('lessonProgress', fn ($query) => $query->where('last_watched_at', '>=', $activitySince))->count();
        $referralUrl = url('/register?ref='.rawurlencode($member->referral_code));
        $shortReferralUrl = app(\App\Services\ReferralShortLinkService::class)->forUser($member);

        return response()->json([
            'member' => ['id' => $member->id, 'name' => $member->name, 'serial_no' => $member->serial_no,
                'referral_code' => $member->referral_code, 'referral_url' => $referralUrl, 'short_url' => $shortReferralUrl],
            'summary' => ['invited_students' => (clone $students)->count(), 'active_students_30_days' => $active,
                'completed_lessons' => $completed],
            'students' => $recent->map(fn ($student) => ['id' => $student->id, 'name' => $student->name,
                'registered_at' => $student->created_at, 'completed_lessons' => (int) $student->completed_lessons,
                'last_activity' => $student->last_activity])->values(),
        ], 200, ['Cache-Control' => 'private, no-store']);
    }

    public function studentContext(Request $request, int $student)
    {
        $ownerId = (int) $request->user()->id;
        $student = User::query()->whereKey($student)->where('is_learner', true)->where('referred_by_member_id', $ownerId)->firstOrFail();
        $categories = Category::query()->with(['lessons' => function ($query) use ($student): void {
            $query->with(['progress' => fn ($progress) => $progress->where('student_id', $student->id),
                'realizations' => fn ($realizations) => $realizations->where('student_id', $student->id)->latest('id')]);
        }])->orderBy('sort_order')->orderBy('id')->get()->map(function (Category $category) use ($student): array {
            $lessons = $category->lessons->map(function (Lesson $lesson) use ($student): array {
                $progress = $lesson->progress->first();
                $realization = $lesson->realizations->first();
                return ['id' => $lesson->id, 'title' => $lesson->title, 'is_completed' => (bool) $progress?->is_completed,
                    'progress_percentage' => (float) ($progress?->progress_percentage ?? 0),
                    'realization' => $realization?->realization, 'questions' => $realization?->questions];
            });
            $completed = $lessons->where('is_completed', true)->count();
            return ['id' => $category->id, 'name' => $category->name, 'completed_lessons' => $completed,
                'total_lessons' => $lessons->count(), 'progress_percentage' => $lessons->count() ? round($completed * 100 / $lessons->count(), 1) : 0,
                'lessons' => $lessons->values()];
        })->values();

        return response()->json(['student' => ['id' => $student->id, 'name' => $student->name, 'pseudocode' => $student->pseudocode], 'learning_history' => $categories], 200, ['Cache-Control' => 'private, no-store']);
    }
}
