<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration {
    public function up(): void
    {
        if (! Schema::hasColumn('users', 'student_referral_campaign_id')) {
            Schema::table('users', function (Blueprint $table): void {
                $table->foreignId('student_referral_campaign_id')->nullable()->after('referred_by_member_id')
                    ->constrained('promotional_campaigns')->restrictOnDelete();
            });
        }

        if (! Schema::hasTable('personal_referral_attributions')) {
            Schema::create('personal_referral_attributions', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('referrer_user_id')->constrained('users')->restrictOnDelete();
                $table->foreignId('student_id')->constrained('users')->restrictOnDelete();
                $table->string('referral_code', 32);
                $table->timestamp('registered_at')->useCurrent();
                $table->timestamps();
            });
        }

        if (! Schema::hasIndex('personal_referral_attributions', 'personal_referral_student_unique')) {
            Schema::table('personal_referral_attributions', function (Blueprint $table): void {
                $table->unique('student_id', 'personal_referral_student_unique');
            });
        }

        if (! Schema::hasIndex('personal_referral_attributions', 'personal_referral_owner_date_idx')) {
            Schema::table('personal_referral_attributions', function (Blueprint $table): void {
                $table->index(['referrer_user_id', 'registered_at'], 'personal_referral_owner_date_idx');
            });
        }

        foreach (DB::table('users')->whereIn('role', ['student', 'member', 'admin', 'super_admin'])->whereNull('referral_code')->orderBy('id')->get(['id']) as $user) {
            do { $code = Str::upper(Str::random(20)); }
            while (DB::table('users')->where('referral_code', $code)->exists());
            DB::table('users')->where('id', $user->id)->whereNull('referral_code')->update(['referral_code' => $code]);
        }
    }

    public function down(): void
    {
        throw new RuntimeException('Personal referral and source history is retained and cannot be rolled back safely.');
    }
};
