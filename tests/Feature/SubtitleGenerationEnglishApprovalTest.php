<?php

use App\Models\AiOperationUsage;
use App\Models\Category;
use App\Models\Lesson;
use App\Models\SubtitleGeneration;
use App\Models\SubtitleGenerationEnglishVersion;
use App\Models\User;
use App\Services\ApprovedSubtitleService;
use App\Services\SubtitleGenerationAggregator;
use App\Services\SubtitleGenerationService;
use App\Services\SubtitleProcessingMethod;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

function phase4ReadyGeneration(): array
{
    Storage::fake('local');
    $category = Category::query()->create(['name' => 'Phase 4 '.str()->uuid(), 'sort_order' => 1, 'is_active' => true]);
    $lesson = Lesson::query()->create(['category_id' => $category->id, 'title' => 'English approval fixture', 'sort_order' => 1]);
    $generations = app(SubtitleGenerationService::class);
    $generation = $generations->start($lesson, SubtitleProcessingMethod::OPENAI_WHISPER1, hash('sha256', 'phase4-video'));
    $generations->registerChunks($generation->uuid, [[
        'audio_path' => $generation->workspace_reference.'/chunk-001.mp3', 'timeline_offset_seconds' => 0, 'duration_seconds' => 10,
    ]]);
    $generations->updateChunk($generation->uuid, 1, ['status' => 'succeeded', 'normalized_result' => [
        'text' => 'Hello, world.', 'duration_seconds' => 10.0, 'chunk_index' => 1, 'timeline_offset_seconds' => 0.0,
        'diagnostics' => ['invalid_timestamp_count' => 0, 'timestamp_order_violations' => []],
        'words' => [
            ['text' => 'Hello,', 'start' => 1.0, 'end' => 1.4, 'status' => 'timed', 'source_word_index' => 0],
            ['text' => 'world.', 'start' => 3.5, 'end' => 4.0, 'status' => 'timed', 'source_word_index' => 1],
        ],
    ]]);
    expect(app(SubtitleGenerationAggregator::class)->coordinate($generation->uuid))->toBe('ready');
    return [$lesson, $generation->fresh()];
}

function phase4Admin(): User
{
    return User::query()->create(['name' => 'Phase 4 admin', 'email' => 'phase4-'.str()->uuid().'@example.test',
        'password' => 'not-a-real-password', 'role' => 'admin', 'email_verified_at' => now()]);
}

function phase4Baseline(): string
{
    return "1\n00:00:01,000 --> 00:00:01,400\nHello,\n\n2\n00:00:03,500 --> 00:00:04,000\nworld.\n";
}

it('reviews only the active ready generation and approves text edits that preserve cue identity and timing', function () {
    [$lesson, $generation] = phase4ReadyGeneration();
    $admin = phase4Admin();
    $url = '/api/admin/lessons/'.$lesson->id.'/subtitle-generations/'.$generation->uuid;

    $this->actingAs($admin)->getJson($url.'/review')->assertOk()
        ->assertJsonPath('generation_uuid', $generation->uuid)
        ->assertJsonPath('cue_count', 2)
        ->assertJsonPath('srt_text', phase4Baseline());
    $edited = "1\n00:00:01,000 --> 00:00:01,400\nHello there,\n\n2\n00:00:03,500 --> 00:00:04,000\nworld!\n";
    $this->postJson($url.'/approve', ['srt_text' => $edited])->assertCreated()
        ->assertJsonPath('generation_uuid', $generation->uuid)->assertJsonPath('version_number', 1);

    $version = SubtitleGenerationEnglishVersion::query()->firstOrFail();
    expect($generation->fresh()->status)->toBe('english_approved')
        ->and((int) $version->generation_id)->toBe((int) $generation->id)
        ->and((int) $version->lesson_id)->toBe((int) $lesson->id)
        ->and(Storage::disk('local')->get($version->artifact_reference))->toBe(rtrim($edited, "\r\n"))
        ->and(app(ApprovedSubtitleService::class)->currentApprovedVersionForLesson($lesson, 'en')['version']['version_id'])->toBe($version->uuid);
});

it('rejects review and approval for incomplete, failed, and superseded generations', function () {
    [$lesson, $incomplete] = phase4ReadyGeneration();
    $incomplete->update(['status' => 'transcribing']);
    $admin = phase4Admin();
    $base = '/api/admin/lessons/'.$lesson->id.'/subtitle-generations/';
    $this->actingAs($admin)->getJson($base.$incomplete->uuid.'/review')->assertUnprocessable();
    $this->postJson($base.$incomplete->uuid.'/approve', ['srt_text' => phase4Baseline()])->assertUnprocessable();

    [$failedLesson, $failed] = phase4ReadyGeneration();
    $failed->update(['status' => 'failed']);
    $this->getJson('/api/admin/lessons/'.$failedLesson->id.'/subtitle-generations/'.$failed->uuid.'/review')->assertUnprocessable();

    [$staleLesson, $stale] = phase4ReadyGeneration();
    app(SubtitleGenerationService::class)->start($staleLesson, SubtitleProcessingMethod::OPENAI_WHISPER1, hash('sha256', 'newer-video'));
    $this->postJson('/api/admin/lessons/'.$staleLesson->id.'/subtitle-generations/'.$stale->uuid.'/approve', ['srt_text' => phase4Baseline()])->assertUnprocessable();
    expect($stale->fresh()->status)->toBe('superseded');
});

