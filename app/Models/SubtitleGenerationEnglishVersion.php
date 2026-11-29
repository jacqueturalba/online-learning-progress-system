<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SubtitleGenerationEnglishVersion extends Model
{
    protected $fillable = [
        'uuid', 'generation_id', 'lesson_id', 'version_number', 'artifact_reference',
        'sha256', 'approved_by', 'approved_at',
    ];

    protected function casts(): array
    {
        return ['version_number' => 'integer', 'approved_at' => 'datetime'];
    }

    public function generation(): BelongsTo
    {
        return $this->belongsTo(SubtitleGeneration::class, 'generation_id');
    }

    public function lesson(): BelongsTo
    {
        return $this->belongsTo(Lesson::class)->withTrashed();
    }
}
