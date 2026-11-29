<?php

namespace App\Services;

use RuntimeException;

class TimestampCorrectionConflictException extends RuntimeException
{
    public function __construct(
        public readonly int $currentRevision,
        public readonly float $currentStart,
        public readonly float $currentEnd,
    ) {
        parent::__construct('This word timestamp changed after it was loaded. Refresh the correction before saving again.');
    }
}
