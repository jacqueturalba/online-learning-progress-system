<?php

namespace App\Services;

use RuntimeException;

class UnresolvedWordTimestampsException extends RuntimeException
{
    public function __construct(public readonly array $issues)
    {
        parent::__construct('One or more word timestamps need administrator review.');
    }
}
