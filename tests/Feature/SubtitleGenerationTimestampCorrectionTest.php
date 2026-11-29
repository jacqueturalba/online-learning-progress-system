<?php

use App\Models\Category;
use App\Models\AiOperationUsage;
use App\Models\Lesson;
use App\Models\SubtitleGeneration;
use App\Models\User;
use App\Services\SubtitleGenerationAggregator;
use App\Services\SubtitleGenerationEnglishApprovalService;
use App\Services\SubtitleGenerationService;
use App\Services\SubtitleGenerationTimestampCorrectionService;
use App\Services\SubtitleProcessingMethod;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

function phase7GenerationWithInvalidWords(array $words): array
{
    Storage::fake('local');
    $category = Category::query()->create(['name' => 'Phase 7 '.str()->uuid(), 'sort_order' => 1, 'is_active' => true]);
    $lesson = Lesson::query()->create(['category_id' => $category->id, 'title' => 'Timestamp correction fixture', 'sort_order' => 1]);
    $admin = User::query()->create(['name' => 'Timestamp admin', 'email' => 'phase7-'.str()->uuid().'@example.test',
        'password' => 'not-a-real-password', 'role' => 'admin', 'email_verified_at' => now()]);
    $generations = app(SubtitleGenerationService::class);
    $generation = $generations->start($lesson, SubtitleProcessingMethod::OPENAI_WHISPER1, hash('sha256', 'phase7-video'));
    $generations->registerChunks($generation->uuid, [[
        'audio_path' => $generation->workspace_reference.'/chunk-001.mp3', 'timeline_offset_seconds' => 0, 'duration_seconds' => 10,
    ]]);
    $rawResponse = ['text' => implode(' ', array_column($words, 'text')), 'words' => array_map(
        fn (array $word): array => ['word' => $word['text'], 'start' => $word['start'] ?? null, 'end' => $word['end'] ?? null], $words)];
    $operation = AiOperationUsage::query()->create([
        'service' => 'transcription', 'model' => 'whisper-1', 'lesson_id' => $lesson->id, 'status' => 'succeeded',
        'idempotency_key' => $generations->chunkIdempotencyKey($generation->uuid, 1),
        'request_fingerprint' => hash('sha256', $generation->uuid), 'result' => ['raw_response' => $rawResponse],
    ]);
    $generations->updateChunk($generation->uuid, 1, ['status' => 'succeeded', 'ai_operation_usage_id' => $operation->id, 'normalized_result' => [
        'text' => implode(' ', array_column($words, 'text')), 'duration_seconds' => 10.0, 'chunk_index' => 1,
        'timeline_offset_seconds' => 0.0, 'diagnostics' => ['invalid_timestamp_count' => 1, 'timestamp_order_violations' => []],
        'words' => $words,
    ]]);
    return [$lesson, $generation->fresh(), $admin, $rawResponse];
}

function phase7ZeroAndMissingWords(): array
{
    return [
        ['text' => 'Zero,', 'start' => 2.0, 'end' => 2.0, 'status' => 'invalid_timestamp', 'source_word_index' => 0],
        ['text' => 'Missing.', 'start' => null, 'end' => null, 'status' => 'invalid_timestamp', 'source_word_index' => 1],
    ];
}

it('allows zero duration and missing timestamps to be corrected without changing the original normalized result', function () {
    [$lesson, $generation, $admin, $rawResponse] = phase7GenerationWithInvalidWords(phase7ZeroAndMissingWords());
    $chunk = $generation->chunks()->first();
    $original = $chunk->normalized_result;
    $originalRaw = $chunk->aiOperation->result['raw_response'];
    $aggregator = app(SubtitleGenerationAggregator::class);
    $corrections = app(SubtitleGenerationTimestampCorrectionService::class);

    expect($aggregator->coordinate($generation->uuid))->toBe('needs_timestamp_review')
        ->and($generation->fresh()->status)->toBe('needs_timestamp_review')
        ->and(app(SubtitleGenerationService::class)->updateGenerationStatus($generation->uuid, 'transcribing'))->toBeFalse()
        ->and($generation->fresh()->status)->toBe('needs_timestamp_review');
    expect(fn () => $corrections->save($lesson, $generation->uuid, 1, 0, 1, 2.0, 2.3, $admin->id))
        ->not->toThrow(RuntimeException::class);
    $corrections->save($lesson, $generation->uuid, 1, 1, 2, 2.4, 2.8, $admin->id);

    expect($chunk->fresh()->normalized_result)->toBe($original)
        ->and($chunk->fresh()->aiOperation->result['raw_response'])->toBe($originalRaw)
        ->and($chunk->fresh()->timestampCorrections()->count())->toBe(2)
        ->and($aggregator->coordinate($generation->uuid))->toBe('ready')
        ->and($generation->fresh()->status)->toBe('ready_for_review')
        ->and(Storage::disk('local')->get($generation->fresh()->aggregate_srt_reference))->toContain('Zero, Missing.');
});

