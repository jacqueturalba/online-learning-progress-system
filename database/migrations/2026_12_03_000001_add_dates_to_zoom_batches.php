<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        $columns = Schema::getColumnListing('zoom_batches');
        Schema::table('zoom_batches', function (Blueprint $table) use ($columns): void {
            if (! in_array('start_date', $columns, true)) $table->date('start_date')->nullable();
            if (! in_array('end_date', $columns, true)) $table->date('end_date')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('zoom_batches', function (Blueprint $table): void {
            $table->dropColumn(['start_date', 'end_date']);
        });
    }
};
