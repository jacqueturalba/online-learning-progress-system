<?php

namespace App\Http\Controllers;

use App\Models\Lesson;
use App\Models\LessonSubtitleTrack;
use App\Services\SubtitleSrtCueService;
use App\Services\ApprovedSubtitleService;
use App\Services\UploadedSubtitleCueService;
use App\Services\SubtitleCueConflictException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class AdminSubtitleTrackController extends Controller
{
    public function initializeCues(Lesson $lesson, LessonSubtitleTrack $track, UploadedSubtitleCueService $cues)
    {
        abort_unless((int) $track->lesson_id === (int) $lesson->id, 404);
        return response()->json($cues->initialize($lesson, (int) $track->id), 201, ['Cache-Control' => 'private, no-store']);
    }

    public function listCues(Lesson $lesson, LessonSubtitleTrack $track, UploadedSubtitleCueService $cues)
    {
        abort_unless((int) $track->lesson_id === (int) $lesson->id, 404);
        $data = $cues->show($lesson, (int) $track->id);
        $data['validation_rules'] = config('subtitle_cues.rules', []);
        return response()->json($data, 200, ['Cache-Control' => 'private, no-store']);
    }

    public function correctCue(Request $request, Lesson $lesson, LessonSubtitleTrack $track, string $cue, UploadedSubtitleCueService $cues)
    {
        abort_unless((int) $track->lesson_id === (int) $lesson->id, 404);
        $data = $request->validate(['text' => ['required', 'string', 'max:10000'],
            'start_ms' => ['required', 'integer', 'min:0'], 'end_ms' => ['required', 'integer', 'min:1'],
            'expected_revision' => ['required', 'integer', 'min:0'], 'note' => ['nullable', 'string', 'max:500']]);
        try {
            return response()->json($cues->correct($lesson, (int) $track->id, $cue, $data['text'],
                (int) $data['start_ms'], (int) $data['end_ms'], (int) $data['expected_revision'],
                (int) $request->user()->id, $data['note'] ?? null), 200, ['Cache-Control' => 'private, no-store']);
        } catch (SubtitleCueConflictException $exception) {
            return response()->json(['message' => $exception->getMessage(), 'current_revision' => $exception->currentRevision], 409,
                ['Cache-Control' => 'private, no-store']);
        } catch (RuntimeException $exception) {
            throw ValidationException::withMessages(['cue' => $exception->getMessage()]);
        }
    }

    public function cueHistory(Lesson $lesson, LessonSubtitleTrack $track, string $cue, UploadedSubtitleCueService $cues)
    {
        abort_unless((int) $track->lesson_id === (int) $lesson->id, 404);
        return response()->json($cues->history($lesson, (int) $track->id, $cue), 200, ['Cache-Control' => 'private, no-store']);
    }

    public function aggregateCues(Lesson $lesson, LessonSubtitleTrack $track, UploadedSubtitleCueService $cues)
    {
        abort_unless((int) $track->lesson_id === (int) $lesson->id, 404);
        try { return response()->json($cues->aggregate($lesson, (int) $track->id), 200, ['Cache-Control' => 'private, no-store']); }
        catch (RuntimeException $exception) { throw ValidationException::withMessages(['cues' => $exception->getMessage()]); }
    }

    public function index(Lesson $lesson)
    {
        return response()->json(['tracks' => LessonSubtitleTrack::where('lesson_id', $lesson->id)->latest()->get()->map(fn ($t) => $this->publicTrack($t))]);
    }

    public function finalizeAI(Lesson $lesson, string $language, ApprovedSubtitleService $approved)
    {
        abort_unless(in_array($language, ['en', 'fil'], true), 404);
        $current = $approved->currentApprovedVersionForLesson($lesson, $language);
        $path = $current['version']['path'] ?? null;
        abort_unless(is_string($path) && Storage::disk('local')->exists($path), 422, 'Approve this subtitle before finalizing it.');
        $track = LessonSubtitleTrack::firstOrCreate([
            'lesson_id' => $lesson->id, 'language' => $language, 'source_type' => 'ai_generated', 'final_path' => $path,
        ], [
            'label' => $language === 'en' ? 'English' : 'Filipino',
            'filename' => 'approved-'.$language.'.srt', 'format' => 'srt',
            'original_path' => $path, 'approval_status' => 'approved',
            'approved_by' => $current['version']['approved_by'] ?? null,
            'approved_at' => $current['version']['approved_at'] ?? now(),
        ]);
        $track->refresh();
        return response()->json(['track' => $this->publicTrack($track)]);
    }

    public function upload(Request $request, Lesson $lesson, SubtitleSrtCueService $parser)
    {
        $data = $request->validate([
            'language' => ['required', 'string', 'regex:/^[a-z]{2,3}(?:-[A-Za-z0-9]{2,8})*$/', 'max:35'],
            'label' => ['required', 'string', 'min:2', 'max:80'],
            'subtitle_file' => ['required', 'file', 'max:5120', 'mimes:srt,vtt'],
        ]);
        $file = $request->file('subtitle_file');
        $format = strtolower($file->getClientOriginalExtension());
        $contents = file_get_contents($file->getRealPath());
        if (!is_string($contents) || strlen($contents) > 5 * 1024 * 1024 || !mb_check_encoding($contents, 'UTF-8')) {
            throw ValidationException::withMessages(['subtitle_file' => 'Upload a UTF-8 subtitle file no larger than 5 MB.']);
        }
        try {
            $srt = $format === 'vtt' ? $this->vttToSrt($contents) : $contents;
            $parser->parse($srt);
        } catch (RuntimeException $e) {
            throw ValidationException::withMessages(['subtitle_file' => $e->getMessage()]);
        }
        $base = 'uploaded-subtitles/'.$lesson->id.'/'.str()->uuid();
        $original = $base.'/original.'.$format;
        $final = $base.'/final.srt';
        Storage::disk('local')->put($original, $contents);
        Storage::disk('local')->put($final, $srt);
        $track = LessonSubtitleTrack::create([
            'lesson_id' => $lesson->id, 'language' => $data['language'], 'label' => $data['label'],
            'source_type' => 'uploaded', 'filename' => basename($file->getClientOriginalName()), 'format' => $format,
            'original_path' => $original, 'final_path' => $final,
        ]);
        return response()->json(['track' => $this->publicTrack($track)], 201);
    }

    public function approve(Request $request, Lesson $lesson, LessonSubtitleTrack $track)
    {
        abort_unless($track->lesson_id === $lesson->id, 404);
        if ($track->source_type === 'uploaded'
            && app(UploadedSubtitleCueService::class)->hasUnaggregatedCorrections($track)) {
            throw ValidationException::withMessages(['subtitle' => 'Save the edited subtitle from the cue editor before approving it.']);
        }
        $track->update(['approval_status' => 'approved', 'approved_by' => $request->user()->id, 'approved_at' => now()]);
        return response()->json(['track' => $this->publicTrack($track->fresh())]);
    }

    public function settings(Request $request, Lesson $lesson, LessonSubtitleTrack $track)
    {
        abort_unless($track->lesson_id === $lesson->id && $track->approval_status === 'approved' && $track->final_path, 404);
        $data = $request->validate(['enabled' => ['required', 'boolean'], 'default' => ['sometimes', 'boolean']]);
        DB::transaction(function () use ($track, $data, $lesson) {
            $locked = LessonSubtitleTrack::whereKey($track->id)->lockForUpdate()->firstOrFail();
            $enabled = (bool) $data['enabled'];
            $makeDefault = (bool) ($data['default'] ?? false);
            if ($makeDefault && !$enabled) throw ValidationException::withMessages(['default' => 'Enable a subtitle before setting it as default.']);
            if ($makeDefault) LessonSubtitleTrack::where('lesson_id', $lesson->id)->update(['is_default' => false]);
            $locked->update(['student_enabled' => $enabled, 'is_default' => $enabled && ($makeDefault || ($locked->is_default && $enabled))]);
            if (!$enabled) $locked->update(['is_default' => false]);
        });
        return response()->json(['track' => $this->publicTrack($track->fresh())]);
    }

    private function publicTrack(LessonSubtitleTrack $track): array
    {
        return ['id' => $track->id, 'language' => $track->language, 'label' => $track->label, 'filename' => $track->filename,
            'format' => strtoupper($track->format), 'source_type' => $track->source_type, 'approval_status' => $track->approval_status,
            'uploaded_at' => $track->created_at, 'student_enabled' => $track->student_enabled, 'is_default' => $track->is_default];
    }

    private function vttToSrt(string $contents): string
    {
        $contents = preg_replace('/^\xEF\xBB\xBF/', '', $contents, 1) ?? $contents;
        $contents = preg_replace('/^WEBVTT[^\r\n]*(?:\R|$)/', '', $contents, 1) ?? $contents;
        $contents = preg_replace('/(?m)^\s*NOTE\b.*(?:\R(?!\R).*)*/', '', $contents) ?? $contents;
        $blocks = preg_split('/\R\s*\R/u', trim($contents)) ?: [];
        $out = []; $n = 0;
        foreach ($blocks as $block) {
            $lines = preg_split('/\R/u', trim($block)) ?: [];
            if (count($lines) < 2) continue;
            if (str_contains($lines[0], '-->')) { $timingIndex = 0; $textIndex = 1; }
            elseif (isset($lines[1]) && str_contains($lines[1], '-->')) { $timingIndex = 1; $textIndex = 2; }
            else continue;
            $timing = preg_replace('/\s+.*$/', '', $lines[$timingIndex]) === $lines[$timingIndex]
                ? preg_replace('/(\d{2}:\d{2}:\d{2})\.(\d{3})/', '$1,$2', $lines[$timingIndex])
                : preg_replace('/(\d{2}:\d{2}:\d{2})\.(\d{3})(?=\s|$)/', '$1,$2', $lines[$timingIndex]);
            $out[] = (++$n)."\n".$timing."\n".implode("\n", array_slice($lines, $textIndex));
        }
        if (!$out) throw new RuntimeException('The VTT file contains no valid subtitle cues.');
        return implode("\n\n", $out)."\n";
    }
}
