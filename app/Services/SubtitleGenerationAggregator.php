<?php

namespace App\Services;

use App\Models\SubtitleGeneration;
use App\Models\SubtitleGenerationChunk;
use RuntimeException;

/** Validates the chunk barrier and builds one deterministic, generation-wide English SRT. */
class SubtitleGenerationAggregator
{
    private const COVERAGE_TOLERANCE_SECONDS = 0.10;
    public const TIMESTAMP_TOLERANCE_SECONDS = 0.03;

    public function __construct(
        private readonly SubtitleGenerationService $generations,
        private readonly SubtitleSrtCueService $srt,
    ) {}

    /** Called after each terminal chunk update. Repeated calls are safe. */
    public function coordinate(string $generationUuid): string
    {
        $generation = SubtitleGeneration::query()->where('uuid', $generationUuid)->first();
        if (!$generation || !$this->generations->isActive($generation)) return 'stale';
        if ($generation->status === 'ready_for_review') return 'ready';
        if ($generation->status === 'english_approved') return 'approved';
        if (in_array($generation->status, ['failed', 'superseded'], true)) return $generation->status;

        $chunks = SubtitleGenerationChunk::query()->where('generation_id', $generation->id)->orderBy('chunk_index')->get();
        if ($generation->expected_chunk_count < 1 || $chunks->count() !== $generation->expected_chunk_count) {
            $registeredIndexes = $chunks->pluck('chunk_index')->map(fn ($index): int => (int) $index)->all();
            $this->generations->recordAggregationDiagnostics($generationUuid, [
                'state' => 'waiting_for_registered_chunks',
                'expected_chunk_count' => (int) $generation->expected_chunk_count,
                'actual_chunk_count' => $chunks->count(),
                'missing_chunk_indexes' => (int) $generation->expected_chunk_count > 0
                    ? array_values(array_diff(range(1, (int) $generation->expected_chunk_count), $registeredIndexes)) : [],
            ]);
            return 'waiting';
        }

        $nonterminal = $chunks->filter(fn (SubtitleGenerationChunk $chunk): bool => !in_array($chunk->status, ['succeeded', 'failed'], true));
        if ($nonterminal->isNotEmpty()) {
            $this->generations->recordAggregationDiagnostics($generationUuid, [
                'state' => 'waiting_for_chunks',
                'expected_chunk_count' => (int) $generation->expected_chunk_count,
                'succeeded_chunk_count' => $chunks->where('status', 'succeeded')->count(),
                'failed_chunk_count' => $chunks->where('status', 'failed')->count(),
                'failed_chunk_indexes' => $chunks->where('status', 'failed')->pluck('chunk_index')->values()->all(),
                'pending_chunk_indexes' => $nonterminal->pluck('chunk_index')->values()->all(),
            ]);
            return 'waiting';
        }

        $failed = $chunks->where('status', 'failed')->pluck('chunk_index')->values()->all();
        if ($failed !== []) {
            $metadata = ['state' => 'blocked_failed_chunks', 'failed_chunk_indexes' => $failed,
                'expected_chunk_count' => (int) $generation->expected_chunk_count];
            $this->generations->recordAggregationDiagnostics($generationUuid, $metadata, true,
                'ChunkTranscriptionFailed', 'One or more audio chunks failed after retries. Start a fresh generation to retry the lesson.');
            return 'failed';
        }

        try {
            // The publication transaction re-reads and locks the complete chunk
            // set, then builds from that exact snapshot before publishing it.
            if (!$this->generations->publishAggregate(
                $generationUuid,
                fn (SubtitleGeneration $lockedGeneration, array $lockedChunks): array =>
                    $this->build($lockedGeneration, $lockedChunks),
            )) return 'stale';
            return 'ready';
        } catch (UnexpectedSubtitleLanguageException $exception) {
            $this->generations->recordAggregationDiagnostics($generationUuid, [
                'state' => 'unexpected_language', 'detected_script' => 'Hangul',
                'warning' => $exception->getMessage(),
            ], true, 'UnexpectedSubtitleLanguage', $exception->getMessage());
            return 'failed';
        } catch (UnresolvedWordTimestampsException $exception) {
            $this->generations->recordAggregationDiagnostics($generationUuid, [
                'state' => 'needs_timestamp_review', 'unresolved_timestamp_count' => count($exception->issues),
                'timestamp_issues' => $exception->issues,
                'expected_chunk_count' => (int) $generation->expected_chunk_count,
            ], false, 'UnresolvedWordTimestamps', $exception->getMessage(), 'needs_timestamp_review');
            return 'needs_timestamp_review';
        } catch (RuntimeException $exception) {
            $this->generations->recordAggregationDiagnostics($generationUuid, [
                'state' => 'blocked_validation', 'reason' => $exception->getMessage(),
                'expected_chunk_count' => (int) $generation->expected_chunk_count,
            ], true, 'AggregateValidationFailed', $exception->getMessage());
            return 'failed';
        }
    }

