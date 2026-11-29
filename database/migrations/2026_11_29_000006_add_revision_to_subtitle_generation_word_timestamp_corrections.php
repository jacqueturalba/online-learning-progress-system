<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('subtitle_generation_word_timestamp_corrections', function (Blueprint $table): void {
            $table->unsignedInteger('revision')->default(1)->after('end_seconds');
        });
    }

    public function down(): void
    {
        Schema::table('subtitle_generation_word_timestamp_corrections', function (Blueprint $table): void {
            $table->dropColumn('revision');
        });
    }
};
