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

it('serves the cue-level admin API with stable IDs and returns conflicts for stale revisions', function () {
    [$lesson, $generation, $admin] = cueWorkflowFixture();
    $base = "/api/admin/lessons/{$lesson->id}/subtitle-generations/{$generation->uuid}/cues";
    $this->getJson($base)->assertUnauthorized();
    $this->actingAs($admin)->postJson($base.'/initialize')->assertCreated()->assertJsonPath('language', 'en');
    $response = $this->getJson($base.'?language=en')->assertOk()->assertJsonPath('progress.total', 1);
    $cueId = $response->json('cues.0.id');
    expect($cueId)->toMatch('/^[0-9a-f-]{36}$/i');
    $this->getJson($base.'/'.$cueId)->assertOk()->assertJsonPath('cue.id', $cueId);
    $this->patchJson($base.'/'.$cueId.'/timing', ['language' => 'en', 'start_ms' => 1100, 'end_ms' => 3100, 'expected_revision' => 0])
        ->assertOk()->assertJsonPath('revision', 1);
    $this->patchJson($base.'/'.$cueId.'/timing', ['language' => 'en', 'start_ms' => 1200, 'end_ms' => 3200, 'expected_revision' => 0])
        ->assertStatus(409)->assertJsonPath('current_revision', 1);
});
