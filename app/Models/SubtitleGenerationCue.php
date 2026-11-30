<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SubtitleGenerationCue extends Model
{
    protected $fillable = ['uuid', 'generation_id', 'cue_set_uuid', 'source_english_version_id', 'source_translation_operation_id', 'language', 'cue_order', 'text', 'original_start_ms', 'original_end_ms', 'start_ms', 'end_ms', 'timing_status', 'segmentation_metadata'];

    protected function casts(): array
    {
        return ['cue_order' => 'integer', 'original_start_ms' => 'integer', 'original_end_ms' => 'integer',
            'start_ms' => 'integer', 'end_ms' => 'integer', 'segmentation_metadata' => 'array'];
    }

    public function generation(): BelongsTo { return $this->belongsTo(SubtitleGeneration::class, 'generation_id'); }
    public function sourceEnglishVersion(): BelongsTo { return $this->belongsTo(SubtitleGenerationEnglishVersion::class, 'source_english_version_id'); }
    public function sourceTranslationOperation(): BelongsTo { return $this->belongsTo(AiOperationUsage::class, 'source_translation_operation_id'); }
    public function chunks(): BelongsToMany { return $this->belongsToMany(SubtitleGenerationChunk::class, 'subtitle_generation_cue_sources', 'cue_id', 'chunk_id')->withPivot(['source_start_word_index', 'source_end_word_index']); }
    public function corrections(): HasMany { return $this->hasMany(SubtitleGenerationCueCorrection::class, 'cue_id')->orderBy('revision'); }
}
