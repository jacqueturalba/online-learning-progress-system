<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

return new class extends Migration {
    public function up(): void
    {
        foreach (DB::table('users')->whereIn('role', ['admin', 'member'])->whereNull('referral_code')->orderBy('id')->get() as $user) {
            do { $code = Str::upper(Str::random(20)); }
            while (DB::table('users')->where('referral_code', $code)->exists());
            DB::table('users')->where('id', $user->id)->whereNull('referral_code')->update(['referral_code' => $code]);
        }
        Schema::create('administrative_audits', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('actor_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('subject_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('action', 64);
            $table->foreignId('previous_referrer_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('new_referrer_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('subject_name', 120)->nullable();
            $table->string('subject_email', 255)->nullable();
            $table->string('previous_referrer_name', 120)->nullable();
            $table->string('new_referrer_name', 120)->nullable();
            $table->json('metadata')->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->index(['action', 'created_at']);
            $table->index(['subject_user_id', 'created_at']);
        });
    }

    public function down(): void
    {
        throw new RuntimeException('Administrative audit history is retained and cannot be rolled back safely.');
    }
};
