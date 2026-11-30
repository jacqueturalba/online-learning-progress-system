<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SubtitleGeneration extends Model
{
    protected $fillable = [
        'uuid', 'lesson_id', 'processing_method', 'provider', 'source_video_fingerprint',
        'status', 'expected_chunk_count', 'workspace_reference', 'error_code', 'error_message',
        'expected_timeline_start_seconds', 'expected_timeline_end_seconds',
        'aggregate_srt_reference', 'validation_metadata', 'started_at', 'completed_at', 'superseded_at',
    ];

    protected function casts(): array
    {
        return [
            'expected_chunk_count' => 'integer',
            'expected_timeline_start_seconds' => 'decimal:3',
            'expected_timeline_end_seconds' => 'decimal:3',
            'validation_metadata' => 'array',
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
            'superseded_at' => 'datetime',
        ];
    }

    public function lesson(): BelongsTo
    {
        return $this->belongsTo(Lesson::class)->withTrashed();
    }

    public function chunks(): HasMany
    {
        return $this->hasMany(SubtitleGenerationChunk::class, 'generation_id')->orderBy('chunk_index');
    }

    public function englishVersions(): HasMany
    {
        return $this->hasMany(SubtitleGenerationEnglishVersion::class, 'generation_id')->orderBy('version_number');
    }

    public function filipinoVersions(): HasMany
    {
        return $this->hasMany(SubtitleGenerationFilipinoVersion::class, 'generation_id')->orderBy('version_number');
    }

    public function timestampCorrections(): HasMany
    {
        return $this->hasMany(SubtitleGenerationWordTimestampCorrection::class, 'generation_id');
    }

    public function subtitleCues(): HasMany
    {
        return $this->hasMany(SubtitleGenerationCue::class, 'generation_id');
    }
}