it('rejects nonfinite, reversed, negative, out-of-duration, and stale word-position corrections', function () {
    [$lesson, $generation, $admin] = phase7GenerationWithInvalidWords(phase7ZeroAndMissingWords());
    app(SubtitleGenerationAggregator::class)->coordinate($generation->uuid);
    $corrections = app(SubtitleGenerationTimestampCorrectionService::class);

    foreach ([[NAN, 1], [2, 1], [-1, 1], [9.9, 10.1], [2, 3, 9]] as $values) {
        $position = $values[2] ?? 1;
        expect(fn () => $corrections->save($lesson, $generation->uuid, 1, 0, $position, $values[0], $values[1], $admin->id))
            ->toThrow(RuntimeException::class);
    }
});

it('keeps unresolved words blocking and lists exact problems and saved correction state', function () {
    [$lesson, $generation, $admin] = phase7GenerationWithInvalidWords(phase7ZeroAndMissingWords());
    $aggregator = app(SubtitleGenerationAggregator::class);
    $aggregator->coordinate($generation->uuid);
    $corrections = app(SubtitleGenerationTimestampCorrectionService::class);
    $corrections->save($lesson, $generation->uuid, 1, 0, 1, 2.0, 2.3, $admin->id);

    $review = $corrections->review($lesson, $generation->uuid);
    expect($review['unresolved_count'])->toBe(1)
        ->and(collect($review['issues'])->firstWhere('source_word_index', 0)['corrected'])->toBeTrue()
        ->and(collect($review['issues'])->firstWhere('source_word_index', 1)['problem_code'])->toBe('timestamp_missing_or_nonnumeric')
        ->and($aggregator->coordinate($generation->uuid))->toBe('needs_timestamp_review');
});

it('rejects stale generations and keeps corrections isolated to their generation', function () {
    [$lesson, $old, $admin] = phase7GenerationWithInvalidWords(phase7ZeroAndMissingWords());
    app(SubtitleGenerationAggregator::class)->coordinate($old->uuid);
    app(SubtitleGenerationTimestampCorrectionService::class)->save($lesson, $old->uuid, 1, 0, 1, 2, 2.3, $admin->id);
    $new = app(SubtitleGenerationService::class)->start($lesson, SubtitleProcessingMethod::OPENAI_WHISPER1, hash('sha256', 'phase7-video-2'));
    $generationService = app(SubtitleGenerationService::class);
    $generationService->registerChunks($new->uuid, [[
        'audio_path' => $new->workspace_reference.'/chunk-001.mp3', 'timeline_offset_seconds' => 0, 'duration_seconds' => 10,
    ]]);
    $generationService->updateChunk($new->uuid, 1, ['status' => 'succeeded', 'normalized_result' => [
        'text' => 'Separate.', 'duration_seconds' => 10.0, 'chunk_index' => 1, 'timeline_offset_seconds' => 0.0,
        'diagnostics' => ['invalid_timestamp_count' => 0],
        'words' => [['text' => 'Separate.', 'start' => 3, 'end' => 3.5, 'status' => 'timed', 'source_word_index' => 0]],
    ]]);

    expect(fn () => app(SubtitleGenerationTimestampCorrectionService::class)->save($lesson, $old->uuid, 1, 1, 2, 2.5, 2.9, $admin->id))
        ->toThrow(RuntimeException::class);
    expect(app(SubtitleGenerationTimestampCorrectionService::class)->effectiveResult($new->chunks()->first() ?? new \App\Models\SubtitleGenerationChunk()))
        ->toMatchArray(['words' => [['text' => 'Separate.', 'start' => 3, 'end' => 3.5, 'status' => 'timed', 'source_word_index' => 0]]]);
});

it('invalidates and republishes a corrected aggregate without deleting the previous private artifact', function () {
    [$lesson, $generation, $admin] = phase7GenerationWithInvalidWords([[
        'text' => 'Word.', 'start' => 1.0, 'end' => 1.0, 'status' => 'invalid_timestamp', 'source_word_index' => 0,
    ]]);
    $aggregator = app(SubtitleGenerationAggregator::class);
    expect($aggregator->coordinate($generation->uuid))->toBe('needs_timestamp_review');
    app(SubtitleGenerationTimestampCorrectionService::class)->save($lesson, $generation->uuid, 1, 0, 1, 1.0, 1.2, $admin->id);
    expect($aggregator->coordinate($generation->uuid))->toBe('ready');
    $oldPath = $generation->fresh()->aggregate_srt_reference;

    $revision = (int) $generation->fresh()->timestampCorrections()->firstOrFail()->revision;
    app(SubtitleGenerationTimestampCorrectionService::class)->save($lesson, $generation->uuid, 1, 0, 1, 1.4, 1.8, $admin->id, $revision);
    expect($generation->fresh()->status)->toBe('needs_timestamp_review')
        ->and($generation->fresh()->aggregate_srt_reference)->toBeNull()
        ->and(Storage::disk('local')->exists($oldPath))->toBeTrue()
        ->and($aggregator->coordinate($generation->uuid))->toBe('ready')
        ->and($generation->fresh()->aggregate_srt_reference)->not->toBe($oldPath)
        ->and(app(SubtitleGenerationEnglishApprovalService::class)->review($lesson, $generation->uuid)['srt_text'])
            ->toContain('00:00:01,400 --> 00:00:01,800');
});

