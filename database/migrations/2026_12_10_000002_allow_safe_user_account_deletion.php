<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    /** Keep shared attribution/configuration rows when their user is permanently removed. */
    public function up(): void
    {
        foreach ([
            ['promotional_campaigns', 'owner_user_id', 'promotional_campaigns_owner_user_id_foreign'],
            ['promotional_attributions', 'promotion_user_id', 'promotional_attributions_promotion_user_id_foreign'],
            ['personal_referral_attributions', 'referrer_user_id', 'personal_referral_attributions_referrer_user_id_foreign'],
            ['subtitle_generation_word_timestamp_corrections', 'corrected_by', 'sgwtc_corrected_by_fk'],
            ['subtitle_generation_cue_corrections', 'corrected_by', 'subtitle_generation_cue_corrections_corrected_by_foreign'],
            ['lesson_subtitle_track_cue_corrections', 'corrected_by', 'lesson_subtitle_track_cue_corrections_corrected_by_foreign'],
        ] as [$tableName, $column, $foreignKey]) {
            if (! Schema::hasTable($tableName) || ! Schema::hasColumn($tableName, $column)) continue;

            if (Schema::hasForeignKey($tableName, $foreignKey)) {
                Schema::table($tableName, fn (Blueprint $table) => $table->dropForeign($foreignKey));
            }

            Schema::table($tableName, function (Blueprint $table) use ($column, $foreignKey): void {
                $table->unsignedBigInteger($column)->nullable()->change();
                $table->foreign($column, $foreignKey)->references('id')->on('users')->nullOnDelete();
            });
        }
    }

    public function down(): void
    {
        throw new RuntimeException('Account deletion history may have nulled user references; this migration cannot be rolled back safely.');
    }
};
