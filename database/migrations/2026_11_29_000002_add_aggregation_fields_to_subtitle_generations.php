<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('subtitle_generations', function (Blueprint $table): void {
            $table->decimal('expected_timeline_start_seconds', 14, 3)->nullable();
            $table->decimal('expected_timeline_end_seconds', 14, 3)->nullable();
            $table->string('aggregate_srt_reference', 500)->nullable();
            $table->json('validation_metadata')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('subtitle_generations', function (Blueprint $table): void {
            $table->dropColumn([
                'expected_timeline_start_seconds', 'expected_timeline_end_seconds',
                'aggregate_srt_reference', 'validation_metadata',
            ]);
        });
    }
};
