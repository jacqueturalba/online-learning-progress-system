<?php

use App\Models\AiOperationUsage;
use App\Models\Category;
use App\Models\Lesson;
use App\Models\SubtitleGeneration;
use App\Models\SubtitleGenerationChunk;
use App\Services\SubtitleGenerationService;
use App\Services\SubtitleProcessingMethod;
use Illuminate\Database\QueryException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

function generationFoundationLesson(): Lesson
{
    $category = Category::query()->create(['name' => 'Generation '.str()->uuid(), 'sort_order' => 1, 'is_active' => true]);
    return Lesson::query()->create(['category_id' => $category->id, 'title' => 'Generation foundation', 'sort_order' => 1]);
}

it('creates a fresh uuid and isolated workspace for every request with the same lesson, method, and video', function () {
    Storage::fake('local');
    $lesson = generationFoundationLesson();
    $service = app(SubtitleGenerationService::class);
    $fingerprint = hash('sha256', 'same source video');

    $first = $service->start($lesson, SubtitleProcessingMethod::OPENAI_WHISPER1, $fingerprint);
    $second = $service->start($lesson, SubtitleProcessingMethod::OPENAI_WHISPER1, $fingerprint);

    expect($first->uuid)->not->toBe($second->uuid)
        ->and($first->workspace_reference)->not->toBe($second->workspace_reference)
        ->and(Storage::disk('local')->directoryExists($first->workspace_reference))->toBeTrue()
        ->and(Storage::disk('local')->directoryExists($second->workspace_reference))->toBeTrue()
        ->and($first->provider)->toBe('openai')
        ->and($second->provider)->toBe('openai')
        ->and($first->source_video_fingerprint)->toBe($fingerprint)
        ->and($first->fresh()->status)->toBe('superseded')
        ->and($lesson->fresh()->activeSubtitleGeneration->is($second->fresh()))->toBeTrue()
        ->and($lesson->subtitleGenerations()->count())->toBe(2);
});

it('persists the selected WhisperX provider and method on the generation', function () {
    Storage::fake('local');
    $generation = app(SubtitleGenerationService::class)->start(
        generationFoundationLesson(), SubtitleProcessingMethod::BOUNDED, hash('sha256', 'video'),
    );

    expect($generation->provider)->toBe('whisperx')
        ->and($generation->processing_method)->toBe(SubtitleProcessingMethod::BOUNDED);
});

it('registers ordered chunk records idempotently within one generation and keeps AI usage linked', function () {
    Storage::fake('local');
    $lesson = generationFoundationLesson();
    $generationService = app(SubtitleGenerationService::class);
    $generation = $generationService->start($lesson, SubtitleProcessingMethod::OPENAI_WHISPER1, hash('sha256', 'video'));
    $chunks = [
        ['audio_path' => $generation->workspace_reference.'/chunk-001.mp3', 'timeline_offset_seconds' => 0, 'duration_seconds' => 60],
        ['audio_path' => $generation->workspace_reference.'/chunk-002.mp3', 'timeline_offset_seconds' => 58.5, 'duration_seconds' => 60],
    ];

    $firstAttempt = $generationService->registerChunks($generation->uuid, $chunks);
    $retry = $generationService->registerChunks($generation->uuid, $chunks);
    $operation = AiOperationUsage::query()->create([
        'service' => 'transcription', 'model' => 'whisper-1', 'lesson_id' => $lesson->id,
        'status' => 'queued', 'idempotency_key' => $generationService->chunkIdempotencyKey($generation->uuid, 1),
        'request_fingerprint' => hash('sha256', 'request'),
    ]);
    expect($generationService->updateChunk($generation->uuid, 1, [
        'status' => 'processing', 'ai_operation_usage_id' => $operation->id,
        'artifact_references' => ['raw' => $generation->workspace_reference.'/chunk-001-response.json'],
    ]))->toBeTrue();

    $stored = $generation->fresh()->chunks;
    expect($firstAttempt[0]->id)->toBe($retry[0]->id)
        ->and($generation->fresh()->expected_chunk_count)->toBe(2)
        ->and($stored->pluck('chunk_index')->all())->toBe([1, 2])
        ->and($stored[0]->timeline_offset_seconds)->toBe('0.000')
        ->and($stored[1]->timeline_offset_seconds)->toBe('58.500')
        ->and($stored[0]->artifact_references)->toBe(['raw' => $generation->workspace_reference.'/chunk-001-response.json'])
        ->and($stored[0]->aiOperation->is($operation))->toBeTrue()
        ->and($operation->fresh()->subtitleGenerationChunk->is($stored[0]))->toBeTrue();
});

