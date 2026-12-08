<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->boolean('promotion_access')->default(false)->index();
        });

        Schema::create('promotional_campaigns', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('owner_user_id')->constrained('users')->restrictOnDelete();
            $table->string('name', 160);
            $table->string('category', 20);
            $table->string('source', 40);
            $table->string('referral_code', 32)->unique();
            $table->text('description')->nullable();
            $table->boolean('is_active')->default(true)->index();
            $table->timestamps();
            $table->index(['owner_user_id', 'created_at']);
            $table->index(['category', 'source']);
        });

        Schema::create('promotional_attributions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('campaign_id')->constrained('promotional_campaigns')->restrictOnDelete();
            $table->foreignId('promotion_user_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('student_id')->unique()->constrained('users')->restrictOnDelete();
            $table->string('campaign_category', 20);
            $table->string('campaign_source', 40);
            $table->string('referral_code', 32);
            $table->timestamp('registered_at')->useCurrent();
            $table->timestamps();
            $table->index(['campaign_id', 'registered_at']);
            $table->index(['promotion_user_id', 'registered_at']);
        });
    }

    public function down(): void
    {
        throw new RuntimeException('Promotional campaign and attribution history is retained and cannot be rolled back safely.');
    }
};
