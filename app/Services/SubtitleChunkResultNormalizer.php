<?php

namespace App\Services;

use App\Models\SubtitleGenerationChunk;
use RuntimeException;

/** Adapts engine responses to the provider-neutral normalized chunk contract. */
class SubtitleChunkResultNormalizer
{
    public function fromWhisper1(array $response, SubtitleGenerationChunk $chunk): NormalizedSubtitleChunkResult
    {
        $text = $response['text'] ?? null;
        $duration = $response['duration_seconds'] ?? null;
        $apiWords = $response['words'] ?? null;
        if (!is_string($text) || !is_numeric($duration) || !is_finite((float) $duration) || (float) $duration <= 0
            || !is_array($apiWords)) {
            throw new RuntimeException('Whisper-1 returned data that cannot be normalized as a subtitle chunk.');
        }

        $words = [];
        $invalidTimestampCount = 0;
        $timestampOrderViolations = [];
        $previousStart = null;
        $previousEnd = null;
        foreach (array_values($apiWords) as $wordIndex => $word) {
            $wordText = is_array($word) && is_string($word['word'] ?? null) ? $word['word'] : '';
            $start = is_array($word) && is_numeric($word['start'] ?? null) ? (float) $word['start'] : null;
            $end = is_array($word) && is_numeric($word['end'] ?? null) ? (float) $word['end'] : null;
            $valid = $wordText !== '' && $start !== null && $end !== null && is_finite($start) && is_finite($end)
                && $start >= 0 && $end > $start && $end <= (float) $duration;
            $ordered = $valid && ($previousStart === null || ($start >= $previousStart && $end >= $previousEnd));
            if ($valid && !$ordered) {
                $timestampOrderViolations[] = ['word_index' => $wordIndex, 'word' => $wordText, 'start' => $start, 'end' => $end];
                $valid = false;
            }
            if (!$valid) $invalidTimestampCount++;
            else { $previousStart = $start; $previousEnd = $end; }

            $words[] = [
                'text' => $wordText,
                'start' => $valid ? $start : null,
                'end' => $valid ? $end : null,
                'status' => $valid ? 'timed' : 'invalid_timestamp',
                'source_word_index' => $wordIndex,
            ];
        }

        return new NormalizedSubtitleChunkResult(
            text: $text,
            words: $words,
            durationSeconds: (float) $duration,
            chunkIndex: (int) $chunk->chunk_index,
            timelineOffsetSeconds: (float) $chunk->timeline_offset_seconds,
            diagnostics: [
                'engine' => 'openai_whisper1',
                'api_word_count' => count($apiWords),
                'invalid_timestamp_count' => $invalidTimestampCount,
                'timestamp_order_violations' => $timestampOrderViolations,
                'request_duration_ms' => is_numeric($response['request_duration_ms'] ?? null) ? (int) $response['request_duration_ms'] : null,
                'request_reference' => is_string($response['request_reference'] ?? null) ? $response['request_reference'] : null,
                'usage' => is_array($response['usage'] ?? null) ? $response['usage'] : [],
            ],
        );
    }
}
