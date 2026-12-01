<?php

use App\Models\AiIntegration;
use App\Models\AiOperationUsage;
use App\Models\Category;
use App\Models\Lesson;
use App\Models\SubtitleGeneration;
use App\Models\SubtitleGenerationCue;
use App\Models\SubtitleGenerationEnglishVersion;
use App\Models\SubtitleGenerationFilipinoVersion;
use App\Models\User;
use App\Services\SubtitleCueConflictException;
use App\Services\SubtitleGenerationCueService;
use App\Services\SubtitleGenerationFilipinoWorkflowService;
use App\Services\SubtitleGenerationService;
use App\Services\SubtitleProcessingMethod;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

function filipinoCueFixture(): array
{
    Storage::fake('local');
    $category = Category::query()->create(['name' => 'Fil cue '.str()->uuid(), 'sort_order' => 1, 'is_active' => true]);
    $lesson = Lesson::query()->create(['category_id' => $category->id, 'title' => 'Filipino cue fixture', 'sort_order' => 1]);
    $admin = User::query()->create(['name' => 'Fil cue admin', 'email' => 'filcue-'.str()->uuid().'@example.test', 'password' => 'fixture', 'role' => 'admin']);
    $generation = app(SubtitleGenerationService::class)->start($lesson, SubtitleProcessingMethod::OPENAI_WHISPER1, hash('sha256', 'fil-cue-'.str()->uuid()));
    $generation->update(['status' => 'english_approved', 'expected_timeline_start_seconds' => 0, 'expected_timeline_end_seconds' => 10]);
    $englishSrt = "1\n00:00:01,000 --> 00:00:06,000\nHello beloved world.\n";
    $englishPath = $generation->workspace_reference.'/english-approved/fixture.srt';
    Storage::disk('local')->put($englishPath, $englishSrt);
    $english = SubtitleGenerationEnglishVersion::query()->create(['uuid' => (string) str()->uuid(), 'generation_id' => $generation->id,
        'lesson_id' => $lesson->id, 'version_number' => 1, 'artifact_reference' => $englishPath, 'sha256' => hash('sha256', $englishSrt),
        'approved_by' => $admin->id, 'approved_at' => now()]);
    $integration = AiIntegration::query()->create(['provider' => 'openai', 'label' => 'Local translation fixture',
        'endpoint' => 'https://api.openai.com/v1', 'credentials' => [], 'is_enabled' => true]);
    $filipinoText = 'Mahal na mundo. Ikinagagalak kita.';
    $sourceFilSrt = "1\n00:00:01,000 --> 00:00:06,000\n{$filipinoText}\n";
    $filipinoPath = $generation->workspace_reference.'/filipino-drafts/fixture-translation.srt';
    Storage::disk('local')->put($filipinoPath, $sourceFilSrt);
    $operation = AiOperationUsage::query()->create(['ai_integration_id' => $integration->id, 'service' => 'translation', 'model' => 'fixture',
        'lesson_id' => $lesson->id, 'status' => 'succeeded', 'idempotency_key' => 'fil-cue-'.str()->uuid(),
        'request_fingerprint' => hash('sha256', $filipinoText), 'result' => [
            'target_language' => 'fil', 'generation_uuid' => $generation->uuid, 'source_english_version_uuid' => $english->uuid,
            'source_english_version_id' => $english->id, 'translated_cues' => [['index' => 1, 'text' => $filipinoText]],
            'subtitle_draft' => ['text' => $filipinoText, 'srt_path' => $filipinoPath, 'srt_sha256' => hash('sha256', $sourceFilSrt)],
        ]]);
    return [$lesson, $generation->fresh(), $admin, $english, $operation, $filipinoText];
}

