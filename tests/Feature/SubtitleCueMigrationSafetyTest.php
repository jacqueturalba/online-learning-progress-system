<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

function useSubtitleCueMigrationMemoryDatabase(): void
{
    config(['database.connections.subtitle_cue_migration_test' => [
        'driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true,
    ]]);
    DB::purge('subtitle_cue_migration_test');
    DB::setDefaultConnection('subtitle_cue_migration_test');

    Schema::create('users', fn ($table) => $table->id());
    Schema::create('subtitle_generations', fn ($table) => $table->id());
    Schema::create('subtitle_generation_chunks', fn ($table) => $table->id());
    Schema::create('subtitle_generation_english_versions', fn ($table) => $table->id());
    Schema::create('ai_operation_usages', fn ($table) => $table->id());
}

function runSubtitleCueMigrations(): array
{
    $create = require database_path('migrations/2026_11_30_000001_create_subtitle_generation_cues.php');
    $create->up();
    $sourceVersioning = require database_path('migrations/2026_11_30_000002_add_source_versioned_subtitle_cue_sets.php');
    $sourceVersioning->up();

    return [$create, $sourceVersioning];
}

function insertLegacySubtitleCue(int $order, string $uuid): int
{
    return DB::table('subtitle_generation_cues')->insertGetId([
        'uuid' => $uuid, 'generation_id' => 1, 'language' => 'fil', 'cue_order' => $order,
        'text' => 'Legacy Filipino cue '.$order, 'original_start_ms' => 1000 * $order,
        'original_end_ms' => 2000 * $order, 'start_ms' => 1000 * $order, 'end_ms' => 2000 * $order,
        'timing_status' => 'corrected', 'created_at' => now(), 'updated_at' => now(),
    ]);
}

beforeEach(function () {
    useSubtitleCueMigrationMemoryDatabase();
});

afterEach(function () {
    DB::disconnect('subtitle_cue_migration_test');
    DB::purge('subtitle_cue_migration_test');
    DB::setDefaultConnection('sqlite');
});

it('runs both forward migrations and preserves legacy cue identity, correction history, and source associations', function () {
    $create = require database_path('migrations/2026_11_30_000001_create_subtitle_generation_cues.php');
    $create->up();
    DB::table('subtitle_generations')->insert(['id' => 1]);
    DB::table('subtitle_generation_chunks')->insert(['id' => 1]);
    DB::table('users')->insert(['id' => 1]);
    DB::table('subtitle_generation_english_versions')->insert(['id' => 1]);
    DB::table('ai_operation_usages')->insert(['id' => 1]);
    $firstCueId = insertLegacySubtitleCue(1, '00000000-0000-4000-8000-000000000001');
    $secondCueId = insertLegacySubtitleCue(2, '00000000-0000-4000-8000-000000000002');
    DB::table('subtitle_generation_cue_sources')->insert([
        'cue_id' => $firstCueId, 'chunk_id' => 1, 'source_start_word_index' => 4, 'source_end_word_index' => 8,
    ]);
    DB::table('subtitle_generation_cue_corrections')->insert([
        'cue_id' => $firstCueId, 'revision' => 1, 'previous_start_ms' => 900, 'previous_end_ms' => 1900,
        'start_ms' => 1000, 'end_ms' => 2000, 'corrected_by' => 1, 'corrected_at' => now(),
        'created_at' => now(), 'updated_at' => now(),
    ]);

    $sourceVersioning = require database_path('migrations/2026_11_30_000002_add_source_versioned_subtitle_cue_sets.php');
    $sourceVersioning->up();

    $first = DB::table('subtitle_generation_cues')->where('id', $firstCueId)->first();
    $second = DB::table('subtitle_generation_cues')->where('id', $secondCueId)->first();
    expect($first->uuid)->toBe('00000000-0000-4000-8000-000000000001')
        ->and($second->uuid)->toBe('00000000-0000-4000-8000-000000000002')
        ->and($first->cue_set_uuid)->not->toBeNull()
        ->and($second->cue_set_uuid)->toBe($first->cue_set_uuid)
        ->and($first->source_english_version_id)->toBeNull()
        ->and($first->source_translation_operation_id)->toBeNull()
        ->and(DB::table('subtitle_generation_cue_corrections')->where('cue_id', $firstCueId)->value('revision'))->toBe(1)
        ->and(DB::table('subtitle_generation_cue_sources')->where('cue_id', $firstCueId)->value('source_start_word_index'))->toBe(4);

    // A separate translation set may reuse cue order while keeping its own provenance.
    DB::table('subtitle_generation_cues')->insert([
        'uuid' => '00000000-0000-4000-8000-000000000003', 'generation_id' => 1,
        'cue_set_uuid' => '00000000-0000-4000-8000-000000000004', 'source_english_version_id' => 1,
        'source_translation_operation_id' => 1, 'language' => 'fil', 'cue_order' => 1, 'text' => 'Second operation cue',
        'timing_status' => 'needs_review', 'created_at' => now(), 'updated_at' => now(),
    ]);
    expect(DB::table('subtitle_generation_cues')->where('generation_id', 1)->where('language', 'fil')->where('cue_order', 1)->count())->toBe(2);
});

