<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class LessonSubtitleTrackCue extends Model
{
    protected $fillable = ['uuid', 'track_id', 'cue_order', 'text', 'original_start_ms', 'original_end_ms', 'start_ms', 'end_ms', 'revision'];
    protected function casts(): array
    {
        return ['cue_order' => 'integer', 'revision' => 'integer', 'original_start_ms' => 'integer',
            'original_end_ms' => 'integer', 'start_ms' => 'integer', 'end_ms' => 'integer'];
    }
    public function track(): BelongsTo { return $this->belongsTo(LessonSubtitleTrack::class, 'track_id'); }
    public function corrections(): HasMany { return $this->hasMany(LessonSubtitleTrackCueCorrection::class, 'cue_id')->orderBy('revision'); }
}
