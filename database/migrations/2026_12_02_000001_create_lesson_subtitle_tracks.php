<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('lesson_subtitle_tracks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('lesson_id')->constrained()->cascadeOnDelete();
            $table->string('language', 35);
            $table->string('label', 80);
            $table->string('source_type', 20);
            $table->string('filename', 255);
            $table->string('format', 8);
            $table->string('original_path', 512);
            $table->string('final_path', 512)->nullable();
            $table->string('approval_status', 24)->default('pending');
            $table->unsignedBigInteger('approved_by')->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->boolean('student_enabled')->default(false);
            $table->boolean('is_default')->default(false);
            $table->timestamps();
            $table->index(['lesson_id', 'language', 'approval_status'], 'lesson_subtitle_tracks_lookup');
            $table->foreign('approved_by')->references('id')->on('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lesson_subtitle_tracks');
    }
};
