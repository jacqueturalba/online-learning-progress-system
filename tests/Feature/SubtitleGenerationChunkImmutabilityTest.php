<?php

use App\Models\Category;
use App\Models\Lesson;
use App\Models\SubtitleGeneration;
use App\Services\SubtitleGenerationService;
use App\Services\SubtitleProcessingMethod;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

function phase6bGenerationWithChunk(): array
{
    Storage::fake('local');
    $category = Category::query()->create(['name' => 'Phase 6B '.str()->uuid(), 'sort_order' => 1, 'is_active' => true]);
    $lesson = Lesson::query()->create(['category_id' => $category->id, 'title' => 'Chunk immutability fixture', 'sort_order' => 1]);
    $service = app(SubtitleGenerationService::class);
    $generation = $service->start($lesson, SubtitleProcessingMethod::OPENAI_WHISPER1, hash('sha256', 'phase6b-video'));
    $service->registerChunks($generation->uuid, [[
        'audio_path' => $generation->workspace_reference.'/chunk-001.mp3',
        'timeline_offset_seconds' => 0,
        'duration_seconds' => 10,
    ]]);

    return [$lesson, $generation->fresh(), $service];
}

function phase6bNormalizedResult(string $text = 'Original.', int $sourceWordIndex = 0): array
{
    return [
        'text' => $text,
        'words' => [['text' => $text, 'start' => 1.0, 'end' => 1.5, 'status' => 'timed', 'source_word_index' => $sourceWordIndex]],
        'duration_seconds' => 10.0,
        'chunk_index' => 1,
        'timeline_offset_seconds' => 0.0,
        'diagnostics' => ['invalid_timestamp_count' => 0],
    ];
}

it('accepts an identical succeeded retry as a no-op without touching the chunk row', function () {
    [, $generation, $service] = phase6bGenerationWithChunk();
    $changes = [
        'status' => 'succeeded',
        'normalized_result' => phase6bNormalizedResult(),
        'artifact_references' => ['response' => $generation->workspace_reference.'/response.json'],
    ];
    Carbon::setTestNow('2026-11-29 10:00:00');
    expect($service->updateChunk($generation->uuid, 1, $changes))->toBeTrue();
    $chunk = $generation->fresh()->chunks()->firstOrFail();
    $updatedAt = $chunk->updated_at;

    Carbon::setTestNow('2026-11-29 10:05:00');
    expect($service->updateChunk($generation->uuid, 1, $changes))->toBeTrue()
        ->and($chunk->fresh()->updated_at->equalTo($updatedAt))->toBeTrue()
        ->and($chunk->fresh()->normalized_result)->toEqual($changes['normalized_result'])
        ->and($chunk->fresh()->artifact_references)->toBe($changes['artifact_references']);
    Carbon::setTestNow();
});

it('rejects a conflicting normalized result for a succeeded chunk', function () {
    [, $generation, $service] = phase6bGenerationWithChunk();
    $service->updateChunk($generation->uuid, 1, ['status' => 'succeeded', 'normalized_result' => phase6bNormalizedResult()]);

    expect($service->updateChunk($generation->uuid, 1, [
        'status' => 'succeeded', 'normalized_result' => phase6bNormalizedResult('Changed.'),
    ]))->toBeFalse()
        ->and($generation->fresh()->chunks()->firstOrFail()->normalized_result)->toEqual(phase6bNormalizedResult());
});

it('rejects conflicting artifact references for a succeeded chunk', function () {
    [, $generation, $service] = phase6bGenerationWithChunk();
    $original = $generation->workspace_reference.'/original.json';
    $service->updateChunk($generation->uuid, 1, [
        'status' => 'succeeded', 'normalized_result' => phase6bNormalizedResult(), 'artifact_references' => ['response' => $original],
    ]);

    expect($service->updateChunk($generation->uuid, 1, [
        'status' => 'succeeded', 'normalized_result' => phase6bNormalizedResult(),
        'artifact_references' => ['response' => $generation->workspace_reference.'/different.json'],
    ]))->toBeFalse()
        ->and($generation->fresh()->chunks()->firstOrFail()->artifact_references)->toBe(['response' => $original]);
});

it('rejects chunk writes after finalization or terminal generation states', function (string $terminalStatus) {
    [$lesson, $generation, $service] = phase6bGenerationWithChunk();
    if ($terminalStatus === 'superseded') {
        $service->start($lesson, SubtitleProcessingMethod::OPENAI_WHISPER1, hash('sha256', 'new-phase6b-video'));
    } else {
        SubtitleGeneration::query()->whereKey($generation->id)->update(['status' => $terminalStatus]);
    }

    expect($service->updateChunk($generation->uuid, 1, [
        'status' => 'succeeded', 'normalized_result' => phase6bNormalizedResult(),
        'artifact_references' => ['late' => $generation->workspace_reference.'/late.json'],
    ]))->toBeFalse()
        ->and($generation->fresh()->chunks()->firstOrFail()->status)->toBe('pending')
        ->and($generation->fresh()->chunks()->firstOrFail()->normalized_result)->toBeNull();
})->with(['ready_for_review', 'english_approved', 'failed', 'superseded', 'completed']);

it('continues to accept legitimate processing updates before a chunk succeeds', function () {
    [, $generation, $service] = phase6bGenerationWithChunk();

    expect($service->updateChunk($generation->uuid, 1, ['status' => 'processing']))->toBeTrue()
        ->and($service->updateChunk($generation->uuid, 1, [
            'status' => 'succeeded', 'normalized_result' => phase6bNormalizedResult(),
        ]))->toBeTrue()
        ->and($generation->fresh()->chunks()->firstOrFail()->status)->toBe('succeeded');
});
