<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LessonSubtitleTrackCueCorrection extends Model
{
    protected $fillable = ['cue_id', 'revision', 'previous_text', 'text', 'previous_start_ms', 'previous_end_ms',
        'start_ms', 'end_ms', 'corrected_by', 'note', 'corrected_at'];
    protected function casts(): array
    {
        return ['revision' => 'integer', 'previous_start_ms' => 'integer', 'previous_end_ms' => 'integer',
            'start_ms' => 'integer', 'end_ms' => 'integer', 'corrected_at' => 'datetime'];
    }
    public function cue(): BelongsTo { return $this->belongsTo(LessonSubtitleTrackCue::class, 'cue_id'); }
    public function administrator(): BelongsTo { return $this->belongsTo(User::class, 'corrected_by'); }
}
