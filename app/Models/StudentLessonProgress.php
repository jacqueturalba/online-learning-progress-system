<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class StudentLessonProgress extends Model
{
    protected $table = 'student_lesson_progress';
    protected $fillable = ['student_id', 'lesson_id', 'last_position_seconds', 'furthest_position_seconds', 'watched_seconds', 'progress_percentage', 'started_at', 'last_watched_at', 'is_playing', 'is_completed', 'completed_at', 'sync_revision', 'last_sync_session_id', 'last_sync_sequence', 'unverified_watched_intervals', 'verified_watched_intervals'];
    protected function casts(): array { return ['started_at' => 'datetime', 'last_watched_at' => 'datetime', 'is_playing' => 'boolean', 'completed_at' => 'datetime', 'is_completed' => 'boolean', 'progress_percentage' => 'decimal:2', 'unverified_watched_intervals' => 'array', 'verified_watched_intervals' => 'array']; }
    public function student() { return $this->belongsTo(User::class, 'student_id'); }
    public function lesson() { return $this->belongsTo(Lesson::class)->withTrashed(); }
}
