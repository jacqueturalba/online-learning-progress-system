<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('subtitle_generations', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('lesson_id')->constrained()->cascadeOnDelete();
            $table->string('processing_method', 40);
            $table->string('provider', 80);
            $table->char('source_video_fingerprint', 64);
            $table->string('status', 30)->default('queued')->index();
            $table->unsignedInteger('expected_chunk_count')->default(0);
            $table->string('workspace_reference', 255)->unique();
            $table->string('error_code', 100)->nullable();
            $table->string('error_message', 500)->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('superseded_at')->nullable();
            $table->timestamps();
            $table->index(['lesson_id', 'created_at']);
            $table->index(['lesson_id', 'status']);
        });

        Schema::table('lessons', function (Blueprint $table): void {
            // This is a denormalized pointer, updated under a lesson row lock.
            // Avoids a cyclic FK between lessons and their generation history.
            $table->uuid('active_subtitle_generation_uuid')->nullable()->index();
        });

        Schema::create('subtitle_generation_chunks', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('generation_id')->constrained('subtitle_generations')->cascadeOnDelete();
            $table->unsignedInteger('chunk_index');
            $table->string('audio_path', 500);
            $table->decimal('timeline_offset_seconds', 14, 3);
            $table->decimal('duration_seconds', 14, 3);
            $table->string('status', 30)->default('pending')->index();
            $table->foreignId('ai_operation_usage_id')->nullable()->unique()
                ->constrained('ai_operation_usages')->nullOnDelete();
            $table->json('artifact_references')->nullable();
            $table->string('error_code', 100)->nullable();
            $table->string('error_message', 500)->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();
            $table->unique(['generation_id', 'chunk_index']);
            $table->index(['generation_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('subtitle_generation_chunks');
        Schema::table('lessons', function (Blueprint $table): void {
            $table->dropIndex(['active_subtitle_generation_uuid']);
            $table->dropColumn('active_subtitle_generation_uuid');
        });
        Schema::dropIfExists('subtitle_generations');
    }
};
