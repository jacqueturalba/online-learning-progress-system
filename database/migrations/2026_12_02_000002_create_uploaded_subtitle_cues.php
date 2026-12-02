<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('lesson_subtitle_track_cues', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('track_id')->constrained('lesson_subtitle_tracks')->cascadeOnDelete();
            $table->unsignedInteger('cue_order');
            $table->text('text');
            $table->unsignedBigInteger('original_start_ms');
            $table->unsignedBigInteger('original_end_ms');
            $table->unsignedBigInteger('start_ms');
            $table->unsignedBigInteger('end_ms');
            $table->unsignedInteger('revision')->default(0);
            $table->timestamps();
            $table->unique(['track_id', 'cue_order'], 'lstc_track_order_unique');
            $table->index(['track_id', 'cue_order'], 'lstc_track_order_idx');
        });

        Schema::create('lesson_subtitle_track_cue_corrections', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('cue_id')->constrained('lesson_subtitle_track_cues')->cascadeOnDelete();
            $table->unsignedInteger('revision');
            $table->text('previous_text');
            $table->text('text');
            $table->unsignedBigInteger('previous_start_ms');
            $table->unsignedBigInteger('previous_end_ms');
            $table->unsignedBigInteger('start_ms');
            $table->unsignedBigInteger('end_ms');
            $table->foreignId('corrected_by')->constrained('users')->restrictOnDelete();
            $table->string('note', 500)->nullable();
            $table->timestamp('corrected_at');
            $table->timestamps();
            $table->unique(['cue_id', 'revision'], 'lstcc_cue_revision_unique');
        });
    }

    public function down(): void
    {
        $corrections = Schema::hasTable('lesson_subtitle_track_cue_corrections')
            ? DB::table('lesson_subtitle_track_cue_corrections')->count() : 0;
        $cues = Schema::hasTable('lesson_subtitle_track_cues') ? DB::table('lesson_subtitle_track_cues')->count() : 0;
        if ($corrections > 0 || $cues > 0) {
            throw new RuntimeException('Cannot roll back uploaded subtitle cue tables while cue data or correction history exists.');
        }
        Schema::dropIfExists('lesson_subtitle_track_cue_corrections');
        Schema::dropIfExists('lesson_subtitle_track_cues');
    }
};