it('allows both cue migrations to roll back when all affected tables and fields are empty', function () {
    [$create, $sourceVersioning] = runSubtitleCueMigrations();

    $sourceVersioning->down();
    expect(Schema::hasTable('subtitle_generation_cues'))->toBeTrue()
        ->and(Schema::hasColumn('subtitle_generation_cues', 'cue_set_uuid'))->toBeFalse()
        ->and(Schema::hasColumn('subtitle_generation_cues', 'source_english_version_id'))->toBeFalse()
        ->and(Schema::hasColumn('subtitle_generation_cues', 'source_translation_operation_id'))->toBeFalse();

    $create->down();
    expect(Schema::hasTable('subtitle_generation_cues'))->toBeFalse()
        ->and(Schema::hasTable('subtitle_generation_cue_sources'))->toBeFalse()
        ->and(Schema::hasTable('subtitle_generation_cue_corrections'))->toBeFalse();
});

it('refuses migration 0002 rollback before dropping populated cue-set identity or provenance', function () {
    [$create, $sourceVersioning] = runSubtitleCueMigrations();
    DB::table('subtitle_generations')->insert(['id' => 1]);
    DB::table('subtitle_generation_english_versions')->insert(['id' => 1]);
    DB::table('ai_operation_usages')->insert(['id' => 1]);
    $cueId = DB::table('subtitle_generation_cues')->insertGetId([
        'uuid' => '00000000-0000-4000-8000-000000000010', 'generation_id' => 1,
        'cue_set_uuid' => '00000000-0000-4000-8000-000000000011', 'source_english_version_id' => 1,
        'source_translation_operation_id' => 1, 'language' => 'fil', 'cue_order' => 1,
        'text' => 'Source-linked cue', 'timing_status' => 'needs_review', 'created_at' => now(), 'updated_at' => now(),
    ]);

    expect(fn () => $sourceVersioning->down())->toThrow(RuntimeException::class, 'Preserve or export this data');
    expect(Schema::hasColumn('subtitle_generation_cues', 'cue_set_uuid'))->toBeTrue()
        ->and(Schema::hasColumn('subtitle_generation_cues', 'source_english_version_id'))->toBeTrue()
        ->and(DB::table('subtitle_generation_cues')->where('id', $cueId)->value('source_translation_operation_id'))->toBe(1)
        ->and(DB::table('subtitle_generation_cues')->count())->toBe(1);
});

it('refuses migration 0001 rollback before dropping cues, correction history, or source associations', function () {
    $create = require database_path('migrations/2026_11_30_000001_create_subtitle_generation_cues.php');
    $create->up();
    DB::table('subtitle_generations')->insert(['id' => 1]);
    DB::table('subtitle_generation_chunks')->insert(['id' => 1]);
    DB::table('users')->insert(['id' => 1]);
    $cueId = insertLegacySubtitleCue(1, '00000000-0000-4000-8000-000000000020');
    DB::table('subtitle_generation_cue_sources')->insert(['cue_id' => $cueId, 'chunk_id' => 1]);
    DB::table('subtitle_generation_cue_corrections')->insert([
        'cue_id' => $cueId, 'revision' => 1, 'start_ms' => 1000, 'end_ms' => 2000,
        'corrected_by' => 1, 'corrected_at' => now(), 'created_at' => now(), 'updated_at' => now(),
    ]);

    expect(fn () => $create->down())->toThrow(RuntimeException::class, 'Preserve or export this data');
    expect(Schema::hasTable('subtitle_generation_cues'))->toBeTrue()
        ->and(Schema::hasTable('subtitle_generation_cue_sources'))->toBeTrue()
        ->and(Schema::hasTable('subtitle_generation_cue_corrections'))->toBeTrue()
        ->and(DB::table('subtitle_generation_cues')->count())->toBe(1)
        ->and(DB::table('subtitle_generation_cue_sources')->where('cue_id', $cueId)->count())->toBe(1)
        ->and(DB::table('subtitle_generation_cue_corrections')->where('cue_id', $cueId)->count())->toBe(1);
});
