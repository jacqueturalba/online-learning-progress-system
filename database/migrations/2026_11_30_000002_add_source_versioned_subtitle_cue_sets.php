<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('subtitle_generation_cues', function (Blueprint $table): void {
            $table->uuid('cue_set_uuid')->nullable()->after('generation_id');
            $table->foreignId('source_english_version_id')->nullable()->after('cue_set_uuid')
                ->constrained('subtitle_generation_english_versions')->restrictOnDelete();
            $table->foreignId('source_translation_operation_id')->nullable()->after('source_english_version_id')
                ->constrained('ai_operation_usages')->restrictOnDelete();
        });

        $groups = DB::table('subtitle_generation_cues')->select('generation_id', 'language')->distinct()->get();
        foreach ($groups as $group) {
            DB::table('subtitle_generation_cues')->where('generation_id', $group->generation_id)
                ->where('language', $group->language)->update(['cue_set_uuid' => (string) Str::uuid()]);
        }

        Schema::table('subtitle_generation_cues', function (Blueprint $table): void {
            $table->dropUnique('sgc_gen_lang_order_uq');
            $table->uuid('cue_set_uuid')->nullable(false)->change();
            $table->unique(['generation_id', 'language', 'cue_set_uuid', 'cue_order'], 'sgc_set_order_uq');
            $table->index(['generation_id', 'language', 'source_english_version_id'], 'sgc_source_version_idx');
            $table->index(['source_translation_operation_id'], 'sgc_translation_operation_idx');
        });
    }

    public function down(): void
    {
        $meaningfulCueSetDataExists = DB::table('subtitle_generation_cues')
            ->whereNotNull('cue_set_uuid')
            ->orWhereNotNull('source_english_version_id')
            ->orWhereNotNull('source_translation_operation_id')
            ->exists();

        if ($meaningfulCueSetDataExists) {
            throw new RuntimeException('Cannot roll back source-versioned cue sets while cue-set identity or source provenance is populated. Preserve or export this data before rollback.');
        }

        $duplicates = DB::table('subtitle_generation_cues')->select('generation_id', 'language', 'cue_order')
            ->groupBy('generation_id', 'language', 'cue_order')->havingRaw('COUNT(*) > 1')->exists();
        if ($duplicates) {
            throw new RuntimeException('Cannot restore one-cue-set uniqueness while source-versioned cue sets exist.');
        }

        Schema::table('subtitle_generation_cues', function (Blueprint $table): void {
            $table->dropUnique('sgc_set_order_uq');
            $table->dropIndex('sgc_source_version_idx');
            $table->dropIndex('sgc_translation_operation_idx');
            $table->dropConstrainedForeignId('source_english_version_id');
            $table->dropConstrainedForeignId('source_translation_operation_id');
            $table->dropColumn('cue_set_uuid');
            $table->unique(['generation_id', 'language', 'cue_order'], 'sgc_gen_lang_order_uq');
        });
    }
};
