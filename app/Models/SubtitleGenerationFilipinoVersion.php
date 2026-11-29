<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SubtitleGenerationFilipinoVersion extends Model
{
    protected $fillable = ['uuid', 'generation_id', 'lesson_id', 'source_english_version_id', 'ai_operation_usage_id', 'version_number', 'artifact_reference', 'sha256', 'approved_by', 'approved_at'];

    protected function casts(): array { return ['version_number' => 'integer', 'approved_at' => 'datetime']; }

    public function generation(): BelongsTo { return $this->belongsTo(SubtitleGeneration::class, 'generation_id'); }
    public function lesson(): BelongsTo { return $this->belongsTo(Lesson::class)->withTrashed(); }
    public function sourceEnglishVersion(): BelongsTo { return $this->belongsTo(SubtitleGenerationEnglishVersion::class, 'source_english_version_id'); }
    public function operation(): BelongsTo { return $this->belongsTo(AiOperationUsage::class, 'ai_operation_usage_id'); }
}
