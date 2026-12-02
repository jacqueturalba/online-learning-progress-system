<?php

namespace App\Services;

use App\Models\Lesson;
use App\Models\LessonSubtitleTrack;
use App\Models\LessonSubtitleTrackCue;
use App\Models\LessonSubtitleTrackCueCorrection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

/** Revisioned cue editing for uploaded tracks, consumed by SubtitleCueEditor.vue. */
class UploadedSubtitleCueService
{
    public function __construct(private readonly SubtitleSrtCueService $srt) {}

    public function initialize(Lesson $lesson, int $trackId): array
    {
        return DB::transaction(function () use ($lesson, $trackId): array {
            $track = $this->track($lesson, $trackId, true);
            $cues = LessonSubtitleTrackCue::where('track_id', $track->id)->with('corrections')->orderBy('cue_order')->get();
            if ($cues->isEmpty()) {
                $sourcePath = $track->final_path ?: $track->original_path;
                if (!Storage::disk('local')->exists($sourcePath)) throw new RuntimeException('The uploaded subtitle source is unavailable.');
                $contents = Storage::disk('local')->get($sourcePath);
                if ($track->format === 'vtt' && $sourcePath === $track->original_path) $contents = $this->convertVttToSrt($contents);
                $parsed = $this->srt->parse($contents);
                foreach ($parsed as $order => $cue) {
                    $start = $this->timestampMs($cue['start']);
                    $end = $this->timestampMs($cue['end']);
                    LessonSubtitleTrackCue::create(['uuid' => (string) Str::uuid(), 'track_id' => $track->id,
                        'cue_order' => $order + 1, 'text' => $cue['text'], 'original_start_ms' => $start,
                        'original_end_ms' => $end, 'start_ms' => $start, 'end_ms' => $end]);
                }
                $cues = LessonSubtitleTrackCue::where('track_id', $track->id)->with('corrections')->orderBy('cue_order')->get();
            }
            return $this->payload($lesson, $track, $cues->all());
        });
    }

    public function show(Lesson $lesson, int $trackId): array
    {
        $track = $this->track($lesson, $trackId);
        $cues = LessonSubtitleTrackCue::where('track_id', $track->id)->with('corrections')->orderBy('cue_order')->get();
        if ($cues->isEmpty()) throw new RuntimeException('Initialize the uploaded subtitle before opening the editor.');
        return $this->payload($lesson, $track, $cues->all());
    }

    public function correct(Lesson $lesson, int $trackId, string $cueUuid, string $text, int $startMs, int $endMs,
        int $expectedRevision, int $administratorId, ?string $note = null): array
    {
        return DB::transaction(function () use ($lesson, $trackId, $cueUuid, $text, $startMs, $endMs, $expectedRevision, $administratorId, $note): array {
            $track = $this->track($lesson, $trackId, true);
            $cue = LessonSubtitleTrackCue::where('track_id', $track->id)->where('uuid', $cueUuid)->lockForUpdate()->firstOrFail();
            if ((int) $cue->revision !== $expectedRevision) throw new SubtitleCueConflictException((int) $cue->revision);
            $this->validateCue($lesson, $track, $cue, $text, $startMs, $endMs, true);
            if ($cue->text === $text && (int) $cue->start_ms === $startMs && (int) $cue->end_ms === $endMs) return $this->cuePayload($cue);
            $revision = (int) $cue->revision + 1;
            LessonSubtitleTrackCueCorrection::create(['cue_id' => $cue->id, 'revision' => $revision,
                'previous_text' => $cue->text, 'text' => $text, 'previous_start_ms' => $cue->start_ms,
                'previous_end_ms' => $cue->end_ms, 'start_ms' => $startMs, 'end_ms' => $endMs,
                'corrected_by' => $administratorId, 'note' => $note, 'corrected_at' => now()]);
            $cue->update(['text' => $text, 'start_ms' => $startMs, 'end_ms' => $endMs, 'revision' => $revision]);
            $track->update(['approval_status' => 'pending', 'approved_by' => null, 'approved_at' => null,
                'student_enabled' => false, 'is_default' => false]);
            return $this->cuePayload($cue->fresh());
        });
    }

    public function history(Lesson $lesson, int $trackId, string $cueUuid): array
    {
        $track = $this->track($lesson, $trackId);
        $cue = LessonSubtitleTrackCue::where('track_id', $track->id)->where('uuid', $cueUuid)->firstOrFail();
        return ['cue_uuid' => $cueUuid, 'history' => $cue->corrections()->with('administrator:id,name')->orderBy('revision')->get()
            ->map(fn ($row) => ['revision' => $row->revision, 'previous_text' => $row->previous_text, 'text' => $row->text,
                'previous_start_ms' => $row->previous_start_ms, 'previous_end_ms' => $row->previous_end_ms,
                'start_ms' => $row->start_ms, 'end_ms' => $row->end_ms, 'corrected_at' => $row->corrected_at?->toIso8601String(),
                'administrator' => $row->administrator?->name, 'note' => $row->note])->all()];
    }

