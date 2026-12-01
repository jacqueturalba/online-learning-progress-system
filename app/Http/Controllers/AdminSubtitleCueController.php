<?php

namespace App\Http\Controllers;

use App\Models\AiOperationUsage;
use App\Models\Lesson;
use App\Models\SubtitleGeneration;
use App\Services\SubtitleCueConflictException;
use App\Services\SubtitleGenerationCueService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Symfony\Component\Process\Process;

class AdminSubtitleCueController extends Controller
{
    public function initialize(Request $request, Lesson $lesson, string $generation, SubtitleGenerationCueService $cues)
    {
        $data = $request->validate(['language' => ['sometimes', 'in:en,fil'], 'operation_id' => ['required_if:language,fil', 'nullable', 'integer', 'min:1']]);
        try {
            $result = ($data['language'] ?? 'en') === 'fil'
                ? $cues->initializeFilipino($lesson, $generation, (int) $data['operation_id'])
                : $cues->initializeEnglish($lesson, $generation);
            return response()->json($result, 201, ['Cache-Control' => 'private, no-store']);
        }
        catch (RuntimeException $exception) { throw ValidationException::withMessages(['generation' => $exception->getMessage()]); }
    }

    public function index(Lesson $lesson, string $generation, Request $request, SubtitleGenerationCueService $cues)
    {
        $language = $request->query('language', 'en');
        try {
            $operationId = $request->query('operation_id') === null ? null : (int) $request->query('operation_id');
            $data = $cues->show($lesson, $generation, $language, $operationId);
            $data['validation_rules'] = config('subtitle_cues.rules', []);
            $operation = AiOperationUsage::query()->where('lesson_id', $lesson->id)->where('service', 'audio_preparation')
                ->where('status', 'succeeded')->latest('id')->get()->first(fn ($item) => ($item->result['generation_uuid'] ?? null) === $generation);
            $prepared = $operation?->result['preparation'] ?? [];
            $data['audio_url'] = is_string($prepared['audio_path'] ?? null)
                ? route('admin.subtitles.audio', [$lesson->id, $operation->id]) : null;
            $data['audio_duration_ms'] = is_numeric($prepared['duration_seconds'] ?? null) ? (int) round($prepared['duration_seconds'] * 1000) : null;
            $data['audio_timeline_start_ms'] = is_numeric($prepared['timeline_start_seconds'] ?? null) ? (int) round($prepared['timeline_start_seconds'] * 1000) : 0;
            $data['video_url'] = $lesson->video_path && Storage::disk('local')->exists($lesson->video_path)
                ? route('admin.subtitles.generation-video', [$lesson->id, $generation]) : null;
            $data['waveform_url'] = route('admin.subtitles.generation-waveform', [$lesson->id, $generation]);
            return response()->json($data, 200, ['Cache-Control' => 'private, no-store']);
        } catch (RuntimeException $exception) { throw ValidationException::withMessages(['generation' => $exception->getMessage()]); }
    }

    public function history(Lesson $lesson, string $generation, string $cue, Request $request, SubtitleGenerationCueService $cues)
    {
        try { return response()->json($cues->history($lesson, $generation, $cue, $request->query('language', 'en')), 200, ['Cache-Control' => 'private, no-store']); }
        catch (RuntimeException $exception) { throw ValidationException::withMessages(['cue' => $exception->getMessage()]); }
    }

    public function showCue(Lesson $lesson, string $generation, string $cue, Request $request, SubtitleGenerationCueService $cues)
    {
        try { return response()->json($cues->showCue($lesson, $generation, $cue, $request->query('language', 'en')), 200, ['Cache-Control' => 'private, no-store']); }
        catch (RuntimeException $exception) { throw ValidationException::withMessages(['cue' => $exception->getMessage()]); }
    }

    public function timing(Request $request, Lesson $lesson, string $generation, string $cue, SubtitleGenerationCueService $cues)
    {
        $data = $request->validate(['language' => ['required', 'in:en,fil'], 'start_ms' => ['required', 'integer', 'min:0'],
            'end_ms' => ['required', 'integer', 'min:1'], 'expected_revision' => ['required', 'integer', 'min:0'], 'note' => ['nullable', 'string', 'max:500']]);
        try {
            $result = $cues->correctTiming($lesson, $generation, $cue, $data['language'], (int) $data['start_ms'], (int) $data['end_ms'],
                (int) $data['expected_revision'], (int) $request->user()->id, $data['note'] ?? null);
            return response()->json($result, 200, ['Cache-Control' => 'private, no-store']);
        } catch (SubtitleCueConflictException $exception) {
            return response()->json(['message' => $exception->getMessage(), 'current_revision' => $exception->currentRevision], 409,
                ['Cache-Control' => 'private, no-store']);
        } catch (RuntimeException $exception) { throw ValidationException::withMessages(['timing' => $exception->getMessage()]); }
    }

