<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->boolean('is_learner')->default(false)->index();
        });

        DB::table('users')->where('role', 'student')->update(['is_learner' => true]);

        foreach ([
            'student_lesson_progress' => 'student_id',
            'student_category_progress' => 'student_id',
            'student_realizations' => 'student_id',
            'student_zoom_assignments' => 'student_id',
            'zoom_batch_memberships' => 'student_id',
        ] as $table => $foreignKey) {
            if (Schema::hasTable($table) && Schema::hasColumn($table, $foreignKey)) {
                DB::table('users')->whereIn('id', DB::table($table)->select($foreignKey)->distinct())->update(['is_learner' => true]);
            }
        }
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn('is_learner');
        });
    }
};
