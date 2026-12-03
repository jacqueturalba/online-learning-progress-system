<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('student_lesson_progress', function (Blueprint $table) {
            $table->unsignedBigInteger('sync_revision')->default(0);
            $table->string('last_sync_session_id', 100)->nullable();
            $table->unsignedBigInteger('last_sync_sequence')->default(0);
            // Client-observed intervals are retained for continuity/audit only; never used for completion.
            $table->json('unverified_watched_intervals')->nullable();
        });

        Schema::create('lesson_progress_sync_updates', function (Blueprint $table) {
            $table->id();
            $table->string('update_id', 100)->unique();
            $table->foreignId('student_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('lesson_id')->constrained('lessons')->cascadeOnDelete();
            $table->string('playback_session_id', 100);
            $table->unsignedBigInteger('sequence');
            $table->string('outcome', 24);
            $table->unsignedBigInteger('ack_revision');
            $table->timestamps();
            $table->index(['student_id', 'lesson_id', 'created_at'], 'lesson_progress_sync_owner_lesson_created_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lesson_progress_sync_updates');
        Schema::table('student_lesson_progress', function (Blueprint $table) {
            $table->dropColumn(['sync_revision', 'last_sync_session_id', 'last_sync_sequence', 'unverified_watched_intervals']);
        });
    }
};
