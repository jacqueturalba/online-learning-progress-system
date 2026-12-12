<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('user_access_logs', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('user_name', 120)->nullable();
            $table->string('user_role', 32)->nullable()->index();
            $table->string('user_email')->nullable();
            $table->string('user_serial_no', 64)->nullable();
            $table->string('attempted_identifier')->nullable();
            $table->string('event_type', 32)->index();
            $table->string('ip_address', 45)->nullable()->index();
            $table->text('user_agent')->nullable();
            $table->timestamp('occurred_at')->index();
            $table->index(['user_id', 'occurred_at'], 'user_access_logs_user_time_idx');
            $table->index(['event_type', 'occurred_at'], 'user_access_logs_event_time_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('user_access_logs');
    }
};