it('rejects a late terminal-generation worker write after a newer run becomes active', function () {
    Storage::fake('local');
    $lesson = generationFoundationLesson();
    $service = app(SubtitleGenerationService::class);
    $old = $service->start($lesson, SubtitleProcessingMethod::OPENAI_WHISPER1, hash('sha256', 'video'));
    $service->registerChunks($old->uuid, [[
        'audio_path' => $old->workspace_reference.'/chunk-001.mp3', 'timeline_offset_seconds' => 0, 'duration_seconds' => 60,
    ]]);
    // Completed generations are intentionally not relabeled by start(); a late
    // worker must still be rejected based on the lesson's active UUID.
    $old->update(['status' => 'completed']);
    $new = $service->start($lesson, SubtitleProcessingMethod::OPENAI_WHISPER1, hash('sha256', 'video'));

    expect($old->fresh()->status)->toBe('completed')
        ->and($service->updateChunk($old->uuid, 1, [
            'status' => 'succeeded', 'artifact_references' => [$old->workspace_reference.'/late-output.srt'],
        ]))->toBeFalse()
        ->and($old->fresh()->chunks()->firstOrFail()->status)->toBe('pending')
        ->and($new->fresh()->uuid)->toBe($lesson->fresh()->active_subtitle_generation_uuid);
});

it('issues worker row reads in lesson-generation-chunk lock order', function () {
    Storage::fake('local');
    $lesson = generationFoundationLesson();
    $service = app(SubtitleGenerationService::class);
    $generation = $service->start($lesson, SubtitleProcessingMethod::OPENAI_WHISPER1, hash('sha256', 'video'));
    $service->registerChunks($generation->uuid, [[
        'audio_path' => $generation->workspace_reference.'/chunk-001.mp3', 'timeline_offset_seconds' => 0, 'duration_seconds' => 60,
    ]]);

    $queries = [];
    DB::listen(function (QueryExecuted $query) use (&$queries): void { $queries[] = strtolower($query->sql); });
    expect($service->updateChunk($generation->uuid, 1, ['status' => 'processing']))->toBeTrue();

    $lessonRead = array_search(true, array_map(fn (string $sql): bool => str_contains($sql, 'from "lessons"'), $queries), true);
    if ($lessonRead === false) $lessonRead = array_search(true, array_map(fn (string $sql): bool => str_contains($sql, 'lessons'), $queries), true);
    $afterLesson = $lessonRead === false ? [] : array_slice($queries, $lessonRead + 1);
    $generationRelative = array_search(true, array_map(fn (string $sql): bool => str_contains($sql, 'subtitle_generations'), $afterLesson), true);
    $generationLockRead = $generationRelative === false ? false : $lessonRead + 1 + $generationRelative;
    $afterGeneration = $generationLockRead === false ? [] : array_slice($queries, $generationLockRead + 1);
    $chunkRelative = array_search(true, array_map(fn (string $sql): bool => str_contains($sql, 'subtitle_generation_chunks'), $afterGeneration), true);
    $chunkLockRead = $chunkRelative === false ? false : $generationLockRead + 1 + $chunkRelative;

    // SQLite omits FOR UPDATE and does not model MariaDB row-lock concurrency;
    // this asserts only the order in which the service requests its locked rows.
    expect($lessonRead)->not->toBeFalse()
        ->and($generationLockRead)->not->toBeFalse()
        ->and($chunkLockRead)->not->toBeFalse()
        ->and($lessonRead)->toBeLessThan($generationLockRead)
        ->and($generationLockRead)->toBeLessThan($chunkLockRead);
});

