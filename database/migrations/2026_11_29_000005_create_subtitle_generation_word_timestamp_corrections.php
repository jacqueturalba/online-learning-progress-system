<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('subtitle_generation_word_timestamp_corrections', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('generation_id')->constrained('subtitle_generations', 'id', 'sgwtc_generation_fk')->cascadeOnDelete();
            $table->foreignId('chunk_id')->constrained('subtitle_generation_chunks', 'id', 'sgwtc_chunk_fk')->cascadeOnDelete();
            $table->unsignedInteger('source_word_index');
            $table->decimal('start_seconds', 14, 3);
            $table->decimal('end_seconds', 14, 3);
            $table->foreignId('corrected_by')->constrained('users', 'id', 'sgwtc_corrected_by_fk')->restrictOnDelete();
            $table->timestamps();
            $table->unique(['generation_id', 'chunk_id', 'source_word_index'], 'sgwtc_gen_chunk_word_uq');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('subtitle_generation_word_timestamp_corrections');
    }
};
