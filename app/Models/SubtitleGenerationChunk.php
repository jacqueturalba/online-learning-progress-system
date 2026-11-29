<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SubtitleGenerationChunk extends Model
{
    protected $fillable = [
        'generation_id', 'chunk_index', 'audio_path', 'timeline_offset_seconds', 'duration_seconds',
        'status', 'ai_operation_usage_id', 'artifact_references', 'error_code', 'error_message',
        'normalized_result', 'started_at', 'completed_at',
    ];

    protected function casts(): array
    {
        return [
            'chunk_index' => 'integer',
            'timeline_offset_seconds' => 'decimal:3',
            'duration_seconds' => 'decimal:3',
            'artifact_references' => 'array',
            'normalized_result' => 'array',
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
        ];
    }

    public function generation(): BelongsTo
    {
        return $this->belongsTo(SubtitleGeneration::class, 'generation_id');
    }

    public function aiOperation(): BelongsTo
    {
        return $this->belongsTo(AiOperationUsage::class, 'ai_operation_usage_id');
    }

    public function timestampCorrections(): HasMany
    {
        return $this->hasMany(SubtitleGenerationWordTimestampCorrection::class, 'chunk_id');
    }
}