it('rejects timestamp corrections after English approval', function () {
    [$lesson, $generation, $admin] = phase7GenerationWithInvalidWords([[
        'text' => 'Word.', 'start' => 1.0, 'end' => 1.2, 'status' => 'timed', 'source_word_index' => 0,
    ]]);
    app(SubtitleGenerationService::class)->updateChunk($generation->uuid, 1, ['status' => 'succeeded', 'normalized_result' => [
        'text' => 'Word.', 'duration_seconds' => 10.0, 'chunk_index' => 1, 'timeline_offset_seconds' => 0.0,
        'diagnostics' => ['invalid_timestamp_count' => 0, 'timestamp_order_violations' => []],
        'words' => [['text' => 'Word.', 'start' => 1.0, 'end' => 1.2, 'status' => 'timed', 'source_word_index' => 0]],
    ]]);
    app(SubtitleGenerationAggregator::class)->coordinate($generation->uuid);
    app(SubtitleGenerationEnglishApprovalService::class)->approve($lesson, $generation->uuid, $admin->id, null,
        "1\n00:00:01,000 --> 00:00:01,200\nWord.\n");

    expect(fn () => app(SubtitleGenerationTimestampCorrectionService::class)->save($lesson, $generation->uuid, 1, 0, 1, 1.3, 1.5, $admin->id))
        ->toThrow(RuntimeException::class);
});

it('treats duplicate correction submissions as idempotent and enforces one row per word', function () {
    [$lesson, $generation, $admin] = phase7GenerationWithInvalidWords(phase7ZeroAndMissingWords());
    app(SubtitleGenerationAggregator::class)->coordinate($generation->uuid);
    $corrections = app(SubtitleGenerationTimestampCorrectionService::class);
    $first = $corrections->save($lesson, $generation->uuid, 1, 0, 1, 2.0, 2.3, $admin->id);
    $second = $corrections->save($lesson, $generation->uuid, 1, 0, 1, 2.0, 2.3, $admin->id);

    expect($first['changed'])->toBeTrue()->and($first['revision'])->toBe(1)
        ->and($second['changed'])->toBeFalse()->and($second['revision'])->toBe(1)
        ->and($generation->fresh()->timestampCorrections()->count())->toBe(1);
});

it('serves timestamp review and guarded correction endpoints to an administrator', function () {
    [$lesson, $generation, $admin] = phase7GenerationWithInvalidWords(phase7ZeroAndMissingWords());
    expect(app(SubtitleGenerationAggregator::class)->coordinate($generation->uuid))->toBe('needs_timestamp_review');
    $base = '/api/admin/lessons/'.$lesson->id.'/subtitle-generations/'.$generation->uuid;

    $this->actingAs($admin)->get($base.'/timestamp-review')
        ->assertOk()->assertJsonPath('unresolved_count', 2)->assertJsonPath('issues.0.problem_code', 'zero_duration');
    $this->actingAs($admin)->put($base.'/chunks/1/words/0/timestamp-correction', [
        'word_position' => 1, 'start_seconds' => 2.1, 'end_seconds' => 2.4,
        'expected_revision' => null,
    ])->assertOk()->assertJsonPath('changed', true)->assertJsonPath('revision', 1);
    $this->actingAs($admin)->put($base.'/chunks/1/words/0/timestamp-correction', [
        'word_position' => 1, 'start_seconds' => 2.2, 'end_seconds' => 2.5, 'expected_revision' => 1,
    ])->assertOk()->assertJsonPath('changed', true)->assertJsonPath('revision', 2);
    $this->actingAs($admin)->put($base.'/chunks/1/words/0/timestamp-correction', [
        'word_position' => 1, 'start_seconds' => 2.3, 'end_seconds' => 2.6, 'expected_revision' => 1,
    ])->assertStatus(409)->assertJsonPath('current_revision', 2);
    $this->actingAs($admin)->put($base.'/chunks/1/words/0/timestamp-correction', [
        'word_position' => 1, 'start_seconds' => 2.2, 'end_seconds' => 2.5, 'expected_revision' => 1,
    ])->assertOk()->assertJsonPath('changed', false)->assertJsonPath('revision', 2);
    $this->actingAs($admin)->post($base.'/aggregate', [])
        ->assertOk()->assertJsonPath('status', 'needs_timestamp_review');
});
