<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('lessons', function (Blueprint $table): void {
            $table->unsignedTinyInteger('required_watch_percentage')->default(50);
        });

        Schema::table('student_lesson_progress', function (Blueprint $table): void {
            $table->unsignedInteger('furthest_position_seconds')->default(0);
            $table->json('verified_watched_intervals')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('student_lesson_progress', function (Blueprint $table): void {
            $table->dropColumn(['furthest_position_seconds', 'verified_watched_intervals']);
        });
        Schema::table('lessons', function (Blueprint $table): void {
            $table->dropColumn('required_watch_percentage');
        });
    }
};
