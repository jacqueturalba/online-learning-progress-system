<?php

use App\Models\Category;
use App\Models\Lesson;
use App\Models\SubtitleGeneration;
use App\Models\User;
use App\Services\SubtitleCueConflictException;
use App\Services\SubtitleCueSegmentationService;
use App\Services\SubtitleGenerationAggregator;
use App\Services\SubtitleGenerationCueService;
use App\Services\SubtitleGenerationService;
use App\Services\SubtitleProcessingMethod;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

function cueWorkflowFixture(): array
{
    Storage::fake('local');
    $category = Category::query()->create(['name' => 'Cue category '.str()->uuid(), 'sort_order' => 1, 'is_active' => true]);
    $lesson = Lesson::query()->create(['category_id' => $category->id, 'title' => 'Cue timing fixture', 'sort_order' => 1]);
    $admin = User::query()->create(['name' => 'Cue admin', 'email' => 'cue-'.str()->uuid().'@example.test', 'password' => 'local-only', 'role' => 'admin']);
    $service = app(SubtitleGenerationService::class);
    $generation = $service->start($lesson, SubtitleProcessingMethod::OPENAI_WHISPER1, hash('sha256', 'cue-fixture'));
    $service->registerChunks($generation->uuid, [['audio_path' => $generation->workspace_reference.'/chunk-001.mp3', 'timeline_offset_seconds' => 0, 'duration_seconds' => 10]]);
    $words = [
        ['text' => 'The ', 'start' => 1.0, 'end' => 1.2, 'status' => 'timed', 'source_word_index' => 0],
        ['text' => 'Spirit ', 'start' => 1.21, 'end' => 1.7, 'status' => 'timed', 'source_word_index' => 1],
        ['text' => 'of ', 'start' => 1.71, 'end' => 1.9, 'status' => 'timed', 'source_word_index' => 2],
        ['text' => 'God ', 'start' => 1.91, 'end' => 2.2, 'status' => 'timed', 'source_word_index' => 3],
        ['text' => 'gives ', 'start' => 2.21, 'end' => 2.6, 'status' => 'timed', 'source_word_index' => 4],
        ['text' => 'life.', 'start' => 2.61, 'end' => 3.0, 'status' => 'timed', 'source_word_index' => 5],
    ];
    $service->updateChunk($generation->uuid, 1, ['status' => 'succeeded', 'normalized_result' => [
        'text' => 'The Spirit of God gives life.', 'duration_seconds' => 10.0, 'chunk_index' => 1,
        'timeline_offset_seconds' => 0.0, 'diagnostics' => ['invalid_timestamp_count' => 0], 'words' => $words,
    ]]);
    $service->updateGenerationStatus($generation->uuid, 'transcribing');
    app(SubtitleGenerationAggregator::class)->coordinate($generation->uuid);
    return [$lesson, $generation->fresh(), $admin, $words];
}

it('segments sentence cues, preserves normalized words, persists millisecond revisions, and rebuilds English SRT', function () {
    [$lesson, $generation, $admin] = cueWorkflowFixture();
    $original = $generation->chunks()->firstOrFail()->normalized_result;
    $service = app(SubtitleGenerationCueService::class);
    $result = $service->initializeEnglish($lesson, $generation->uuid);
    expect($result['cues'])->toHaveCount(1)
        ->and($result['cues'][0]['id'])->toMatch('/^[0-9a-f-]{36}$/i')
        ->and($result['cues'][0]['text'])->toBe('The Spirit of God gives life.')
        ->and($result['cues'][0]['start_ms'])->toBe(1000)
        ->and($result['cues'][0]['end_ms'])->toBe(3000)
        ->and($result['cues'][0]['source_chunks'])->toBe([1]);
    $singleCue = $service->showCue($lesson, $generation->uuid, $result['cues'][0]['id']);
    expect($singleCue['cue']['id'])->toBe($result['cues'][0]['id'])
        ->and($singleCue['cue']['sources'][0]['source_start_word_index'])->toBe(0)
        ->and($singleCue['cue']['validation']['valid'])->toBeTrue();

    $saved = $service->correctTiming($lesson, $generation->uuid, $result['cues'][0]['id'], 'en', 1100, 3100, 0, $admin->id);
    expect($saved['revision'])->toBe(1)->and($saved['start_ms'])->toBe(1100)->and($saved['end_ms'])->toBe(3100);
    $review = $service->show($lesson, $generation->uuid);
    expect($review['progress']['corrected'])->toBe(1)->and($review['progress']['needs_review'])->toBe(0)
        ->and($review['cues'][0]['validation_status'])->toBe('valid');
    expect(fn () => $service->correctTiming($lesson, $generation->uuid, $result['cues'][0]['id'], 'en', 1200, 3200, 0, $admin->id))
        ->toThrow(SubtitleCueConflictException::class);
    expect($service->history($lesson, $generation->uuid, $result['cues'][0]['id'])['history'])->toHaveCount(1)
        ->and($generation->fresh()->chunks()->firstOrFail()->normalized_result)->toBe($original);
    $aggregate = $service->aggregateEnglish($lesson, $generation->uuid);
    expect($aggregate['status'])->toBe('ready_for_review')
        ->and($aggregate['srt_text'])->toContain('00:00:01,100 --> 00:00:03,100', 'The Spirit of God gives life.');
});

