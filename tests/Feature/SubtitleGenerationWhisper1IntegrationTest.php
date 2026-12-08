<?php

use App\Jobs\PrepareWhisper1SubtitleGeneration;
use App\Models\AiIntegration;
use App\Models\AiOperationUsage;
use App\Models\AiServiceAssignment;
use App\Models\Category;
use App\Models\Lesson;
use App\Models\SiteSetting;
use App\Models\SubtitleGeneration;
use App\Models\User;
use App\Services\AiOperationService;
use App\Services\LessonAudioPreparationService;
use App\Services\NormalizedSubtitleChunkResult;
use App\Services\RunAiOperation;
use App\Services\SubtitleChunkResultNormalizer;
use App\Services\SubtitleGenerationService;
use App\Services\SubtitleProcessingMethod;
use App\Services\Whisper1CombinedSubtitleService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

function generationWhisper1Lesson(): Lesson
{
    $category = Category::query()->create(['name' => 'Whisper generation '.str()->uuid(), 'sort_order' => 1, 'is_active' => true]);
    $lesson = Lesson::query()->create(['category_id' => $category->id, 'title' => 'Generation Whisper test', 'sort_order' => 1]);
    $lesson->update(['video_path' => 'lesson-videos/'.str()->uuid().'.mp4']);
    Storage::disk('local')->put($lesson->video_path, 'small fixture video');
    return $lesson;
}

function generationWhisper1Assignment(): AiIntegration
{
    $integration = AiIntegration::query()->create([
        'provider' => 'openai', 'label' => 'Generation Whisper fixture',
        'endpoint' => 'https://api.openai.com/v1', 'credentials' => ['api_key' => 'fixture-key'], 'is_enabled' => true,
    ]);
    AiServiceAssignment::query()->create([
        'service' => 'transcription', 'ai_integration_id' => $integration->id,
        'model' => 'whisper-1', 'target_language' => null,
    ]);
    return $integration;
}

function generationWhisper1Admin(): User
{
    return User::query()->create([
        'name' => 'Generation admin', 'email' => 'generation-'.str()->uuid().'@example.test',
        'password' => 'not-a-real-password', 'role' => 'admin', 'email_verified_at' => now(),
    ]);
}

function generationPreparationUsage(SubtitleGeneration $generation, Lesson $lesson): AiOperationUsage
{
    return AiOperationUsage::query()->create([
        'service' => 'audio_preparation', 'model' => 'ffmpeg-local', 'lesson_id' => $lesson->id,
        'status' => 'queued', 'idempotency_key' => 'subtitle-gen-'.$generation->uuid.'-prepare',
        'request_fingerprint' => hash('sha256', $generation->uuid),
        'result' => ['processing_method' => $generation->processing_method, 'generation_uuid' => $generation->uuid],
    ]);
}

it('starts a fresh generation for each Whisper-1 request with a fixed method and private workspace', function () {
    Storage::fake('local');
    Queue::fake();
    $lesson = generationWhisper1Lesson();
    generationWhisper1Assignment();
    $admin = generationWhisper1Admin();
    SubtitleProcessingMethod::save(SubtitleProcessingMethod::OPENAI_WHISPER1);
    config(['queue.default' => 'database']);

    $first = $this->actingAs($admin)->postJson('/api/admin/lessons/'.$lesson->id.'/subtitle-workflow/transcribe')->assertAccepted();
    $this->actingAs($admin)->postJson('/api/admin/lessons/'.$lesson->id.'/subtitle-workflow/transcribe')->assertUnprocessable();
    app(SubtitleGenerationService::class)->updateGenerationStatus($first->json('generation_uuid'), 'failed', 'FixtureFailure', 'retry fixture');
    SubtitleProcessingMethod::save(SubtitleProcessingMethod::STANDARD);
    expect(SubtitleGeneration::query()->where('uuid', $first->json('generation_uuid'))->value('processing_method'))
        ->toBe(SubtitleProcessingMethod::OPENAI_WHISPER1);
    SubtitleProcessingMethod::save(SubtitleProcessingMethod::OPENAI_WHISPER1);
    $second = $this->actingAs($admin)->postJson('/api/admin/lessons/'.$lesson->id.'/subtitle-workflow/transcribe')->assertAccepted();

    $firstUuid = $first->json('generation_uuid');
    $secondUuid = $second->json('generation_uuid');
    expect($firstUuid)->not->toBe($secondUuid)
        ->and($first->json('operation_id'))->not->toBe($second->json('operation_id'))
        ->and(SubtitleGeneration::query()->count())->toBe(2)
        ->and(SubtitleGeneration::query()->where('uuid', $firstUuid)->value('processing_method'))->toBe(SubtitleProcessingMethod::OPENAI_WHISPER1)
        ->and(SubtitleGeneration::query()->where('uuid', $secondUuid)->value('provider'))->toBe('openai')
        ->and(Queue::pushed(PrepareWhisper1SubtitleGeneration::class))->toHaveCount(2);
});

