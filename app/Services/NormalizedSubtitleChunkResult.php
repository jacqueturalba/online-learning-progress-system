<?php

namespace App\Services;

/** Provider-neutral chunk output contract consumed by the future generation aggregator. */
final readonly class NormalizedSubtitleChunkResult
{
    public function __construct(
        public string $text,
        public array $words,
        public float $durationSeconds,
        public int $chunkIndex,
        public float $timelineOffsetSeconds,
        public array $diagnostics = [],
    ) {
        if ($chunkIndex < 1 || !is_finite($durationSeconds) || $durationSeconds <= 0
            || !is_finite($timelineOffsetSeconds) || $timelineOffsetSeconds < 0) {
            throw new \InvalidArgumentException('The normalized subtitle chunk has invalid duration, index, or offset.');
        }
    }

    public function toArray(): array
    {
        return [
            'text' => $this->text,
            'words' => $this->words,
            'duration_seconds' => $this->durationSeconds,
            'chunk_index' => $this->chunkIndex,
            'timeline_offset_seconds' => $this->timelineOffsetSeconds,
            'diagnostics' => $this->diagnostics,
        ];
    }
}