    /** Public for fixture-based focused tests; production coordination uses coordinate(). */
    public function build(SubtitleGeneration $generation, array $chunks): array
    {
        if ($generation->expected_chunk_count < 1 || count($chunks) !== $generation->expected_chunk_count) {
            throw new RuntimeException('Expected chunk records are missing; aggregation is blocked.');
        }
        usort($chunks, fn (SubtitleGenerationChunk $a, SubtitleGenerationChunk $b): int => $a->chunk_index <=> $b->chunk_index);
        foreach ($chunks as $position => $chunk) {
            if ((int) $chunk->chunk_index !== $position + 1 || $chunk->status !== 'succeeded') {
                throw new RuntimeException('Every expected chunk must exist in order and succeed before aggregation.');
            }
            if (!is_array($chunk->normalized_result)) throw new RuntimeException("Chunk {$chunk->chunk_index} has no normalized word result.");
        }

        $audioRanges = [];
        $wordSets = [];
        $timestampDiagnostics = [];
        $corrections = app(SubtitleGenerationTimestampCorrectionService::class);
        foreach ($chunks as $chunk) {
            $offset = (float) $chunk->timeline_offset_seconds;
            $duration = (float) $chunk->duration_seconds;
            $end = $offset + $duration;
            $audioRanges[] = ['start' => $offset, 'end' => $end, 'chunk_index' => (int) $chunk->chunk_index];
            $effectiveResult = $corrections->effectiveResult($chunk);
            $issues = $corrections->timestampIssues($chunk, $effectiveResult);
            $correctionCount = $chunk->timestampCorrections()
                ->where('generation_id', $generation->id)->where('chunk_id', $chunk->id)->count();
            $timestampDiagnostics[] = ['chunk_index' => (int) $chunk->chunk_index,
                'word_count' => count($effectiveResult['words'] ?? []), 'invalid_timestamp_count' => count($issues),
                'corrected_timestamp_count' => $correctionCount];
            $wordSets[] = $this->validateChunkWords($chunk, $offset, $duration, $effectiveResult, $issues);
        }

        $expectedStart = $generation->expected_timeline_start_seconds !== null
            ? (float) $generation->expected_timeline_start_seconds : $audioRanges[0]['start'];
        $expectedEnd = $generation->expected_timeline_end_seconds !== null
            ? (float) $generation->expected_timeline_end_seconds : max(array_column($audioRanges, 'end'));
        $this->validateAudioCoverage($audioRanges, $expectedStart, $expectedEnd);

        $duplicates = $this->overlapDuplicateKeys($audioRanges, $wordSets);
        $allWords = [];
        foreach ($wordSets as $words) {
            foreach ($words as $word) {
                if (!isset($duplicates[$this->identity($word)])) $allWords[] = $word;
            }
        }
        usort($allWords, fn (array $a, array $b): int =>
            ($a['start'] <=> $b['start']) ?: ($a['end'] <=> $b['end']) ?: ($a['chunk_index'] <=> $b['chunk_index']) ?: ($a['source_word_index'] <=> $b['source_word_index']));
        if ($allWords === []) throw new RuntimeException('The aggregate contains no usable timed words.');
        $this->validateLessonWords($allWords, $expectedStart, $expectedEnd);

        // Reject only substantial Hangul output. English transcripts may contain
        // foreign names, so isolated non-Latin words are not enough to block review.
        $transcriptText = implode(' ', array_map(fn (SubtitleGenerationChunk $chunk): string =>
            (string) ($chunk->normalized_result['text'] ?? ''), $chunks));
        preg_match_all('/\\p{Hangul}/u', $transcriptText, $hangulMatches);
        $hangulCount = count($hangulMatches[0]);
        $letterCount = preg_match_all('/\\p{L}/u', $transcriptText);
        if ($hangulCount >= 5 && $letterCount > 0 && ($hangulCount / $letterCount) >= 0.35) {
            throw new UnexpectedSubtitleLanguageException('Whisper-1 returned substantial Korean text for an English subtitle request. The draft was held back from review and existing approved subtitles were preserved. Check the audio source and retry.');
        }

        $cues = $this->makeCues($allWords);
        $this->validateCues($cues, $expectedStart, $expectedEnd);
        $srtText = $this->srt->render($cues);
        // Reparse the rendered artifact so indexes, formatting, and SRT timestamps are validated too.
        $parsed = $this->srt->parse($srtText);
        if (count($parsed) !== count($cues)) throw new RuntimeException('The generated SRT failed its round-trip cue validation.');

        $metadata = [
            'state' => 'validated', 'expected_chunk_count' => count($chunks),
            'succeeded_chunk_count' => count($chunks), 'word_count' => count($allWords),
            'overlap_duplicate_count' => count($duplicates),
            'audio_timeline_start_seconds' => round($expectedStart, 3),
            'audio_timeline_end_seconds' => round($expectedEnd, 3),
            'audio_timeline_coverage_seconds' => round($expectedEnd - $expectedStart, 3),
            'speech_start_seconds' => round($allWords[0]['start'], 3),
            'speech_end_seconds' => round(max(array_column($allWords, 'end')), 3),
            'cue_count' => count($cues), 'srt_sha256' => hash('sha256', $srtText),
            'validation' => ['all_chunks_succeeded' => true, 'all_word_timestamps_valid' => true,
                'audio_coverage_contiguous' => true, 'chronological_words' => true, 'srt_cues_valid' => true],
            'overlap_tie_break' => 'For the same normalized token with strongly overlapping word intervals, retain the lower chunk index; source word indexes break remaining ties.',
            'timestamp_correction_count' => array_sum(array_column($timestampDiagnostics, 'corrected_timestamp_count')),
            'unresolved_timestamp_count' => 0,
            'timestamp_diagnostics_by_chunk' => $timestampDiagnostics,
        ];

        return ['srt' => $srtText, 'metadata' => $metadata, 'words' => $allWords, 'cues' => $cues];
    }

