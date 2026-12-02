<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LessonSubtitleTrack extends Model
{
    protected $fillable = [
        'lesson_id', 'language', 'label', 'source_type', 'filename', 'format',
        'original_path', 'final_path', 'approval_status', 'approved_by', 'approved_at',
        'student_enabled', 'is_default',
    ];

    protected function casts(): array
    {
        return ['approved_at' => 'datetime', 'student_enabled' => 'boolean', 'is_default' => 'boolean'];
    }

    public function lesson(): BelongsTo { return $this->belongsTo(Lesson::class); }
}
