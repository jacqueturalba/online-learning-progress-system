<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('subtitle_generation_cues', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('generation_id')->constrained('subtitle_generations')->cascadeOnDelete();
            $table->string('language', 8);
            $table->unsignedInteger('cue_order');
            $table->text('text');
            $table->unsignedBigInteger('original_start_ms')->nullable();
            $table->unsignedBigInteger('original_end_ms')->nullable();
            $table->unsignedBigInteger('start_ms')->nullable();
            $table->unsignedBigInteger('end_ms')->nullable();
            $table->string('timing_status', 24)->default('needs_review');
            $table->json('segmentation_metadata')->nullable();
            $table->timestamps();
            $table->unique(['generation_id', 'language', 'cue_order'], 'sgc_gen_lang_order_uq');
            $table->index(['generation_id', 'language', 'timing_status'], 'sgc_review_status_idx');
        });

        Schema::create('subtitle_generation_cue_sources', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('cue_id')->constrained('subtitle_generation_cues')->cascadeOnDelete();
            $table->foreignId('chunk_id')->constrained('subtitle_generation_chunks')->cascadeOnDelete();
            $table->unsignedInteger('source_start_word_index')->nullable();
            $table->unsignedInteger('source_end_word_index')->nullable();
            $table->unique(['cue_id', 'chunk_id'], 'sgcs_cue_chunk_uq');
            $table->index(['chunk_id', 'source_start_word_index'], 'sgcs_chunk_word_idx');
        });

        Schema::create('subtitle_generation_cue_corrections', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('cue_id')->constrained('subtitle_generation_cues')->cascadeOnDelete();
            $table->unsignedInteger('revision');
            $table->unsignedBigInteger('previous_start_ms')->nullable();
            $table->unsignedBigInteger('previous_end_ms')->nullable();
            $table->unsignedBigInteger('start_ms');
            $table->unsignedBigInteger('end_ms');
            $table->foreignId('corrected_by')->constrained('users')->restrictOnDelete();
            $table->string('note', 500)->nullable();
            $table->timestamp('corrected_at');
            $table->timestamps();
            $table->unique(['cue_id', 'revision'], 'sgcc_cue_revision_uq');
        });
    }

    public function down(): void
    {
        $cueCount = Schema::hasTable('subtitle_generation_cues') ? DB::table('subtitle_generation_cues')->count() : 0;
        $correctionCount = Schema::hasTable('subtitle_generation_cue_corrections') ? DB::table('subtitle_generation_cue_corrections')->count() : 0;
        $sourceCount = Schema::hasTable('subtitle_generation_cue_sources') ? DB::table('subtitle_generation_cue_sources')->count() : 0;

        if ($cueCount > 0 || $correctionCount > 0 || $sourceCount > 0) {
            throw new RuntimeException('Cannot roll back subtitle cue tables while cue records, correction history, or source associations exist. Preserve or export this data before rollback.');
        }

        Schema::dropIfExists('subtitle_generation_cue_corrections');
        Schema::dropIfExists('subtitle_generation_cue_sources');
        Schema::dropIfExists('subtitle_generation_cues');
    }
};
