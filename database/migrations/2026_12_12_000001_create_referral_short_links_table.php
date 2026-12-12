<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('referral_short_links', function (Blueprint $table): void {
            $table->id();
            $table->string('short_code', 12)->unique('referral_short_links_code_unique');
            $table->foreignId('referrer_user_id')->nullable()->constrained('users')->cascadeOnDelete();
            $table->foreignId('promotional_campaign_id')->nullable()->constrained('promotional_campaigns')->cascadeOnDelete();
            $table->boolean('is_active')->default(true);
            $table->unsignedBigInteger('click_count')->default(0);
            $table->timestamp('last_clicked_at')->nullable();
            $table->timestamps();
            $table->unique('referrer_user_id', 'referral_short_links_referrer_unique');
            $table->unique('promotional_campaign_id', 'referral_short_links_campaign_unique');
            $table->index('is_active', 'referral_short_links_active_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('referral_short_links');
    }
};
