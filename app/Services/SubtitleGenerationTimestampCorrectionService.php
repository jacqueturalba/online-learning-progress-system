<?php

namespace App\Services;

use App\Models\Lesson;
use App\Models\SubtitleGeneration;
use App\Models\SubtitleGenerationChunk;
use App\Models\SubtitleGenerationWordTimestampCorrection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/** Stores administrator timing overrides separately from immutable provider results. */
class SubtitleGenerationTimestampCorrectionService
{
    public const TIMESTAMP_TOLERANCE_SECONDS = 0.03;

    public function __construct(private readonly SubtitleGenerationService $generations) {}

    public function review(Lesson $lesson, string $generationUuid): array
    {
        return $this->generations->withLockedActiveGeneration($generationUuid, (int) $lesson->id,
            ['needs_timestamp_review', 'ready_for_review'], function (SubtitleGeneration $generation): array {
                $chunks = $generation->chunks()->with('aiOperation')->get();
                $issues = [];
                foreach ($chunks as $chunk) {
                    if ($chunk->status !== 'succeeded') continue;
                    $unresolved = collect($this->timestampIssues($chunk))->keyBy('source_word_index');
                    $corrections = $chunk->timestampCorrections()->where('generation_id', $generation->id)
                        ->get()->keyBy('source_word_index');
                    $words = array_values($chunk->normalized_result['words'] ?? []);
                    foreach ($words as $position => $word) {
                        if (!is_array($word)) continue;
                        $sourceIndex = is_numeric($word['source_word_index'] ?? null) ? (int) $word['source_word_index'] : $position;
                        $correction = $corrections->get($sourceIndex);
                        $issue = $unresolved->get($sourceIndex);
                        if (!$issue && !$correction) continue;
                        $issue ??= [
                            'word_position' => $position + 1, 'source_word_index' => $sourceIndex,
                            'text' => (string) ($word['text'] ?? ''), 'problem_code' => 'corrected',
                            'problem' => 'Timestamp corrected manually.', 'corrected' => true, 'resolved' => true,
                            'current_start' => $word['start'] ?? null, 'current_end' => $word['end'] ?? null,
                            'effective_start' => $correction?->start_seconds, 'effective_end' => $correction?->end_seconds,
                            'context' => [],
                        ];
                        $issue['correction_revision'] = $correction?->revision;
                        $issues[] = ['chunk_id' => (int) $chunk->id, 'chunk_index' => (int) $chunk->chunk_index] + $issue;
                    }
                }
                return [
                    'generation_uuid' => $generation->uuid,
                    'status' => $generation->status,
                    'unresolved_count' => count(array_filter($issues, fn (array $issue): bool => !($issue['resolved'] ?? false))),
                    'issues' => $issues,
                ];
            });
    }

