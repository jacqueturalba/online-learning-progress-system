<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SubtitleGenerationWordTimestampCorrection extends Model
{
    protected $fillable = [
        'generation_id', 'chunk_id', 'source_word_index', 'start_seconds', 'end_seconds', 'revision', 'corrected_by',
    ];

    protected function casts(): array
    {
        return [
            'source_word_index' => 'integer',
            'revision' => 'integer',
            'start_seconds' => 'decimal:3',
            'end_seconds' => 'decimal:3',
        ];
    }

    public function generation(): BelongsTo
    {
        return $this->belongsTo(SubtitleGeneration::class, 'generation_id');
    }

    public function chunk(): BelongsTo
    {
        return $this->belongsTo(SubtitleGenerationChunk::class, 'chunk_id');
    }

    public function administrator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'corrected_by');
    }
}
