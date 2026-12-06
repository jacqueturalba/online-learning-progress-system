<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Lesson extends Model
{
    use SoftDeletes;

    protected $fillable = ['category_id', 'title', 'description', 'video_path', 'thumbnail_path', 'duration_seconds', 'sort_order', 'is_published', 'required_watch_percentage'];
    protected $hidden = ['video_path', 'thumbnail_path'];
    protected function casts(): array { return ['is_published' => 'boolean', 'required_watch_percentage' => 'integer']; }
    public function category() { return $this->belongsTo(Category::class)->withTrashed(); }
    public function progress() { return $this->hasMany(StudentLessonProgress::class); }
    public function realizations() { return $this->hasMany(StudentRealization::class); }
    public function subtitleGenerations(): HasMany { return $this->hasMany(SubtitleGeneration::class); }
    public function activeSubtitleGeneration(): BelongsTo { return $this->belongsTo(SubtitleGeneration::class, 'active_subtitle_generation_uuid', 'uuid'); }
}