    public function aggregate(Lesson $lesson, int $trackId): array
    {
        return DB::transaction(function () use ($lesson, $trackId): array {
            $track = $this->track($lesson, $trackId, true);
            $cues = LessonSubtitleTrackCue::where('track_id', $track->id)->orderBy('cue_order')->lockForUpdate()->get();
            if ($cues->isEmpty()) throw new RuntimeException('There are no uploaded subtitle cues to save.');
            $srtCues = [];
            foreach ($cues as $index => $cue) {
                $this->validateCue($lesson, $track, $cue, $cue->text, (int) $cue->start_ms, (int) $cue->end_ms, true);
                $srtCues[] = ['index' => $index + 1, 'start' => $this->formatTimestamp((int) $cue->start_ms),
                    'end' => $this->formatTimestamp((int) $cue->end_ms), 'text' => $cue->text];
            }
            $contents = $this->srt->render($srtCues);
            $path = 'uploaded-subtitles/'.$lesson->id.'/'.$track->id.'/edited-'.hash('sha256', $contents).'.srt';
            if (!Storage::disk('local')->put($path, $contents)) throw new RuntimeException('The edited subtitle draft could not be saved privately.');
            $track->update(['final_path' => $path, 'format' => 'srt', 'approval_status' => 'pending',
                'approved_by' => null, 'approved_at' => null, 'student_enabled' => false, 'is_default' => false]);
            return ['track_id' => $track->id, 'language' => $track->language, 'srt_text' => $contents,
                'cue_count' => $cues->count(), 'sha256' => hash('sha256', $contents), 'status' => 'pending_approval'];
        });
    }

    public function hasUnaggregatedCorrections(LessonSubtitleTrack $track): bool
    {
        $cues = LessonSubtitleTrackCue::where('track_id', $track->id)->orderBy('cue_order')->get();
        if ($cues->isEmpty() || !$cues->contains(fn ($cue) => (int) $cue->revision > 0)) return false;
        if (!is_string($track->final_path) || !Storage::disk('local')->exists($track->final_path)) return true;
        $srtCues = [];
        foreach ($cues as $index => $cue) $srtCues[] = ['index' => $index + 1,
            'start' => $this->formatTimestamp((int) $cue->start_ms), 'end' => $this->formatTimestamp((int) $cue->end_ms), 'text' => $cue->text];
        $expected = $this->srt->render($srtCues);
        return !hash_equals(hash('sha256', $expected), hash('sha256', Storage::disk('local')->get($track->final_path)));
    }

    private function track(Lesson $lesson, int $trackId, bool $lock = false): LessonSubtitleTrack
    {
        $query = LessonSubtitleTrack::where('lesson_id', $lesson->id)->where('source_type', 'uploaded')->whereKey($trackId);
        if ($lock) $query->lockForUpdate();
        return $query->firstOrFail();
    }

    private function validateCue(Lesson $lesson, LessonSubtitleTrack $track, LessonSubtitleTrackCue $cue,
        string $text, int $startMs, int $endMs, bool $validateNeighbors = false): void
    {
        $text = trim($text);
        if ($text === '' || !mb_check_encoding($text, 'UTF-8')) throw new RuntimeException('Subtitle cue text must not be empty and must use UTF-8.');
        $rules = config('subtitle_cues.rules', []);
        $duration = $endMs - $startMs;
        if ($startMs < 0 || $duration < (int) ($rules['min_duration_ms'] ?? 50)
            || $duration > (int) ($rules['max_duration_ms'] ?? 15000)) throw new RuntimeException('Cue timing is outside the configured limits.');
        $durationLimit = $lesson->duration_seconds ? (int) round((float) $lesson->duration_seconds * 1000) : null;
        if ($durationLimit !== null && $endMs > $durationLimit) throw new RuntimeException('Cue timing exceeds the lesson duration.');
        $lines = preg_split('/\R/u', $text) ?: [];
        if (count($lines) > (int) ($rules['max_lines'] ?? 2)) throw new RuntimeException('A cue contains too many subtitle lines.');
        foreach ($lines as $line) if (mb_strlen($line, 'UTF-8') > (int) ($rules['max_line_chars'] ?? 42)) throw new RuntimeException('A cue line exceeds the configured character limit.');
        if (mb_strlen($text, 'UTF-8') / ($duration / 1000) > (int) ($rules['max_reading_cps'] ?? 50)) throw new RuntimeException('This cue exceeds the maximum reading speed.');
        if ($validateNeighbors) {
            $prior = LessonSubtitleTrackCue::where('track_id', $track->id)->where('cue_order', '<', $cue->cue_order)->orderByDesc('cue_order')->first();
            $next = LessonSubtitleTrackCue::where('track_id', $track->id)->where('cue_order', '>', $cue->cue_order)->orderBy('cue_order')->first();
            if (($prior && $startMs < (int) $prior->end_ms) || ($next && $endMs > (int) $next->start_ms)) throw new RuntimeException('Cue timing overlaps or crosses a neighboring cue.');
        }
    }

