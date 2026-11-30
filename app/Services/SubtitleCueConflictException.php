<?php

namespace App\Services;

use RuntimeException;

class SubtitleCueConflictException extends RuntimeException
{
    public function __construct(public readonly int $currentRevision)
    {
        parent::__construct('This cue was changed by another administrator. Refresh its timing history before saving again.');
    }
}