it('segments Filipino text independently with unset timing, saves millisecond revisions, aggregates and approves the exact source', function () {
    [$lesson, $generation, $admin, $english, $operation, $text] = filipinoCueFixture();
    $service = app(SubtitleGenerationCueService::class);
    $result = $service->initializeFilipino($lesson, $generation->uuid, $operation->id);
    expect($result['language'])->toBe('fil')->and($result['cues'])->toHaveCount(2)
        ->and($result['cues'][0]['text'])->toBe('Mahal na mundo.')
        ->and($result['cues'][1]['text'])->toBe('Ikinagagalak kita.')
        ->and($result['cues'][0]['start_ms'])->toBeNull()
        ->and($result['cues'][0]['end_ms'])->toBeNull()
        ->and($result['cues'][0]['source_english_version_uuid'])->toBe($english->uuid)
        ->and($result['cues'][0]['source_translation_operation_id'])->toBe($operation->id)
        ->and($result['cues'][0]['validation_status'])->toBe('needs_review');
    expect(SubtitleGenerationCue::query()->where('generation_id', $generation->id)->where('language', 'en')->count())->toBe(0);
    expect(fn () => app(SubtitleGenerationFilipinoWorkflowService::class)->approve($lesson, $generation->uuid, $operation->id, $admin->id))
        ->toThrow(RuntimeException::class);

    $firstId = $result['cues'][0]['id'];
    $secondId = $result['cues'][1]['id'];
    $service->correctTiming($lesson, $generation->uuid, $firstId, 'fil', 1000, 2500, 0, $admin->id);
    $service->correctTiming($lesson, $generation->uuid, $secondId, 'fil', 2700, 4600, 0, $admin->id);
    expect(fn () => $service->correctTiming($lesson, $generation->uuid, $firstId, 'fil', 1050, 2500, 0, $admin->id))
        ->toThrow(SubtitleCueConflictException::class);
    $aggregate = $service->aggregateFilipino($lesson, $generation->uuid, $operation->id);
    expect($aggregate['status'])->toBe('ready_for_review')
        ->and($aggregate['srt_text'])->toContain('00:00:01,000 --> 00:00:02,500', 'Mahal na mundo.')
        ->and($aggregate['srt_text'])->toContain('00:00:02,700 --> 00:00:04,600', 'Ikinagagalak kita.');

    $workflow = app(SubtitleGenerationFilipinoWorkflowService::class);
    $version = $workflow->approve($lesson, $generation->uuid, $operation->id, $admin->id);
    expect($version['source_english_version_uuid'])->toBe($english->uuid)
        ->and(SubtitleGenerationFilipinoVersion::query()->count())->toBe(1)
        ->and(Storage::disk('local')->get($version['path']))->toBe($aggregate['srt_text']);

    $before = Storage::disk('local')->get($version['path']);
    $service->correctTiming($lesson, $generation->uuid, $firstId, 'fil', 1100, 2500, 1, $admin->id);
    expect(Storage::disk('local')->get($version['path']))->toBe($before)
        ->and($operation->fresh()->result['subtitle_cue_aggregation'] ?? null)->toBeNull();
});

it('enforces the 50 character-per-second maximum when correcting Filipino cue timing', function () {
    [$lesson, $generation, $admin, $english, $operation] = filipinoCueFixture();
    config(['subtitle_cues.rules.max_reading_cps' => 50]);
    $service = app(SubtitleGenerationCueService::class);
    $cueData = $service->initializeFilipino($lesson, $generation->uuid, $operation->id)['cues'][0];
    $cue = SubtitleGenerationCue::query()->where('uuid', $cueData['id'])->firstOrFail();
    $cue->update(['text' => 'ABC']);

    expect(fn () => $service->correctTiming($lesson, $generation->uuid, $cue->uuid, 'fil', 1000, 1050, 0, $admin->id))
        ->toThrow(RuntimeException::class, 'This cue exceeds the maximum reading speed.');
    $cue->update(['text' => 'AB']);
    expect($service->correctTiming($lesson, $generation->uuid, $cue->uuid, 'fil', 1000, 1050, 0, $admin->id)['revision'])->toBe(1);
});

it('rejects stale English sources and keeps Filipino cue identity isolated to its translation operation', function () {
    [$lesson, $generation, $admin, $english, $operation] = filipinoCueFixture();
    $service = app(SubtitleGenerationCueService::class);
    $first = $service->initializeFilipino($lesson, $generation->uuid, $operation->id);
    $retry = $service->initializeFilipino($lesson, $generation->uuid, $operation->id);
    expect($retry['cues'][0]['id'])->toBe($first['cues'][0]['id'])
        ->and(SubtitleGenerationCue::query()->where('language', 'fil')->where('source_translation_operation_id', $operation->id)->count())->toBe(2);
    $nextSrt = "1\n00:00:01,000 --> 00:00:06,000\nHello renewed world.\n";
    $path = $generation->workspace_reference.'/english-approved/fixture-v2.srt';
    Storage::disk('local')->put($path, $nextSrt);
    SubtitleGenerationEnglishVersion::query()->create(['uuid' => (string) str()->uuid(), 'generation_id' => $generation->id,
        'lesson_id' => $lesson->id, 'version_number' => 2, 'artifact_reference' => $path, 'sha256' => hash('sha256', $nextSrt),
        'approved_by' => $admin->id, 'approved_at' => now()->addSecond()]);
    expect(fn () => $service->show($lesson, $generation->uuid, 'fil', $operation->id))->toThrow(RuntimeException::class);
    expect(fn () => $service->aggregateFilipino($lesson, $generation->uuid, $operation->id))->toThrow(RuntimeException::class);
});