    private function validateChunkWords(SubtitleGenerationChunk $chunk, float $offset, float $registeredDuration, array $result, array $issues): array
    {
        if (!is_string($result['text'] ?? null) || trim($result['text']) === '' || !is_array($result['words'] ?? null) || $result['words'] === []) {
            throw new RuntimeException("Chunk {$chunk->chunk_index} has incomplete normalized text or words.");
        }
        if ((int) ($result['chunk_index'] ?? 0) !== (int) $chunk->chunk_index
            || !is_numeric($result['timeline_offset_seconds'] ?? null)
            || abs((float) $result['timeline_offset_seconds'] - $offset) > 0.001
            || !is_numeric($result['duration_seconds'] ?? null) || !is_finite((float) $result['duration_seconds'])
            || (float) $result['duration_seconds'] <= 0
            || (float) $result['duration_seconds'] > $registeredDuration + self::TIMESTAMP_TOLERANCE_SECONDS) {
            throw new RuntimeException("Chunk {$chunk->chunk_index} normalized coordinates do not match its registered audio.");
        }
        if ($issues !== []) throw new UnresolvedWordTimestampsException(array_map(
            fn (array $issue): array => ['chunk_index' => (int) $chunk->chunk_index] + $issue, $issues));

        $words = [];
        $previousStart = $previousEnd = null;
        foreach (array_values($result['words']) as $position => $word) {
            if (!is_array($word) || !is_string($word['text'] ?? null) || trim($word['text']) === ''
                || ($word['status'] ?? null) !== 'timed'
                || !is_numeric($word['start'] ?? null) || !is_numeric($word['end'] ?? null)) {
                throw new RuntimeException("Chunk {$chunk->chunk_index} contains a missing or unreliable word timestamp at index {$position}.");
            }
            $start = (float) $word['start'];
            $end = (float) $word['end'];
            if (!is_finite($start) || !is_finite($end) || $start < 0 || $end <= $start
                || $end > (float) $result['duration_seconds'] + self::TIMESTAMP_TOLERANCE_SECONDS
                || $end > $registeredDuration + self::TIMESTAMP_TOLERANCE_SECONDS
                || ($previousStart !== null && ($start < $previousStart || $end < $previousEnd))) {
                throw new RuntimeException("Chunk {$chunk->chunk_index} has out-of-bounds or unordered word timestamps at index {$position}.");
            }
            $sourceIndex = is_numeric($word['source_word_index'] ?? null) ? (int) $word['source_word_index'] : $position;
            $words[] = [
                'text' => trim($word['text']), 'start' => $offset + $start, 'end' => $offset + $end,
                'chunk_index' => (int) $chunk->chunk_index, 'source_word_index' => $sourceIndex,
            ];
            $previousStart = $start;
            $previousEnd = $end;
        }
        return $words;
    }