it('registers all generation chunks before dispatch and associates each idempotent operation to its chunk', function () {
    Storage::fake('local');
    Queue::fake();
    $lesson = generationWhisper1Lesson();
    $integration = generationWhisper1Assignment();
    $sourceFingerprint = hash_file('sha256', Storage::disk('local')->path($lesson->video_path));
    $generation = app(SubtitleGenerationService::class)->start($lesson, SubtitleProcessingMethod::OPENAI_WHISPER1, $sourceFingerprint);
    $preparationUsage = generationPreparationUsage($generation, $lesson);
    $firstPath = $generation->workspace_reference.'/chunk-001.mp3';
    $secondPath = $generation->workspace_reference.'/chunk-002.mp3';
    Storage::disk('local')->put($firstPath, 'audio one');
    Storage::disk('local')->put($secondPath, 'audio two');
    $preparation = Mockery::mock(LessonAudioPreparationService::class);
    $preparation->shouldReceive('prepare')->twice()->withArgs(fn (Lesson $input, string $workspace): bool =>
        (int) $input->id === (int) $lesson->id && $workspace === $generation->workspace_reference)->andReturn([
        'workspace' => $generation->workspace_reference,
        'duration_seconds' => 118.5,
        'timeline_start_seconds' => 0,
        'audio_path' => $generation->workspace_reference.'/audio.mp3',
        'chunks' => [
            ['path' => $firstPath, 'offset_seconds' => 0, 'duration_seconds' => 60, 'size_bytes' => 100, 'overlap_before_seconds' => 0],
            ['path' => $secondPath, 'offset_seconds' => 58.5, 'duration_seconds' => 60, 'size_bytes' => 100, 'overlap_before_seconds' => 1.5],
        ],
    ]);
    app()->instance(LessonAudioPreparationService::class, $preparation);

    SubtitleProcessingMethod::save(SubtitleProcessingMethod::STANDARD);
    $job = new PrepareWhisper1SubtitleGeneration($generation->uuid, $preparationUsage->id);
    $job->handle($preparation, app(AiOperationService::class), app(SubtitleGenerationService::class), app(SubtitleChunkResultNormalizer::class));
    $job->handle($preparation, app(AiOperationService::class), app(SubtitleGenerationService::class), app(SubtitleChunkResultNormalizer::class));

    $chunks = $generation->fresh()->chunks;
    $jobs = Queue::pushed(RunAiOperation::class);
    expect($chunks)->toHaveCount(2)
        ->and($generation->fresh()->expected_chunk_count)->toBe(2)
        ->and($generation->fresh()->status)->toBe('transcribing')
        ->and($jobs)->toHaveCount(2)
        ->and($chunks[0]->ai_operation_usage_id)->not->toBeNull()
        ->and($chunks[1]->ai_operation_usage_id)->not->toBeNull()
        ->and($chunks[0]->ai_operation_usage_id)->not->toBe($chunks[1]->ai_operation_usage_id);

    foreach ($chunks as $position => $chunk) {
        $operation = $chunk->aiOperation;
        $jobPayload = json_decode(Crypt::decryptString($jobs[$position]->encryptedPayload), true, flags: JSON_THROW_ON_ERROR);
        expect($operation->idempotency_key)->toBe(app(SubtitleGenerationService::class)->chunkIdempotencyKey($generation->uuid, $position + 1))
            ->and($jobPayload['generation_uuid'])->toBe($generation->uuid)
            ->and($jobPayload['generation_chunk_index'])->toBe($position + 1)
            ->and($jobPayload['subtitle_processing_method'])->toBe(SubtitleProcessingMethod::OPENAI_WHISPER1);
    }
});