it('preserves a private edited draft and returns it only while the same generation remains reviewable', function () {
    [$lesson, $generation] = phase4ReadyGeneration();
    $admin = phase4Admin();
    $url = '/api/admin/lessons/'.$lesson->id.'/subtitle-generations/'.$generation->uuid;
    $edited = str_replace('Hello,', 'Hello again,', phase4Baseline());
    $this->actingAs($admin)->putJson($url.'/draft', ['srt_text' => $edited])->assertOk();
    $this->getJson($url.'/review')->assertOk()->assertJsonPath('draft_srt_text', rtrim($edited, "\r\n"));
    $generation->fresh()->update(['status' => 'superseded']);
    $this->getJson($url.'/review')->assertUnprocessable();
});

it('rejects changed indexes, timestamps, cue order, cue count, empty text, and malformed SRT on direct approval', function (string $candidate) {
    [$lesson, $generation] = phase4ReadyGeneration();
    $this->actingAs(phase4Admin())->postJson('/api/admin/lessons/'.$lesson->id.'/subtitle-generations/'.$generation->uuid.'/approve', ['srt_text' => $candidate])
        ->assertUnprocessable()->assertJsonValidationErrors('subtitle');
    expect($generation->fresh()->status)->toBe('ready_for_review')
        ->and(SubtitleGenerationEnglishVersion::query()->where('generation_id', $generation->id)->exists())->toBeFalse();
})->with([
    'changed cue index' => ["9\n00:00:01,000 --> 00:00:01,400\nHello,\n\n2\n00:00:03,500 --> 00:00:04,000\nworld.\n"],
    'changed timestamp' => ["1\n00:00:01,001 --> 00:00:01,400\nHello,\n\n2\n00:00:03,500 --> 00:00:04,000\nworld.\n"],
    'reordered cues' => ["2\n00:00:03,500 --> 00:00:04,000\nworld.\n\n1\n00:00:01,000 --> 00:00:01,400\nHello,\n"],
    'missing cue' => ["1\n00:00:01,000 --> 00:00:01,400\nHello,\n"],
    'additional cue' => ["1\n00:00:01,000 --> 00:00:01,400\nHello,\n\n2\n00:00:03,500 --> 00:00:04,000\nworld.\n\n3\n00:00:05,000 --> 00:00:05,200\nextra\n"],
    'empty cue text' => ["1\n00:00:01,000 --> 00:00:01,400\n\n2\n00:00:03,500 --> 00:00:04,000\nworld.\n"],
    'malformed SRT' => ['not an SRT'],
]);

it('applies the same timing validation to uploaded SRTs and the legacy direct English approval route', function () {
    [$lesson, $generation] = phase4ReadyGeneration();
    $admin = phase4Admin();
    $url = '/api/admin/lessons/'.$lesson->id.'/subtitle-generations/'.$generation->uuid.'/approve';
    $changedTiming = str_replace('00:00:01,000', '00:00:01,100', phase4Baseline());
    $this->actingAs($admin)->withHeader('Accept', 'application/json')->post($url, ['srt_file' => UploadedFile::fake()->createWithContent('edited.srt', $changedTiming)])
        ->assertUnprocessable();
    $approved = $this->withHeader('Accept', 'application/json')->post($url, ['srt_file' => UploadedFile::fake()->createWithContent('edited.srt', str_replace('Hello,', 'Hello!', phase4Baseline()))])
        ->assertCreated();
    expect($approved->json('version_id'))->not->toBeNull();

    $baseline = phase4Baseline();
    $baselinePath = 'whisperx-alignments/'.$lesson->id.'/legacy-source.srt';
    Storage::disk('local')->put($baselinePath, $baseline);
    $operation = AiOperationUsage::query()->create([
        'service' => 'whisperx_alignment', 'model' => 'fixture', 'lesson_id' => $lesson->id,
        'status' => 'succeeded', 'idempotency_key' => 'phase4-legacy-'.str()->uuid(),
        'request_fingerprint' => hash('sha256', $baseline), 'result' => ['outputs' => ['srt' => $baselinePath]],
    ]);
    $this->postJson('/api/admin/lessons/'.$lesson->id.'/subtitles/'.$operation->id.'/en/approve', [
        'srt_text' => str_replace('00:00:03,500', '00:00:03,600', $baseline),
    ])->assertUnprocessable()->assertJsonValidationErrors('subtitle');
});

it('makes duplicate approvals idempotent and preserves prior versions when revised text is approved', function () {
    [$lesson, $generation] = phase4ReadyGeneration();
    $url = '/api/admin/lessons/'.$lesson->id.'/subtitle-generations/'.$generation->uuid.'/approve';
    $admin = phase4Admin();
    $edited = str_replace('world.', 'world!', phase4Baseline());
    $first = $this->actingAs($admin)->postJson($url, ['srt_text' => $edited])->assertCreated()->json('version_id');
    $second = $this->postJson($url, ['srt_text' => $edited])->assertCreated()->json('version_id');
    $revision = $this->postJson($url, ['srt_text' => str_replace('world!', 'earth!', $edited)])
        ->assertCreated()->assertJsonPath('version_number', 2)->json('version_id');

    expect($second)->toBe($first)
        ->and($revision)->not->toBe($first)
        ->and(SubtitleGenerationEnglishVersion::query()->where('generation_id', $generation->id)->count())->toBe(2);
});

it('keeps approved versions downloadable after a newer generation starts', function () {
    [$lesson, $generation] = phase4ReadyGeneration();
    $approved = $this->actingAs(phase4Admin())->postJson('/api/admin/lessons/'.$lesson->id.'/subtitle-generations/'.$generation->uuid.'/approve', [
        'srt_text' => phase4Baseline(),
    ])->assertCreated();
    app(SubtitleGenerationService::class)->start($lesson, SubtitleProcessingMethod::OPENAI_WHISPER1, hash('sha256', 'next-generation'), true);

    $this->get($approved->json('download_url'))->assertOk()->assertSee('Hello,');
    expect($generation->fresh()->status)->toBe('english_approved');
});
