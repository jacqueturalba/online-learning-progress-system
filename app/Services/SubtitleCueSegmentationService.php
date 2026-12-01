<?php

namespace App\Services;

/** Readability-first segmentation from immutable word text and source timing data. */
class SubtitleCueSegmentationService
{
    public function segment(array $words, array $rules = []): array
    {
        $rules = array_merge(['max_duration_ms' => 15000, 'min_duration_ms' => 50, 'max_line_chars' => 42,
            'max_lines' => 2, 'max_reading_cps' => 50, 'pause_ms' => 650], $rules);
        $cues = [];
        $current = [];
        foreach ($words as $word) {
            if (trim((string) ($word['text'] ?? '')) === '') continue;
            $candidate = [...$current, $word];
            if ($current !== [] && $this->shouldSplit($current, $word, $candidate, $rules)) {
                $cues[] = $this->makeCue($current, $rules);
                $current = [];
            }
            $current[] = $word;
            if (preg_match('/[.!?]["\'”’)]*$/u', trim((string) $word['text']))) {
                $cues[] = $this->makeCue($current, $rules);
                $current = [];
            }
        }
        if ($current !== []) $cues[] = $this->makeCue($current, $rules);

        return $cues;
    }

    private function shouldSplit(array $current, array $next, array $candidate, array $rules): bool
    {
        $text = $this->text($candidate);
        $lines = $this->wrap($text, $rules['max_line_chars']);
        if (count($lines) > $rules['max_lines']) return true;
        $start = $this->knownStart($current);
        $end = $this->knownEnd($current);
        $nextStart = $next['start_ms'] ?? null;
        $nextEnd = $next['end_ms'] ?? null;
        if ($start !== null && $end !== null && $nextStart !== null && $nextEnd !== null) {
            if ($nextStart - $end >= $rules['pause_ms']) return true;
            if ($nextEnd - $start > $rules['max_duration_ms']) return true;
            $duration = max(1, $nextEnd - $start);
            if (mb_strlen($text, 'UTF-8') / ($duration / 1000) > $rules['max_reading_cps'] && count($current) >= 3) return true;
        }
        $last = trim((string) end($current)['text']);
        return preg_match('/[,;:—–]$/u', $last) === 1 && mb_strlen($this->text($current), 'UTF-8') >= 28;
    }

    private function makeCue(array $words, array $rules): array
    {
        $start = $this->knownStart($words);
        $end = $this->knownEnd($words);
        $allTimed = count(array_filter($words, fn (array $word): bool => is_int($word['start_ms'] ?? null) && is_int($word['end_ms'] ?? null))) === count($words);
        $duration = $start !== null && $end !== null ? $end - $start : null;
        $readingCps = $duration !== null && $duration > 0 ? mb_strlen(trim($this->text($words)), 'UTF-8') / ($duration / 1000) : null;
        $text = implode("\n", $this->wrap($this->text($words), $rules['max_line_chars']));
        $source = [];
        foreach ($words as $word) {
            $chunkId = (int) ($word['chunk_id'] ?? 0);
            if ($chunkId < 1) continue;
            $source[$chunkId] ??= ['chunk_id' => $chunkId, 'source_start_word_index' => (int) $word['source_word_index'], 'source_end_word_index' => (int) $word['source_word_index']];
            $source[$chunkId]['source_start_word_index'] = min($source[$chunkId]['source_start_word_index'], (int) $word['source_word_index']);
            $source[$chunkId]['source_end_word_index'] = max($source[$chunkId]['source_end_word_index'], (int) $word['source_word_index']);
        }
        $status = !$allTimed || $duration === null || $duration < $rules['min_duration_ms'] || $duration > $rules['max_duration_ms']
            || $readingCps === null || $readingCps > $rules['max_reading_cps'] ? 'needs_review' : 'valid';
        return ['text' => $text, 'original_start_ms' => $allTimed ? $start : null, 'original_end_ms' => $allTimed ? $end : null,
            'start_ms' => $allTimed ? $start : null, 'end_ms' => $allTimed ? $end : null,
            'timing_status' => $status, 'sources' => array_values($source),
            'segmentation_metadata' => ['word_count' => count($words), 'duration_ms' => $duration,
                'rules' => $rules, 'manual_timing_required' => !$allTimed]];
    }

    private function text(array $words): string
    {
        $result = '';
        $previous = '';
        foreach ($words as $word) {
            $token = trim((string) ($word['text'] ?? ''));
            if ($token === '') continue;
            if ($result !== '') {
                $previousToken = trim($previous);
                $attachesToPrevious = preg_match('/^[,.;:!?%…،؛؟)\]}»”’"]+/u', $token) === 1
                    || preg_match('/^(?:[’\'](?:s|t|re|ve|ll|d|m)?\b|n\'t\b)/iu', $token) === 1;
                $followsOpeningPunctuation = preg_match('/[(\[{«“‘"]$/u', $previousToken) === 1;
                if (!$attachesToPrevious && !$followsOpeningPunctuation) $result .= ' ';
            }
            $result .= $token;
            $previous = (string) ($word['text'] ?? '');
        }
        return trim(preg_replace('/\s+/u', ' ', $result) ?? $result);
    }

    private function knownStart(array $words): ?int
    {
        $values = array_column($words, 'start_ms');
        $values = array_values(array_filter($values, 'is_int'));
        return $values === [] ? null : min($values);
    }

    private function knownEnd(array $words): ?int
    {
        $values = array_column($words, 'end_ms');
        $values = array_values(array_filter($values, 'is_int'));
        return $values === [] ? null : max($values);
    }

    private function wrap(string $text, int $limit): array
    {
        $lines = [];
        foreach (preg_split('/\s+/u', trim($text), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $word) {
            $last = array_key_last($lines);
            if ($last === null || mb_strlen($lines[$last].' '.$word, 'UTF-8') > $limit) $lines[] = $word;
            else $lines[$last] .= ' '.$word;
        }
        return $lines === [] ? [''] : $lines;
    }
}