    public function save(
        Lesson $lesson,
        string $generationUuid,
        int $chunkIndex,
        int $sourceWordIndex,
        int $wordPosition,
        mixed $start,
        mixed $end,
        int $administratorId,
        ?int $expectedRevision = null,
    ): array {
        if (!is_numeric($start) || !is_numeric($end) || !is_finite((float) $start) || !is_finite((float) $end)) {
            throw new RuntimeException('Start and end times must be finite numeric seconds.');
        }
        $start = (float) $start;
        $end = (float) $end;
        if ($start < 0 || $end <= $start) throw new RuntimeException('End time must be greater than a nonnegative start time.');

        return DB::transaction(function () use ($lesson, $generationUuid, $chunkIndex, $sourceWordIndex, $wordPosition, $start, $end, $administratorId, $expectedRevision): array {
            return $this->generations->withLockedActiveGeneration($generationUuid, (int) $lesson->id,
                ['needs_timestamp_review', 'ready_for_review'], function (SubtitleGeneration $generation) use ($chunkIndex, $sourceWordIndex, $wordPosition, $start, $end, $administratorId, $expectedRevision): array {
                    if ($generation->englishVersions()->exists()) throw new RuntimeException('Word timestamps cannot be changed after English approval.');
                    $chunk = $generation->chunks()->where('chunk_index', $chunkIndex)->lockForUpdate()->firstOrFail();
                    if ($chunk->status !== 'succeeded' || !is_array($chunk->normalized_result)) throw new RuntimeException('The selected chunk has no immutable normalized word result.');
                    $words = array_values($chunk->normalized_result['words'] ?? []);
                    $arrayPosition = $wordPosition - 1;
                    if (!isset($words[$arrayPosition]) || !is_array($words[$arrayPosition])) throw new RuntimeException('The selected word position is no longer present in the normalized result.');
                    $word = $words[$arrayPosition];
                    $storedSourceIndex = is_numeric($word['source_word_index'] ?? null) ? (int) $word['source_word_index'] : $arrayPosition;
                    if ($storedSourceIndex !== $sourceWordIndex) throw new RuntimeException('The selected source word index no longer matches the normalized result.');
                    foreach ($words as $position => $candidate) {
                        if ($position !== $arrayPosition && is_array($candidate)
                            && (is_numeric($candidate['source_word_index'] ?? null) ? (int) $candidate['source_word_index'] : $position) === $sourceWordIndex) {
                            throw new RuntimeException('The source word index is not unique within this chunk.');
                        }
                    }
                    $duration = (float) $chunk->duration_seconds;
                    if ($end > $duration + self::TIMESTAMP_TOLERANCE_SECONDS) throw new RuntimeException('End time exceeds the registered chunk duration.');

                    $correction = SubtitleGenerationWordTimestampCorrection::query()
                        ->where('generation_id', $generation->id)->where('chunk_id', $chunk->id)
                        ->where('source_word_index', $sourceWordIndex)->lockForUpdate()->first();
                    if (!$correction && !collect($this->timestampIssues($chunk))->contains(
                        fn (array $issue): bool => (int) $issue['source_word_index'] === $sourceWordIndex)) {
                        throw new RuntimeException('Only an invalid or unreliable source timestamp can receive a new correction.');
                    }
                    $same = $correction
                        && abs((float) $correction->start_seconds - $start) < 0.0005
                        && abs((float) $correction->end_seconds - $end) < 0.0005;
                    if ($same) {
                        return ['saved' => true, 'changed' => false, 'source_word_index' => $sourceWordIndex,
                            'start_seconds' => round($start, 3), 'end_seconds' => round($end, 3),
                            'revision' => (int) $correction->revision];
                    }
                    if ($correction && $expectedRevision !== (int) $correction->revision) {
                        throw new TimestampCorrectionConflictException((int) $correction->revision,
                            (float) $correction->start_seconds, (float) $correction->end_seconds);
                    }
                    if (!$correction && $expectedRevision !== null) {
                        throw new TimestampCorrectionConflictException(0, (float) ($word['start'] ?? 0), (float) ($word['end'] ?? 0));
                    }
                    if (!$same) {
                        if ($correction) $correction->update(['start_seconds' => $start, 'end_seconds' => $end,
                            'corrected_by' => $administratorId, 'revision' => (int) $correction->revision + 1]);
                        else $correction = SubtitleGenerationWordTimestampCorrection::query()->create([
                            'generation_id' => $generation->id, 'chunk_id' => $chunk->id,
                            'source_word_index' => $sourceWordIndex, 'start_seconds' => $start,
                            'end_seconds' => $end, 'revision' => 1, 'corrected_by' => $administratorId,
                        ]);

                        $metadata = is_array($generation->validation_metadata) ? $generation->validation_metadata : [];
                        unset($metadata['english_review_draft']);
                        $metadata['timestamp_review'] = ['updated_at' => now()->toIso8601String(), 'last_corrected_chunk_index' => $chunkIndex];
                        $generation->update([
                            'status' => 'needs_timestamp_review', 'aggregate_srt_reference' => null,
                            'validation_metadata' => $metadata, 'completed_at' => null,
                            'error_code' => null, 'error_message' => null,
                        ]);
                    }

                    return ['saved' => true, 'changed' => !$same, 'source_word_index' => $sourceWordIndex,
                        'start_seconds' => round($start, 3), 'end_seconds' => round($end, 3),
                        'revision' => (int) $correction->revision];
                });
        });
    }

    /** Return an effective copy; never mutate normalized_result or provider response data. */
    public function effectiveResult(SubtitleGenerationChunk $chunk): array
    {
        $result = is_array($chunk->normalized_result) ? $chunk->normalized_result : [];
        $words = array_values(is_array($result['words'] ?? null) ? $result['words'] : []);
        $corrections = SubtitleGenerationWordTimestampCorrection::query()->where('generation_id', $chunk->generation_id)
            ->where('chunk_id', $chunk->id)->get()->keyBy('source_word_index');
        foreach ($words as $position => &$word) {
            if (!is_array($word)) continue;
            $sourceIndex = is_numeric($word['source_word_index'] ?? null) ? (int) $word['source_word_index'] : $position;
            $correction = $corrections->get($sourceIndex);
            if (!$correction) continue;
            $word['start'] = (float) $correction->start_seconds;
            $word['end'] = (float) $correction->end_seconds;
            $word['status'] = 'timed';
            $word['manually_corrected'] = true;
        }
        unset($word);
        $result['words'] = $words;
        return $result;
    }