it('marks timing unknown rather than inventing timestamps for words without source timing', function () {
    $cues = app(SubtitleCueSegmentationService::class)->segment([
        ['text' => 'Unknown ', 'start_ms' => null, 'end_ms' => null, 'chunk_id' => 1, 'source_word_index' => 0],
        ['text' => 'timing.', 'start_ms' => null, 'end_ms' => null, 'chunk_id' => 1, 'source_word_index' => 1],
    ]);
    expect($cues)->toHaveCount(1)->and($cues[0]['start_ms'])->toBeNull()->and($cues[0]['end_ms'])->toBeNull()
        ->and($cues[0]['timing_status'])->toBe('needs_review')->and($cues[0]['segmentation_metadata']['manual_timing_required'])->toBeTrue();
});

it('reconstructs spaces and punctuation when recognized word tokens omit whitespace', function () {
    $cues = app(SubtitleCueSegmentationService::class)->segment([
        ['text' => 'The', 'start_ms' => 1000, 'end_ms' => 1200, 'chunk_id' => 1, 'source_word_index' => 0],
        ['text' => 'Lord', 'start_ms' => 1210, 'end_ms' => 1500, 'chunk_id' => 1, 'source_word_index' => 1],
        ['text' => ',', 'start_ms' => 1510, 'end_ms' => 1550, 'chunk_id' => 1, 'source_word_index' => 2],
        ['text' => 'he', 'start_ms' => 1560, 'end_ms' => 1700, 'chunk_id' => 1, 'source_word_index' => 3],
        ['text' => "'s", 'start_ms' => 1710, 'end_ms' => 1800, 'chunk_id' => 1, 'source_word_index' => 4],
        ['text' => 'good.', 'start_ms' => 1810, 'end_ms' => 2200, 'chunk_id' => 1, 'source_word_index' => 5],
    ]);

    expect($cues)->toHaveCount(1)->and($cues[0]['text'])->toBe("The Lord, he's good.");

    $filipino = app(SubtitleCueSegmentationService::class)->segment([
        ['text' => 'Mahal', 'start_ms' => null, 'end_ms' => null, 'chunk_id' => 0, 'source_word_index' => 0],
        ['text' => 'na', 'start_ms' => null, 'end_ms' => null, 'chunk_id' => 0, 'source_word_index' => 1],
        ['text' => 'Diyos,', 'start_ms' => null, 'end_ms' => null, 'chunk_id' => 0, 'source_word_index' => 2],
        ['text' => 'salamat.', 'start_ms' => null, 'end_ms' => null, 'chunk_id' => 0, 'source_word_index' => 3],
    ]);
    expect($filipino)->toHaveCount(1)->and($filipino[0]['text'])->toBe('Mahal na Diyos, salamat.');
});

it('keeps punctuation attached when provider word tokens include surrounding whitespace', function () {
    $cues = app(SubtitleCueSegmentationService::class)->segment([
        ['text' => 'The ', 'start_ms' => 1000, 'end_ms' => 1200, 'chunk_id' => 1, 'source_word_index' => 0],
        ['text' => 'Lord ', 'start_ms' => 1210, 'end_ms' => 1500, 'chunk_id' => 1, 'source_word_index' => 1],
        ['text' => ', ', 'start_ms' => 1510, 'end_ms' => 1550, 'chunk_id' => 1, 'source_word_index' => 2],
        ['text' => 'he ', 'start_ms' => 1560, 'end_ms' => 1700, 'chunk_id' => 1, 'source_word_index' => 3],
        ['text' => "'s ", 'start_ms' => 1710, 'end_ms' => 1800, 'chunk_id' => 1, 'source_word_index' => 4],
        ['text' => 'good.', 'start_ms' => 1810, 'end_ms' => 2200, 'chunk_id' => 1, 'source_word_index' => 5],
    ]);

    expect($cues)->toHaveCount(1)->and($cues[0]['text'])->toBe("The Lord, he's good.");
});

it('rejects cue corrections before the prepared audio timeline start', function () {
    [$lesson, $generation, $admin] = cueWorkflowFixture();
    $generation->update(['expected_timeline_start_seconds' => 0.5, 'expected_timeline_end_seconds' => 10]);
    $cue = app(SubtitleGenerationCueService::class)->initializeEnglish($lesson, $generation->uuid)['cues'][0];

    expect(fn () => app(SubtitleGenerationCueService::class)->correctTiming(
        $lesson, $generation->uuid, $cue['id'], 'en', 400, 1400, 0, $admin->id
    ))->toThrow(RuntimeException::class, 'Cue timing exceeds the available lesson audio.');
    expect($generation->subtitleCues()->firstOrFail()->corrections()->count())->toBe(0);
});