it('normalizes Whisper-1 text, word timing, chunk coordinates, and diagnostics into the shared result contract', function () {
    Storage::fake('local');
    $lesson = generationWhisper1Lesson();
    $generation = app(SubtitleGenerationService::class)->start($lesson, SubtitleProcessingMethod::OPENAI_WHISPER1, hash('sha256', 'video'));
    app(SubtitleGenerationService::class)->registerChunks($generation->uuid, [[
        'audio_path' => $generation->workspace_reference.'/chunk-001.mp3', 'timeline_offset_seconds' => 30.25, 'duration_seconds' => 20,
    ]]);
    $chunk = $generation->fresh()->chunks->firstOrFail();

    $normalized = app(SubtitleChunkResultNormalizer::class)->fromWhisper1([
        'text' => 'Again, again.', 'duration_seconds' => 2, 'request_duration_ms' => 845,
        'words' => [
            ['word' => 'Again,', 'start' => 0.1, 'end' => 0.5],
            ['word' => 'again.', 'start' => 0.05, 'end' => 0.9],
        ],
    ], $chunk);

    expect($normalized)->toBeInstanceOf(NormalizedSubtitleChunkResult::class)
        ->and($normalized->toArray())->toMatchArray([
            'text' => 'Again, again.', 'duration_seconds' => 2.0, 'chunk_index' => 1,
            'timeline_offset_seconds' => 30.25,
        ])
        ->and($normalized->words[0]['text'])->toBe('Again,')
        ->and($normalized->words[1]['text'])->toBe('again.')
        ->and($normalized->diagnostics['invalid_timestamp_count'])->toBe(1)
        ->and($normalized->diagnostics['timestamp_order_violations'])->toHaveCount(1);

    expect(app(SubtitleGenerationService::class)->updateChunk($generation->uuid, 1, [
        'status' => 'succeeded', 'normalized_result' => $normalized->toArray(),
    ]))->toBeTrue()
        ->and($chunk->fresh()->normalized_result['text'])->toBe('Again, again.');
});

