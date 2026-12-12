<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('member_lesson_progress', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('member_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('lesson_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('last_position_seconds')->default(0);
            $table->unsignedInteger('furthest_position_seconds')->default(0);
            $table->unsignedInteger('watched_seconds')->default(0);
            $table->decimal('progress_percentage', 5, 2)->default(0);
            $table->json('verified_watched_intervals')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('last_watched_at')->nullable();
            $table->boolean('is_playing')->default(false);
            $table->boolean('is_completed')->default(false)->index();
            $table->timestamp('completed_at')->nullable();
            $table->unsignedBigInteger('sync_revision')->default(0);
            $table->string('last_sync_session_id', 100)->nullable();
            $table->unsignedBigInteger('last_sync_sequence')->default(0);
            $table->json('unverified_watched_intervals')->nullable();
            $table->timestamps();
            $table->unique(['member_id', 'lesson_id']);
        });

        Schema::create('member_realizations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('member_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('lesson_id')->constrained()->cascadeOnDelete();
            $table->text('realization');
            $table->text('questions')->nullable();
            $table->timestamp('submitted_at')->nullable();
            $table->timestamps();
            $table->unique(['member_id', 'lesson_id']);
        });

        Schema::create('member_lesson_progress_sync_updates', function (Blueprint $table): void {
            $table->id();
            $table->string('update_id', 100)->unique();
            $table->foreignId('member_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('lesson_id')->constrained('lessons')->cascadeOnDelete();
            $table->string('playback_session_id', 100);
            $table->unsignedBigInteger('sequence');
            $table->string('outcome', 24);
            $table->unsignedBigInteger('ack_revision');
            $table->timestamps();
            $table->index(['member_id', 'lesson_id', 'created_at'], 'member_lesson_sync_owner_lesson_created_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('member_realizations');
        Schema::dropIfExists('member_lesson_progress_sync_updates');
        Schema::dropIfExists('member_lesson_progress');
    }
};