it('accepts the configured 50 millisecond cue minimum and rejects shorter timing', function () {
    [$lesson, $generation, $admin] = cueWorkflowFixture();
    config(['subtitle_cues.rules.min_duration_ms' => 50, 'subtitle_cues.rules.max_reading_cps' => 1000]);
    $cue = app(SubtitleGenerationCueService::class)->initializeEnglish($lesson, $generation->uuid)['cues'][0];
    $service = app(SubtitleGenerationCueService::class);

    expect(fn () => $service->correctTiming($lesson, $generation->uuid, $cue['id'], 'en', 1000, 1049, 0, $admin->id))
        ->toThrow(RuntimeException::class, 'Cue duration is outside the configured limits.');
    $saved = $service->correctTiming($lesson, $generation->uuid, $cue['id'], 'en', 1000, 1050, 0, $admin->id);

    expect($saved['end_ms'] - $saved['start_ms'])->toBe(50)->and($saved['revision'])->toBe(1);
});

it('accepts a 15 second cue and rejects durations above the configured maximum', function () {
    expect(config('subtitle_cues.rules.min_duration_ms'))->toBe(50)
        ->and(config('subtitle_cues.rules.max_duration_ms'))->toBe(15000);
    [$lesson, $generation, $admin] = cueWorkflowFixture();
    $generation->update(['expected_timeline_end_seconds' => 20]);
    $cue = app(SubtitleGenerationCueService::class)->initializeEnglish($lesson, $generation->uuid)['cues'][0];
    $service = app(SubtitleGenerationCueService::class);

    expect(fn () => $service->correctTiming($lesson, $generation->uuid, $cue['id'], 'en', 1000, 16001, 0, $admin->id))
        ->toThrow(RuntimeException::class, 'Cue duration is outside the configured limits.');
    $saved = $service->correctTiming($lesson, $generation->uuid, $cue['id'], 'en', 1000, 16000, 0, $admin->id);

    expect($saved['end_ms'] - $saved['start_ms'])->toBe(15000)->and($saved['revision'])->toBe(1);
});

it('enforces and reports a 50 character-per-second maximum reading speed without a minimum', function () {
    expect(config('subtitle_cues.rules.max_reading_cps'))->toBe(50)
        ->and(config('subtitle_cues.rules'))->not->toHaveKey('min_reading_cps');
    [$lesson, $generation, $admin] = cueWorkflowFixture();
    config(['subtitle_cues.rules.max_reading_cps' => 50]);
    $cue = app(SubtitleGenerationCueService::class)->initializeEnglish($lesson, $generation->uuid)['cues'][0];
    $record = $generation->subtitleCues()->where('uuid', $cue['id'])->firstOrFail();
    $record->update(['text' => 'ABC']);
    $service = app(SubtitleGenerationCueService::class);

    expect(fn () => $service->correctTiming($lesson, $generation->uuid, $cue['id'], 'en', 1000, 1050, 0, $admin->id))
        ->toThrow(RuntimeException::class, 'This cue exceeds the maximum reading speed.');
    $record->update(['text' => 'AB']);
    $saved = $service->correctTiming($lesson, $generation->uuid, $cue['id'], 'en', 1000, 1050, 0, $admin->id);
    $base = "/api/admin/lessons/{$lesson->id}/subtitle-generations/{$generation->uuid}/cues";

    expect($saved['revision'])->toBe(1);
    $this->actingAs($admin)->getJson($base.'?language=en')->assertOk()
        ->assertJsonPath('validation_rules.max_reading_cps', 50)
        ->assertJsonMissingPath('validation_rules.min_reading_cps');
});

it('serves the cue-level admin API with stable IDs and returns conflicts for stale revisions', function () {
    [$lesson, $generation, $admin] = cueWorkflowFixture();
    $base = "/api/admin/lessons/{$lesson->id}/subtitle-generations/{$generation->uuid}/cues";
    $this->getJson($base)->assertUnauthorized();
    $this->actingAs($admin)->postJson($base.'/initialize')->assertCreated()->assertJsonPath('language', 'en');
    $response = $this->getJson($base.'?language=en')->assertOk()->assertJsonPath('progress.total', 1);
    $response->assertJsonPath('validation_rules.min_duration_ms', 50)
        ->assertJsonPath('validation_rules.max_duration_ms', 15000);
    $cueId = $response->json('cues.0.id');
    expect($cueId)->toMatch('/^[0-9a-f-]{36}$/i');
    $this->getJson($base.'/'.$cueId)->assertOk()->assertJsonPath('cue.id', $cueId);
    $this->patchJson($base.'/'.$cueId.'/timing', ['language' => 'en', 'start_ms' => 1100, 'end_ms' => 3100, 'expected_revision' => 0])
        ->assertOk()->assertJsonPath('revision', 1);
    $this->patchJson($base.'/'.$cueId.'/timing', ['language' => 'en', 'start_ms' => 1200, 'end_ms' => 3200, 'expected_revision' => 0])
        ->assertStatus(409)->assertJsonPath('current_revision', 1);
});