it('does not let an older generation worker update chunks after a fresh generation becomes active', function () {
    Storage::fake('local');
    $lesson = generationFoundationLesson();
    $service = app(SubtitleGenerationService::class);
    $old = $service->start($lesson, SubtitleProcessingMethod::OPENAI_WHISPER1, hash('sha256', 'video'));
    $service->registerChunks($old->uuid, [[
        'audio_path' => $old->workspace_reference.'/chunk-001.mp3', 'timeline_offset_seconds' => 0, 'duration_seconds' => 60,
    ]]);
    $new = $service->start($lesson, SubtitleProcessingMethod::OPENAI_WHISPER1, hash('sha256', 'video'));

    expect($service->updateChunk($old->uuid, 1, ['status' => 'succeeded', 'artifact_references' => ['srt' => 'stale.srt']]))->toBeFalse()
        ->and($old->fresh()->chunks()->firstOrFail()->status)->toBe('pending')
        ->and($old->fresh()->chunks()->firstOrFail()->artifact_references)->toBeNull()
        ->and($new->fresh()->status)->toBe('queued')
        ->and($lesson->fresh()->active_subtitle_generation_uuid)->toBe($new->uuid);
});

it('rejects retries that change chunk input and enforces unique generation and chunk identities', function () {
    Storage::fake('local');
    $lesson = generationFoundationLesson();
    $service = app(SubtitleGenerationService::class);
    $generation = $service->start($lesson, SubtitleProcessingMethod::OPENAI_WHISPER1, hash('sha256', 'video'));
    $original = ['audio_path' => $generation->workspace_reference.'/chunk-001.mp3', 'timeline_offset_seconds' => 0, 'duration_seconds' => 60];
    $service->registerChunks($generation->uuid, [$original]);

    expect(fn () => $service->registerChunks($generation->uuid, [[...$original, 'duration_seconds' => 61]]))
        ->toThrow(RuntimeException::class);
    expect(fn () => SubtitleGeneration::query()->create([
        'uuid' => $generation->uuid, 'lesson_id' => $lesson->id,
        'processing_method' => SubtitleProcessingMethod::OPENAI_WHISPER1, 'provider' => 'openai',
        'source_video_fingerprint' => hash('sha256', 'video'), 'status' => 'queued',
        'workspace_reference' => $generation->workspace_reference,
    ]))->toThrow(QueryException::class);
    expect(fn () => SubtitleGenerationChunk::query()->create([
        'generation_id' => $generation->id, 'chunk_index' => 1,
        'audio_path' => $original['audio_path'], 'timeline_offset_seconds' => 0,
        'duration_seconds' => 60, 'status' => 'pending',
    ]))->toThrow(QueryException::class);
    expect(fn () => SubtitleGenerationChunk::query()->create([
        'generation_id' => 999999, 'chunk_index' => 2,
        'audio_path' => $generation->workspace_reference.'/chunk-002.mp3',
        'timeline_offset_seconds' => 60, 'duration_seconds' => 30, 'status' => 'pending',
    ]))->toThrow(QueryException::class);
});

it('rejects unsupported methods, malformed fingerprints, and chunk paths outside the generation workspace', function () {
    Storage::fake('local');
    $lesson = generationFoundationLesson();
    $service = app(SubtitleGenerationService::class);

    expect(fn () => $service->start($lesson, 'unknown', hash('sha256', 'video')))->toThrow(RuntimeException::class)
        ->and(fn () => $service->start($lesson, SubtitleProcessingMethod::OPENAI_WHISPER1, 'not-a-hash'))->toThrow(RuntimeException::class);
    $generation = $service->start($lesson, SubtitleProcessingMethod::OPENAI_WHISPER1, hash('sha256', 'video'));
    expect(fn () => $service->registerChunks($generation->uuid, [[
        'audio_path' => 'another-generation/chunk.mp3', 'timeline_offset_seconds' => 0, 'duration_seconds' => 30,
    ]]))->toThrow(RuntimeException::class);
    $service->registerChunks($generation->uuid, [[
        'audio_path' => $generation->workspace_reference.'/chunk-001.mp3', 'timeline_offset_seconds' => 0, 'duration_seconds' => 30,
    ]]);
    expect(fn () => $service->updateChunk($generation->uuid, 1, [
        'status' => 'succeeded', 'artifact_references' => ['srt' => 'shared/subtitles/lesson.srt'],
    ]))->toThrow(RuntimeException::class)
        ->and(fn () => $service->updateChunk($generation->uuid, 1, [
            'status' => 'succeeded', 'artifact_references' => ['srt' => $generation->workspace_reference.'/../other-generation/subtitles.srt'],
        ]))->toThrow(RuntimeException::class);
});