it('executes a generation-bound fake Whisper-1 response without creating a per-chunk SRT operation', function () {
    Storage::fake('local');
    Queue::fake();
    Http::fake(['api.openai.com/*' => Http::response([
        'text' => 'Hello there.', 'duration' => 2,
        'words' => [
            ['word' => 'Hello', 'start' => 0.1, 'end' => 0.7],
            ['word' => 'there.', 'start' => 0.8, 'end' => 1.4],
        ],
    ], 200, ['x-request-id' => 'req-fixture'])]);
    $lesson = generationWhisper1Lesson();
    $integration = generationWhisper1Assignment();
    $generationService = app(SubtitleGenerationService::class);
    $generation = $generationService->start($lesson, SubtitleProcessingMethod::OPENAI_WHISPER1, hash('sha256', 'video'));
    $path = $generation->workspace_reference.'/chunk-001.mp3';
    Storage::disk('local')->put($path, 'fixture audio');
    $chunk = $generationService->registerChunks($generation->uuid, [[
        'audio_path' => $path, 'timeline_offset_seconds' => 12.5, 'duration_seconds' => 2,
    ]])[0];
    $key = $generationService->chunkIdempotencyKey($generation->uuid, 1);
    $operation = AiOperationUsage::query()->create([
        'ai_integration_id' => $integration->id, 'service' => 'transcription', 'model' => 'whisper-1',
        'lesson_id' => $lesson->id, 'timeline_offset_seconds' => 12.5, 'status' => 'queued',
        'idempotency_key' => $key, 'request_fingerprint' => hash('sha256', 'fixture request'),
        'result' => ['processing_method' => SubtitleProcessingMethod::OPENAI_WHISPER1,
            'generation_uuid' => $generation->uuid, 'generation_chunk_index' => 1],
    ]);
    $payload = [
        'service' => 'transcription', 'lesson_id' => $lesson->id, 'audio_path' => Storage::disk('local')->path($path),
        'prepared_audio_path' => $path, 'language' => 'en', 'subtitle_processing_method' => SubtitleProcessingMethod::OPENAI_WHISPER1,
        'generation_uuid' => $generation->uuid, 'generation_chunk_index' => 1,
    ];
    $job = new RunAiOperation($operation->id, Crypt::encryptString(json_encode($payload, JSON_THROW_ON_ERROR)));
    $job->handle(app(AiOperationService::class), app(Whisper1CombinedSubtitleService::class), $generationService,
        app(SubtitleChunkResultNormalizer::class));

    $stored = $chunk->fresh();
    expect($stored->status)->toBe('succeeded')
        ->and($stored->ai_operation_usage_id)->toBe($operation->id)
        ->and($stored->normalized_result['text'])->toBe('Hello there.')
        ->and($stored->normalized_result['words'])->toHaveCount(2)
        ->and($stored->normalized_result['timeline_offset_seconds'])->toBe(12.5)
        ->and(AiOperationUsage::query()->where('service', 'whisperx_alignment')->count())->toBe(0)
        ->and(Storage::disk('local')->allFiles($generation->workspace_reference))->not->toContain($generation->workspace_reference.'/1.srt');
    Http::assertSentCount(1);
    Http::assertSent(fn ($request) => str_ends_with($request->url(), '/audio/transcriptions'));
});

it('does not call the provider or publish results from a stale generation job', function () {
    Storage::fake('local');
    Queue::fake();
    Http::fake();
    $lesson = generationWhisper1Lesson();
    $integration = generationWhisper1Assignment();
    $generations = app(SubtitleGenerationService::class);
    $old = $generations->start($lesson, SubtitleProcessingMethod::OPENAI_WHISPER1, hash('sha256', 'video'));
    $chunk = $generations->registerChunks($old->uuid, [[
        'audio_path' => $old->workspace_reference.'/chunk-001.mp3', 'timeline_offset_seconds' => 0, 'duration_seconds' => 10,
    ]])[0];
    $operation = AiOperationUsage::query()->create([
        'ai_integration_id' => $integration->id, 'service' => 'transcription', 'model' => 'whisper-1',
        'lesson_id' => $lesson->id, 'status' => 'queued',
        'idempotency_key' => $generations->chunkIdempotencyKey($old->uuid, 1),
        'request_fingerprint' => hash('sha256', 'stale request'),
        'result' => ['processing_method' => SubtitleProcessingMethod::OPENAI_WHISPER1,
            'generation_uuid' => $old->uuid, 'generation_chunk_index' => 1],
    ]);
    $generations->updateGenerationStatus($old->uuid, 'failed', 'FixtureFailure', 'stale fixture');
    $new = $generations->start($lesson, SubtitleProcessingMethod::OPENAI_WHISPER1, hash('sha256', 'video'));
    $payload = ['service' => 'transcription', 'lesson_id' => $lesson->id,
        'generation_uuid' => $old->uuid, 'generation_chunk_index' => 1];
    (new RunAiOperation($operation->id, Crypt::encryptString(json_encode($payload, JSON_THROW_ON_ERROR))))
        ->handle(app(AiOperationService::class), app(Whisper1CombinedSubtitleService::class), $generations,
            app(SubtitleChunkResultNormalizer::class));

    Http::assertNothingSent();
    expect($chunk->fresh()->status)->toBe('pending')
        ->and($chunk->fresh()->normalized_result)->toBeNull()
        ->and($operation->fresh()->status)->toBe('failed')
        ->and($new->fresh()->uuid)->toBe($lesson->fresh()->active_subtitle_generation_uuid);
});
