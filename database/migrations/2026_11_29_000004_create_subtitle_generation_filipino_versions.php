<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('subtitle_generation_filipino_versions', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('generation_id');
            $table->foreign('generation_id', 'sgf_version_gen_fk')->references('id')->on('subtitle_generations')->cascadeOnDelete();
            $table->foreignId('lesson_id');
            $table->foreign('lesson_id', 'sgf_version_lesson_fk')->references('id')->on('lessons')->cascadeOnDelete();
            $table->foreignId('source_english_version_id');
            $table->foreign('source_english_version_id', 'sgf_version_source_en_fk')->references('id')->on('subtitle_generation_english_versions')->cascadeOnDelete();
            $table->foreignId('ai_operation_usage_id');
            $table->foreign('ai_operation_usage_id', 'sgf_version_ai_operation_fk')->references('id')->on('ai_operation_usages')->restrictOnDelete();
            $table->unsignedInteger('version_number');
            $table->string('artifact_reference', 500);
            $table->char('sha256', 64);
            $table->unsignedBigInteger('approved_by');
            $table->timestamp('approved_at');
            $table->timestamps();
            $table->unique(['generation_id', 'version_number'], 'sgf_version_gen_num_uq');
            $table->unique(['generation_id', 'source_english_version_id', 'sha256'], 'subtitle_generation_filipino_source_hash_unique');
            $table->index('ai_operation_usage_id', 'sgf_version_ai_operation_idx');
            $table->index(['lesson_id', 'approved_at'], 'sgf_version_lesson_approved_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('subtitle_generation_filipino_versions');
    }
};