    private function payload(Lesson $lesson, LessonSubtitleTrack $track, array $cues): array
    {
        $items = array_map(fn ($cue) => $this->cuePayload($cue), $cues);
        $durationMs = $lesson->duration_seconds ? (int) round((float) $lesson->duration_seconds * 1000)
            : max(array_map(fn ($cue) => (int) $cue->end_ms, $cues));
        return ['track_id' => $track->id, 'track' => ['filename' => $track->filename, 'source_type' => 'uploaded',
                'language' => $track->language, 'label' => $track->label, 'approval_status' => $track->approval_status],
            'status' => $track->approval_status === 'approved' ? 'approved' : 'needs_timestamp_review',
            'language' => $track->language, 'cues' => $items,
            'audio_duration_ms' => $durationMs, 'audio_timeline_start_ms' => 0,
            'progress' => ['total' => count($items), 'corrected' => count(array_filter($items, fn ($item) => $item['revision'] > 0)),
                'needs_review' => count(array_filter($items, fn ($item) => !$item['validation']['valid']))]];
    }

    private function cuePayload(LessonSubtitleTrackCue $cue): array
    {
        $rules = config('subtitle_cues.rules', []);
        $lines = preg_split('/\R/u', trim($cue->text)) ?: [];
        $duration = (int) $cue->end_ms - (int) $cue->start_ms;
        $reading = $duration > 0 ? mb_strlen(trim($cue->text), 'UTF-8') / ($duration / 1000) : INF;
        $valid = $duration >= (int) ($rules['min_duration_ms'] ?? 50) && $duration <= (int) ($rules['max_duration_ms'] ?? 15000)
            && count($lines) <= (int) ($rules['max_lines'] ?? 2)
            && max(array_map(fn ($line) => mb_strlen($line, 'UTF-8'), $lines)) <= (int) ($rules['max_line_chars'] ?? 42)
            && $reading <= (int) ($rules['max_reading_cps'] ?? 50);
        return ['id' => $cue->uuid, 'order' => (int) $cue->cue_order, 'text' => $cue->text,
            'start_ms' => (int) $cue->start_ms, 'end_ms' => (int) $cue->end_ms,
            'original_start_ms' => (int) $cue->original_start_ms, 'original_end_ms' => (int) $cue->original_end_ms,
            'revision' => (int) $cue->revision, 'correction_status' => $cue->revision ? 'corrected' : 'pending',
            'validation_status' => $valid ? 'valid' : 'needs_review',
            'validation' => ['valid' => $valid, 'duration_ms' => $duration, 'line_count' => count($lines),
                'within_duration_limits' => $duration >= (int) ($rules['min_duration_ms'] ?? 50) && $duration <= (int) ($rules['max_duration_ms'] ?? 15000),
                'within_two_lines' => count($lines) <= (int) ($rules['max_lines'] ?? 2), 'reading_speed_acceptable' => $reading <= (int) ($rules['max_reading_cps'] ?? 50),
                'reading_speed_cps' => is_finite($reading) ? $reading : null, 'maximum_reading_cps' => (int) ($rules['max_reading_cps'] ?? 50),
                'warnings' => $valid ? [] : ['Cue timing or readability requires review.']]];
    }

    private function timestampMs(string $timestamp): int
    {
        preg_match('/^(\d{2}):(\d{2}):(\d{2}),(\d{3})$/', $timestamp, $m);
        return (((int) $m[1] * 60 + (int) $m[2]) * 60 + (int) $m[3]) * 1000 + (int) $m[4];
    }

    private function formatTimestamp(int $ms): string
    {
        return sprintf('%02d:%02d:%02d,%03d', intdiv($ms, 3600000), intdiv($ms % 3600000, 60000), intdiv($ms % 60000, 1000), $ms % 1000);
    }

    private function convertVttToSrt(string $contents): string
    {
        $contents = preg_replace('/^\xEF\xBB\xBF/', '', $contents, 1) ?? $contents;
        $contents = preg_replace('/^WEBVTT[^\r\n]*(?:\R|$)/', '', $contents, 1) ?? $contents;
        $blocks = preg_split('/\R\s*\R/u', trim($contents)) ?: [];
        $out = []; $index = 0;
        foreach ($blocks as $block) {
            $lines = preg_split('/\R/u', trim($block)) ?: [];
            $timing = isset($lines[0]) && str_contains($lines[0], '-->') ? 0 : (isset($lines[1]) && str_contains($lines[1], '-->') ? 1 : null);
            if ($timing === null) continue;
            $timingText = preg_replace('/(\d{2}:\d{2}:\d{2})\.(\d{3})/', '$1,$2', $lines[$timing]);
            if (!is_string($timingText) || !preg_match('/^\d{2}:\d{2}:\d{2},\d{3}\s+-->\s+\d{2}:\d{2}:\d{2},\d{3}$/', $timingText)) continue;
            $out[] = (++$index)."\n".$timingText."\n".implode("\n", array_slice($lines, $timing + 1));
        }
        if (!$out) throw new RuntimeException('The VTT source contains no supported subtitle cues.');
        return implode("\n\n", $out)."\n";
    }
}