it('isolates Filipino timing conflicts and history by translation cue set', function () {
    [$lesson, $generation, $admin, $english, $operation, $text] = filipinoCueFixture();
    $secondPath = $generation->workspace_reference.'/filipino-drafts/second-translation.srt';
    $secondSrt = "1\n00:00:01,000 --> 00:00:06,000\n{$text}\n";
    Storage::disk('local')->put($secondPath, $secondSrt);
    $secondOperation = AiOperationUsage::query()->create([
        'ai_integration_id' => $operation->ai_integration_id,
        'service' => 'translation', 'model' => 'fixture', 'lesson_id' => $lesson->id, 'status' => 'succeeded',
        'idempotency_key' => 'fil-cue-second-'.str()->uuid(), 'request_fingerprint' => hash('sha256', 'second-'.$text),
        'result' => ['target_language' => 'fil', 'generation_uuid' => $generation->uuid,
            'source_english_version_uuid' => $english->uuid, 'source_english_version_id' => $english->id,
            'translated_cues' => [['index' => 1, 'text' => $text]],
            'subtitle_draft' => ['text' => $text, 'srt_path' => $secondPath, 'srt_sha256' => hash('sha256', $secondSrt)]],
    ]);

    $service = app(SubtitleGenerationCueService::class);
    $firstSet = $service->initializeFilipino($lesson, $generation->uuid, $operation->id)['cues'];
    $secondSet = $service->initializeFilipino($lesson, $generation->uuid, $secondOperation->id)['cues'];
    expect($firstSet)->toHaveCount(2)->and($secondSet)->toHaveCount(2)
        ->and($firstSet[0]['cue_set_uuid'])->not->toBe($secondSet[0]['cue_set_uuid'])
        ->and($firstSet[0]['source_translation_operation_id'])->toBe($operation->id)
        ->and($secondSet[0]['source_translation_operation_id'])->toBe($secondOperation->id)
        ->and($firstSet[0]['source_english_version_uuid'])->toBe($english->uuid)
        ->and($secondSet[0]['source_english_version_uuid'])->toBe($english->uuid);

    // The second translation's cue 2 overlaps in time with cue 1 in the first set.
    $service->correctTiming($lesson, $generation->uuid, $secondSet[1]['id'], 'fil', 1100, 2600, 0, $admin->id);
    $secondSetBefore = SubtitleGenerationCue::query()->where('generation_id', $generation->id)
        ->where('source_translation_operation_id', $secondOperation->id)->orderBy('cue_order')->get()
        ->map(fn (SubtitleGenerationCue $cue): array => [$cue->uuid, $cue->start_ms, $cue->end_ms, $cue->corrections()->count()])->all();

    $firstCorrection = $service->correctTiming($lesson, $generation->uuid, $firstSet[0]['id'], 'fil', 1000, 2500, 0, $admin->id);
    expect($firstCorrection['revision'])->toBe(1);
    expect(fn () => $service->correctTiming($lesson, $generation->uuid, $firstSet[1]['id'], 'fil', 2400, 4300, 0, $admin->id))
        ->toThrow(RuntimeException::class, 'overlaps or crosses');
    expect(fn () => $service->correctTiming($lesson, $generation->uuid, $firstSet[0]['id'], 'fil', 1050, 2550, 0, $admin->id))
        ->toThrow(SubtitleCueConflictException::class);

    $secondSetAfter = SubtitleGenerationCue::query()->where('generation_id', $generation->id)
        ->where('source_translation_operation_id', $secondOperation->id)->orderBy('cue_order')->get()
        ->map(fn (SubtitleGenerationCue $cue): array => [$cue->uuid, $cue->start_ms, $cue->end_ms, $cue->corrections()->count()])->all();
    expect($secondSetAfter)->toBe($secondSetBefore)
        ->and($service->history($lesson, $generation->uuid, $secondSet[1]['id'], 'fil')['history'])->toHaveCount(1)
        ->and($service->history($lesson, $generation->uuid, $firstSet[0]['id'], 'fil')['history'])->toHaveCount(1);
});