    private function validateAudioCoverage(array $ranges, float $expectedStart, float $expectedEnd): void
    {
        if (!is_finite($expectedStart) || !is_finite($expectedEnd) || $expectedStart < 0 || $expectedEnd <= $expectedStart) {
            throw new RuntimeException('The expected lesson audio bounds are invalid.');
        }
        $cursor = $expectedStart;
        foreach ($ranges as $range) {
            if (abs($range['start'] - $expectedStart) <= self::COVERAGE_TOLERANCE_SECONDS && $cursor === $expectedStart) {
                $cursor = $range['end'];
                continue;
            }
            if ($range['start'] > $cursor + self::COVERAGE_TOLERANCE_SECONDS) {
                throw new RuntimeException("Audio coverage has a gap before chunk {$range['chunk_index']}.");
            }
            $cursor = max($cursor, $range['end']);
        }
        if (abs($cursor - $expectedEnd) > self::COVERAGE_TOLERANCE_SECONDS) {
            throw new RuntimeException('Registered chunk audio does not cover the expected lesson audio bounds.');
        }
    }

    private function overlapDuplicateKeys(array $ranges, array $wordSets): array
    {
        $duplicates = [];
        for ($i = 0; $i < count($ranges) - 1; $i++) {
            $overlapStart = max($ranges[$i]['start'], $ranges[$i + 1]['start']);
            $overlapEnd = min($ranges[$i]['end'], $ranges[$i + 1]['end']);
            if ($overlapEnd <= $overlapStart) continue;
            $left = array_values(array_filter($wordSets[$i], fn (array $word): bool => $word['end'] > $overlapStart && $word['start'] < $overlapEnd));
            $right = array_values(array_filter($wordSets[$i + 1], fn (array $word): bool => $word['end'] > $overlapStart && $word['start'] < $overlapEnd));
            $a = $b = 0;
            while ($a < count($left) && $b < count($right)) {
                $leftWord = $left[$a];
                $rightWord = $right[$b];
                $intersection = min($leftWord['end'], $rightWord['end']) - max($leftWord['start'], $rightWord['start']);
                $shorterDuration = min($leftWord['end'] - $leftWord['start'], $rightWord['end'] - $rightWord['start']);
                $sameToken = $this->tokenKey($leftWord['text']) !== ''
                    && $this->tokenKey($leftWord['text']) === $this->tokenKey($rightWord['text']);
                if ($sameToken && $intersection >= min(0.05, $shorterDuration * 0.5) && $intersection >= $shorterDuration * 0.5) {
                    // The same spoken token must occupy substantially the same absolute audio interval.
                    // Retain the lower chunk index on ties, independent of completion order.
                    $duplicates[$this->identity($rightWord)] = true;
                    $a++;
                    $b++;
                } elseif ($leftWord['end'] <= $rightWord['end']) {
                    $a++;
                } else {
                    $b++;
                }
            }
        }
        return $duplicates;
    }