    public function aggregate(Lesson $lesson, string $generation, Request $request, SubtitleGenerationCueService $cues)
    {
        $data = $request->validate(['language' => ['sometimes', 'in:en,fil'], 'operation_id' => ['required_if:language,fil', 'nullable', 'integer', 'min:1']]);
        try {
            $result = ($data['language'] ?? 'en') === 'fil'
                ? $cues->aggregateFilipino($lesson, $generation, (int) $data['operation_id'])
                : $cues->aggregateEnglish($lesson, $generation);
            return response()->json($result, 200, ['Cache-Control' => 'private, no-store']);
        }
        catch (RuntimeException $exception) { throw ValidationException::withMessages(['cues' => $exception->getMessage()]); }
    }

    /** Private range-capable video preview; this endpoint is called only on explicit preview opt-in. */
    public function video(Request $request, Lesson $lesson, string $generation)
    {
        $record = SubtitleGeneration::query()->where('lesson_id', $lesson->id)->where('uuid', $generation)->firstOrFail();
        abort_unless(app(\App\Services\SubtitleGenerationService::class)->isActive($record) && $lesson->video_path, 404);
        $disk = Storage::disk('local');
        $root = realpath($disk->path(''));
        $path = realpath($disk->path($lesson->video_path));
        $prefix = $root ? rtrim($root, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR : '';
        abort_unless($path && $prefix && str_starts_with(DIRECTORY_SEPARATOR === '\\' ? strtolower($path) : $path,
            DIRECTORY_SEPARATOR === '\\' ? strtolower($prefix) : $prefix) && is_file($path) && is_readable($path), 404);
        $size = filesize($path);
        abort_unless(is_int($size) && $size > 0, 404);
        $start = 0; $end = $size - 1; $status = 200;
        $headers = ['Content-Type' => mime_content_type($path) ?: 'video/mp4', 'Accept-Ranges' => 'bytes',
            'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff', 'Content-Disposition' => 'inline'];
        if ($range = $request->header('Range')) {
            if (!preg_match('/^bytes=(\d*)-(\d*)$/', trim($range), $matches) || ($matches[1] === '' && $matches[2] === '')) return response('', 416, ['Content-Range' => "bytes */{$size}"]);
            $start = $matches[1] === '' ? max(0, $size - (int) $matches[2]) : (int) $matches[1];
            if ($matches[2] !== '' && $matches[1] !== '') $end = min($end, (int) $matches[2]);
            if ($start >= $size || $end < $start) return response('', 416, ['Content-Range' => "bytes */{$size}"]);
            $status = 206; $headers['Content-Range'] = "bytes {$start}-{$end}/{$size}";
        }
        $length = $end - $start + 1; $headers['Content-Length'] = (string) $length;
        return response()->stream(function () use ($path, $start, $length): void {
            $handle = fopen($path, 'rb'); if (!$handle) return; fseek($handle, $start); $remaining = $length;
            while ($remaining > 0 && !feof($handle)) { $part = fread($handle, min(65536, $remaining)); if (!$part) break; echo $part; $remaining -= strlen($part); }
            fclose($handle);
        }, $status, $headers);
    }

    /** Render a compact cached waveform image with FFmpeg, avoiding large browser-side PCM decoding. */
    public function waveform(Lesson $lesson, string $generation)
    {
        $record = SubtitleGeneration::query()->where('lesson_id', $lesson->id)->where('uuid', $generation)->firstOrFail();
        abort_unless(app(\App\Services\SubtitleGenerationService::class)->isActive($record), 404);
        $operation = AiOperationUsage::query()->where('lesson_id', $lesson->id)->where('service', 'audio_preparation')
            ->where('status', 'succeeded')->latest('id')->get()->first(fn ($item) => ($item->result['generation_uuid'] ?? null) === $generation);
        $prepared = $operation?->result['preparation'] ?? [];
        $audioPath = $prepared['audio_path'] ?? null;
        abort_unless(is_string($audioPath), 404);
        $disk = Storage::disk('local');
        $root = realpath($disk->path(''));
        $audio = realpath($disk->path($audioPath));
        abort_unless($root && $audio && str_starts_with($audio, rtrim($root, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR) && is_file($audio) && is_readable($audio), 404);
        $relative = rtrim($record->workspace_reference, '/\\').'/subtitle-waveform.png';
        $image = $disk->path($relative);
        if (!is_file($image)) {
            $ffmpeg = (string) config('ai_media.ffmpeg_binary');
            abort_if($ffmpeg === '', 503, 'Waveform generation is unavailable.');
            $process = new Process([$ffmpeg, '-nostdin', '-hide_banner', '-loglevel', 'error', '-i', $audio,
                '-filter_complex', 'aformat=channel_layouts=mono,showwavespic=s=2400x160:colors=0x3578e5', '-frames:v', '1', '-y', $image]);
            $process->setTimeout(max(60, (int) config('ai_media.process_timeout_seconds', 3600)));
            $process->run();
            if (!$process->isSuccessful() || !is_file($image) || filesize($image) < 1) abort(503, 'The audio waveform could not be generated. Audio playback remains available.');
        }
        return response()->file($image, ['Content-Type' => 'image/png', 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
    }
}
