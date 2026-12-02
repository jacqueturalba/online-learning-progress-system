<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration {
    public function up(): void
    {
        // Widen the original MySQL enum so Member can be stored without replacing any users.
        Schema::table('users', function (Blueprint $table): void {
            $table->string('role', 20)->default('student')->change();
            $table->string('serial_no', 32)->nullable();
            $table->string('referral_code', 32)->nullable();
            $table->foreignId('referred_by_member_id')->nullable()->constrained('users')->nullOnDelete();
            $table->boolean('must_change_password')->default(false);
        });

        foreach (DB::table('users')->whereIn('role', ['admin', 'member'])->whereNull('serial_no')->orderBy('id')->get() as $user) {
            $prefix = $user->role === 'member' ? 'MEM' : 'ADM';
            DB::table('users')->where('id', $user->id)->whereNull('serial_no')->update([
                'serial_no' => $prefix.str_pad((string) $user->id, 9, '0', STR_PAD_LEFT),
            ]);
        }

        foreach (DB::table('users')->where('role', 'member')->whereNull('referral_code')->orderBy('id')->get() as $user) {
            do { $code = Str::upper(Str::random(20)); }
            while (DB::table('users')->where('referral_code', $code)->exists());
            DB::table('users')->where('id', $user->id)->whereNull('referral_code')->update(['referral_code' => $code]);
        }

        // Keep the identification rule true even if a prior local experiment added values to other roles.
        DB::table('users')->whereNotIn('role', ['admin', 'member'])->whereNotNull('serial_no')->update(['serial_no' => null]);

        Schema::table('users', function (Blueprint $table): void {
            $table->unique('serial_no', 'users_serial_no_unique');
            $table->unique('referral_code', 'users_referral_code_unique');
            $table->index(['referred_by_member_id', 'role'], 'users_member_students_index');
        });
    }

    public function down(): void
    {
        throw new RuntimeException('This migration preserves account identities and cannot be rolled back safely.');
    }
};