    private function validateLessonWords(array $words, float $expectedStart, float $expectedEnd): void
    {
        $previousStart = $previousEnd = null;
        foreach ($words as $position => $word) {
            if (!is_finite($word['start']) || !is_finite($word['end']) || $word['start'] < $expectedStart - self::TIMESTAMP_TOLERANCE_SECONDS
                || $word['end'] > $expectedEnd + self::TIMESTAMP_TOLERANCE_SECONDS
                || ($previousStart !== null && ($word['start'] < $previousStart || $word['end'] < $previousEnd))) {
                throw new RuntimeException("The combined word timeline has an unresolved ordering or lesson-bound conflict at word {$position}.");
            }
            $previousStart = $word['start'];
            $previousEnd = $word['end'];
        }
    }

    private function makeCues(array $words): array
    {
        $groups = [];
        $current = [];
        foreach ($words as $word) {
            $previous = $current === [] ? null : $current[array_key_last($current)];
            $startsNewCue = $previous !== null && (
                $word['start'] - $previous['end'] >= 1.5
                || $word['end'] - $current[0]['start'] > 6.5
                || count($current) >= 12
            );
            if ($startsNewCue) { $groups[] = $current; $current = []; }
            $current[] = $word;
        }
        if ($current !== []) $groups[] = $current;

        $cues = [];
        foreach ($groups as $index => $group) {
            $text = implode(' ', array_map(fn (array $word): string => trim($word['text']), $group));
            $startMs = (int) round($group[0]['start'] * 1000);
            $endMs = (int) round($group[array_key_last($group)]['end'] * 1000);
            if ($endMs <= $startMs) throw new RuntimeException('A generated subtitle cue has zero or negative duration.');
            $cues[] = ['index' => $index + 1, 'start' => $this->formatTimestamp($startMs), 'end' => $this->formatTimestamp($endMs), 'text' => $text];
        }
        return $cues;
    }

    private function validateCues(array $cues, float $expectedStart, float $expectedEnd): void
    {
        if ($cues === []) throw new RuntimeException('No valid subtitle cues were generated.');
        $previousEnd = -1;
        foreach ($cues as $position => $cue) {
            if ($cue['index'] !== $position + 1 || trim($cue['text']) === '') throw new RuntimeException('A generated subtitle cue has an invalid index or empty text.');
            $start = $this->timestampSeconds($cue['start']);
            $end = $this->timestampSeconds($cue['end']);
            if ($start < $expectedStart - self::TIMESTAMP_TOLERANCE_SECONDS || $end > $expectedEnd + self::TIMESTAMP_TOLERANCE_SECONDS
                || $end <= $start || $start < $previousEnd) throw new RuntimeException('Generated SRT cues are not valid and chronological within the lesson timeline.');
            $previousEnd = $end;
        }
    }

    private function tokenKey(string $text): string
    {
        return mb_strtolower(preg_replace('/[^\pL\pN]+/u', '', $text) ?? '', 'UTF-8');
    }

    private function identity(array $word): string
    {
        return $word['chunk_index'].':'.$word['source_word_index'];
    }

    private function formatTimestamp(int $milliseconds): string
    {
        $hours = intdiv($milliseconds, 3_600_000);
        $minutes = intdiv($milliseconds % 3_600_000, 60_000);
        $seconds = intdiv($milliseconds % 60_000, 1000);
        $millis = $milliseconds % 1000;
        return sprintf('%02d:%02d:%02d,%03d', $hours, $minutes, $seconds, $millis);
    }

    private function timestampSeconds(string $timestamp): float
    {
        if (!preg_match('/^(\d{2,}):(\d{2}):(\d{2}),(\d{3})$/', $timestamp, $matches)) {
            throw new RuntimeException('The generated SRT contains an invalid cue timestamp.');
        }
        return (((int) $matches[1] * 60 + (int) $matches[2]) * 60 + (int) $matches[3]) + ((int) $matches[4] / 1000);
    }
}