    /** @return array<int, array<string, mixed>> */
    public function timestampIssues(SubtitleGenerationChunk $chunk, ?array $effectiveResult = null): array
    {
        $chunk->loadMissing('aiOperation');
        $result = $effectiveResult ?? $this->effectiveResult($chunk);
        $words = $result['words'] ?? [];
        $duration = (float) $chunk->duration_seconds;
        $previousStart = $previousEnd = null;
        $issues = [];
        foreach (array_values($words) as $position => $word) {
            if (!is_array($word)) {
                $issues[] = $this->issue($chunk, $position, [], 'word_data_invalid', 'Word timing data is missing or invalid.', false);
                continue;
            }
            $sourceIndex = is_numeric($word['source_word_index'] ?? null) ? (int) $word['source_word_index'] : $position;
            $start = $word['start'] ?? null;
            $end = $word['end'] ?? null;
            $problem = null;
            if (!is_numeric($start) || !is_numeric($end)) $problem = 'timestamp_missing_or_nonnumeric';
            elseif (!is_finite((float) $start) || !is_finite((float) $end)) $problem = 'timestamp_nonfinite';
            elseif ((float) $start < 0) $problem = 'negative_start';
            elseif ((float) $end <= (float) $start) $problem = (float) $end === (float) $start ? 'zero_duration' : 'negative_duration';
            elseif ((float) $end > $duration + self::TIMESTAMP_TOLERANCE_SECONDS) $problem = 'exceeds_chunk_duration';
            elseif (($word['status'] ?? null) !== 'timed') $problem = 'timestamp_marked_unreliable';
            elseif ($previousStart !== null && ((float) $start < $previousStart || (float) $end < $previousEnd)) $problem = 'timestamp_order_violation';
            if ($problem !== null) {
                $raw = $this->rawWord($chunk, $sourceIndex);
                $context = [];
                foreach ([$position - 1, $position + 1] as $neighbor) {
                    if (isset($words[$neighbor]) && is_array($words[$neighbor])) $context[] = ['position' => $neighbor + 1, 'text' => (string) ($words[$neighbor]['text'] ?? '')];
                }
                $corrected = (bool) ($word['manually_corrected'] ?? false);
                $issues[] = $this->issue($chunk, $position, $word, $problem, $this->problemLabel($problem), $corrected) + [
                    'resolved' => false,
                    'source_word_index' => $sourceIndex,
                    'current_start' => $raw['start'] ?? $start,
                    'current_end' => $raw['end'] ?? $end,
                    'effective_start' => $start, 'effective_end' => $end,
                    'context' => $context,
                ];
            }
            if (is_numeric($start) && is_numeric($end) && is_finite((float) $start) && is_finite((float) $end)
                && (float) $start >= 0 && (float) $end > (float) $start
                && (float) $end <= $duration + self::TIMESTAMP_TOLERANCE_SECONDS && ($word['status'] ?? null) === 'timed') {
                $previousStart = (float) $start;
                $previousEnd = (float) $end;
            }
        }
        return $issues;
    }

    private function issue(SubtitleGenerationChunk $chunk, int $position, array $word, string $code, string $message, bool $corrected): array
    {
        return ['word_position' => $position + 1, 'source_word_index' => is_numeric($word['source_word_index'] ?? null) ? (int) $word['source_word_index'] : $position,
            'text' => is_string($word['text'] ?? null) ? $word['text'] : '', 'problem_code' => $code,
            'problem' => $message, 'corrected' => $corrected];
    }

    private function rawWord(SubtitleGenerationChunk $chunk, int $sourceIndex): array
    {
        $operation = $chunk->relationLoaded('aiOperation') ? $chunk->aiOperation : $chunk->aiOperation()->first();
        $result = $operation?->result;
        $raw = is_array($result) ? ($result['raw_response'] ?? null) : null;
        if (is_string($raw)) $raw = json_decode($raw, true);
        $word = is_array($raw) && is_array($raw['words'] ?? null) ? ($raw['words'][$sourceIndex] ?? null) : null;
        return is_array($word) ? $word : [];
    }

    private function problemLabel(string $code): string
    {
        return match ($code) {
            'zero_duration' => 'Start and end are equal, so the word has zero duration.',
            'negative_duration' => 'End time is before start time.',
            'negative_start' => 'Start time is negative.',
            'timestamp_nonfinite' => 'Timestamp is not a finite numeric value.',
            'exceeds_chunk_duration' => 'End time exceeds the registered chunk duration.',
            'timestamp_order_violation' => 'Word timestamps move backwards relative to the preceding timed word.',
            'timestamp_marked_unreliable' => 'The normalized result marks this timestamp as unreliable.',
            'word_data_invalid' => 'Word timing data is missing or invalid.',
            default => 'Start or end timestamp is missing or nonnumeric.',
        };
    }
}
