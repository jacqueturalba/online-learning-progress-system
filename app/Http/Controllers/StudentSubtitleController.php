<?php

namespace App\Http\Controllers;

use App\Models\Lesson;
use App\Models\LessonSubtitleTrack;
use App\Services\SubtitleSrtCueService;
use App\Support\StudentLessonAccess;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

class StudentSubtitleController extends Controller
{
    public function memberExperienceTracks(Request $request, Lesson $lesson)
    {
        $this->authorizeMemberExperience($request, $lesson);
        $tracks = [];
        foreach (LessonSubtitleTrack::query()->where('lesson_id', $lesson->id)->where('approval_status', 'approved')
            ->where('student_enabled', true)->whereNotNull('final_path')->orderBy('id')->get() as $track) {
            if (!is_string($track->final_path) || !Storage::disk('local')->exists($track->final_path)) continue;
            $tracks[] = ['language' => $track->language, 'label' => $track->label,
                'url' => url('/api/member/lessons/'.$lesson->id.'/experience-subtitle-tracks/'.$track->id), 'default' => $track->is_default];
        }
        return response()->json(['lesson_id' => $lesson->id, 'tracks' => $tracks], 200, ['Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
    }

    public function memberExperienceTrack(Request $request, Lesson $lesson, LessonSubtitleTrack $track, SubtitleSrtCueService $cues)
    {
        $this->authorizeMemberExperience($request, $lesson);
        abort_unless($track->lesson_id === $lesson->id && $track->approval_status === 'approved'
            && $track->student_enabled && is_string($track->final_path), 404);
        abort_unless(Storage::disk('local')->exists($track->final_path), 404);
        try { $parsed = $cues->parse(Storage::disk('local')->get($track->final_path)); }
        catch (RuntimeException) { abort(404, 'The approved subtitle track is unavailable.'); }
        return response($this->renderWebVtt($parsed), 200, [
            'Content-Type' => 'text/vtt; charset=UTF-8', 'Content-Disposition' => 'inline; filename="lesson-'.$lesson->id.'-'.$track->language.'.vtt"',
            'Cache-Control' => 'private, no-store, no-cache, must-revalidate', 'X-Content-Type-Options' => 'nosniff', 'Cross-Origin-Resource-Policy' => 'same-origin',
        ]);
    }

    public function index(Request $request, Lesson $lesson)
    {
        $this->authorizeLesson($request, $lesson);
        $tracks = [];

        foreach (LessonSubtitleTrack::query()->where('lesson_id', $lesson->id)->where('approval_status', 'approved')
            ->where('student_enabled', true)->whereNotNull('final_path')->orderBy('id')->get() as $track) {
            if (!is_string($track->final_path) || !Storage::disk('local')->exists($track->final_path)) continue;
            $tracks[] = [
                'language' => $track->language, 'label' => $track->label,
                'url' => route('lessons.subtitle-tracks.track', [$lesson->id, $track->id], false),
                'default' => $track->is_default,
            ];
        }

        return response()->json(['lesson_id' => $lesson->id, 'tracks' => $tracks], 200, [
            'Cache-Control' => 'private, no-store, no-cache, must-revalidate',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function uploadedTrack(Request $request, Lesson $lesson, LessonSubtitleTrack $track, SubtitleSrtCueService $cues)
    {
        $this->authorizeLesson($request, $lesson);
        abort_unless($track->lesson_id === $lesson->id && $track->approval_status === 'approved'
            && $track->student_enabled && is_string($track->final_path), 404);
        abort_unless(Storage::disk('local')->exists($track->final_path), 404);
        try { $parsed = $cues->parse(Storage::disk('local')->get($track->final_path)); }
        catch (RuntimeException) { abort(404, 'The approved subtitle track is unavailable.'); }
        return response($this->renderWebVtt($parsed), 200, [
            'Content-Type' => 'text/vtt; charset=UTF-8',
            'Content-Disposition' => 'inline; filename="lesson-'.$lesson->id.'-'.$track->language.'.vtt"',
            'Cache-Control' => 'private, no-store, no-cache, must-revalidate',
            'X-Content-Type-Options' => 'nosniff',
            'Cross-Origin-Resource-Policy' => 'same-origin',
        ]);
    }

    public function track(
        Request $request,
        Lesson $lesson,
        string $language,
        SubtitleSrtCueService $cues,
    ) {
        $this->authorizeLesson($request, $lesson);
        $track = LessonSubtitleTrack::query()->where('lesson_id', $lesson->id)->where('language', $language)
            ->where('approval_status', 'approved')->where('student_enabled', true)->whereNotNull('final_path')
            ->orderByDesc('is_default')->first();
        abort_unless($track, 404);
        return $this->uploadedTrack($request, $lesson, $track, $cues);
    }

    private function authorizeLesson(Request $request, Lesson $lesson): void
    {
        abort_unless($request->user()?->is_learner, 403);
        abort_unless(StudentLessonAccess::allows((int) $request->user()->id, (int) $lesson->id), 404);
    }

    private function authorizeMemberExperience(Request $request, Lesson $lesson): void
    {
        abort_unless($request->user()?->role === 'member', 403);
        abort_unless($request->user()?->is_learner, 403);
        abort_unless($lesson->is_published && $lesson->category?->is_active && !$lesson->category?->trashed()
            && StudentLessonAccess::allows((int) $request->user()->id, (int) $lesson->id, true), 404);
    }

    private function renderWebVtt(array $cues): string
    {
        $lines = ['WEBVTT', ''];

        foreach ($cues as $cue) {
            $lines[] = str_replace(',', '.', $cue['start']).' --> '.str_replace(',', '.', $cue['end']);
            $lines[] = htmlspecialchars($cue['text'], ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $lines[] = '';
        }

        return implode("\n", $lines);
    }
}
