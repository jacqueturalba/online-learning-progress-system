<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('subtitle_generation_chunks', function (Blueprint $table): void {
            $table->json('normalized_result')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('subtitle_generation_chunks', function (Blueprint $table): void {
            $table->dropColumn('normalized_result');
        });
    }
};
