<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('subtitle_generation_english_versions', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('generation_id');
            $table->foreign('generation_id', 'sge_version_gen_fk')->references('id')->on('subtitle_generations')->cascadeOnDelete();
            $table->foreignId('lesson_id');
            $table->foreign('lesson_id', 'sge_version_lesson_fk')->references('id')->on('lessons')->cascadeOnDelete();
            $table->unsignedInteger('version_number');
            $table->string('artifact_reference', 500);
            $table->char('sha256', 64);
            $table->unsignedBigInteger('approved_by');
            $table->timestamp('approved_at');
            $table->timestamps();
            $table->unique(['generation_id', 'version_number'], 'sge_version_gen_num_uq');
            $table->unique(['generation_id', 'sha256'], 'sge_version_gen_sha_uq');
            $table->index(['lesson_id', 'approved_at'], 'sge_version_lesson_approved_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('subtitle_generation_english_versions');
    }
};
