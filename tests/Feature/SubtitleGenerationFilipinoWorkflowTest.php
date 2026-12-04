<?php

use App\Models\AiIntegration;
use App\Models\AiOperationUsage;
use App\Models\AiServiceAssignment;
use App\Models\Category;
use App\Models\Lesson;
use App\Models\SubtitleGeneration;
use App\Models\SubtitleGenerationEnglishVersion;
use App\Models\SubtitleGenerationFilipinoVersion;
use App\Models\User;
use App\Services\AiOperationService;
use App\Services\ApprovedSubtitleService;
use App\Services\SubtitleGenerationFilipinoWorkflowService;
use App\Services\SubtitleGenerationService;
use App\Services\SubtitleProcessingMethod;
use App\Support\AiProvider;
use App\Support\AiProviderRegistry;
use App\Support\SubtitleCueTranslationProvider;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

final class Phase5FixtureTranslationProvider implements AiProvider, SubtitleCueTranslationProvider
{
    public int $requests = 0;
    public array $receivedCues = [];
    public function key(): string { return 'openai'; }
    public function capabilities(): array { return ['translation']; }
    public function credentialFields(): array { return []; }
    public function supportedModels(string $service): array { return ['fixture']; }
    public function testConnection(array $configuration, array $credentials): array { return ['ok' => true]; }
    public function transcribe(array $configuration, array $input): array { throw new RuntimeException('Not used.'); }
    public function translate(array $configuration, array $input): array { throw new RuntimeException('Not used.'); }
    public function translateSubtitleCues(array $configuration, array $input): array
    {
        $this->requests++;
        $this->receivedCues = $input['cues'];
        return ['cues' => array_map(fn ($cue) => ['index' => $cue['index'], 'text' => 'Filipino '.$cue['text']], $input['cues'])];
    }
}

function phase5Fixture(): array
{
    Storage::fake('local');
    $category = Category::query()->create(['name' => 'Phase 5 '.str()->uuid(), 'sort_order' => 1, 'is_active' => true]);
    $lesson = Lesson::query()->create(['category_id' => $category->id, 'title' => 'Filipino generation fixture', 'sort_order' => 1]);
    $generation = app(SubtitleGenerationService::class)->start($lesson, SubtitleProcessingMethod::OPENAI_WHISPER1, hash('sha256', 'phase5-video'));
    $generation->update(['status' => 'english_approved']);
    $srt = "1\n00:00:01,000 --> 00:00:01,400\nHello,\n\n2\n00:00:03,500 --> 00:00:04,000\nworld.\n";
    $path = $generation->workspace_reference.'/english-approved/fixture.srt';
    Storage::disk('local')->put($path, $srt);
    $english = SubtitleGenerationEnglishVersion::query()->create([
        'uuid' => (string) str()->uuid(), 'generation_id' => $generation->id, 'lesson_id' => $lesson->id,
        'version_number' => 1, 'artifact_reference' => $path, 'sha256' => hash('sha256', $srt), 'approved_by' => 1, 'approved_at' => now(),
    ]);
    $integration = AiIntegration::query()->create(['provider' => 'openai', 'label' => 'Phase 5 fixture', 'endpoint' => 'https://api.openai.com/v1', 'credentials' => [], 'is_enabled' => true]);
    AiServiceAssignment::query()->create(['service' => 'translation', 'ai_integration_id' => $integration->id, 'model' => 'fixture', 'target_language' => 'fil']);
    return [$lesson, $generation->fresh(), $english, $integration, $srt];
}

function phase5Version(array $fixture, string $edited = "1\n00:00:01,000 --> 00:00:01,400\nKamusta,\n\n2\n00:00:03,500 --> 00:00:04,000\nmundo.\n"): AiOperationUsage
{
    [$lesson, $generation, $english, $integration] = $fixture;
    $draft = $generation->workspace_reference.'/filipino-drafts/fixture.srt';
    Storage::disk('local')->put($draft, $edited);
    return AiOperationUsage::query()->create([
        'ai_integration_id' => $integration->id, 'service' => 'translation', 'model' => 'fixture', 'lesson_id' => $lesson->id,
        'status' => 'succeeded', 'idempotency_key' => 'phase5-fixture-'.str()->uuid(), 'request_fingerprint' => hash('sha256', $edited),
        'result' => ['target_language' => 'fil', 'generation_uuid' => $generation->uuid, 'source_english_version_uuid' => $english->uuid,
            'source_english_version_id' => $english->id, 'source_english_srt_sha256' => $english->sha256,
            'translated_cues' => [['index' => 1, 'text' => 'Kamusta,'], ['index' => 2, 'text' => 'mundo.']],
            'subtitle_draft' => ['srt_path' => $draft, 'srt_sha256' => hash('sha256', $edited), 'cues' => [
                ['index' => 1, 'start' => '00:00:01,000', 'end' => '00:00:01,400', 'text' => 'Kamusta,'],
                ['index' => 2, 'start' => '00:00:03,500', 'end' => '00:00:04,000', 'text' => 'mundo.'],
            ]]],
    ]);
}

it('queues from the exact current English version and retries idempotently', function () {
    [$lesson, $generation, $english] = phase5Fixture();
    Queue::fake();
    $workflow = app(SubtitleGenerationFilipinoWorkflowService::class);
    $operations = app(AiOperationService::class);
    $first = $workflow->queue($lesson, $generation->uuid, $english->uuid, $operations);
    $retry = $workflow->queue($lesson, $generation->uuid, $english->uuid, $operations);
    expect($retry['usage_id'])->toBe($first['usage_id'])->and($retry['already_submitted'])->toBeTrue();
    expect(AiOperationUsage::query()->where('service', 'translation')->count())->toBe(1);

    $newSrt = str_replace('Hello,', 'Hello again,', phase5GetApprovedEnglish($generation, $english));
    $newPath = $generation->workspace_reference.'/english-approved/fixture-2.srt';
    Storage::disk('local')->put($newPath, $newSrt);
    $newEnglish = SubtitleGenerationEnglishVersion::query()->create([
        'uuid' => (string) str()->uuid(), 'generation_id' => $generation->id, 'lesson_id' => $lesson->id,
        'version_number' => 2, 'artifact_reference' => $newPath, 'sha256' => hash('sha256', $newSrt), 'approved_by' => 1, 'approved_at' => now()->addSecond(),
    ]);
    expect(fn () => $workflow->queue($lesson, $generation->uuid, $english->uuid, $operations))->toThrow(RuntimeException::class);
    $second = $workflow->queue($lesson, $generation->uuid, $newEnglish->uuid, $operations);
    expect($second['usage_id'])->not->toBe($first['usage_id']);
});

it('translates cue text only and publishes the draft in the generation workspace', function () {
    [$lesson, $generation, $english] = phase5Fixture();
    Queue::fake();
    $registry = app(AiProviderRegistry::class);
    $provider = new Phase5FixtureTranslationProvider();
    $registry->register($provider);
    $queued = app(SubtitleGenerationFilipinoWorkflowService::class)->queue($lesson, $generation->uuid, $english->uuid, app(AiOperationService::class));
    $usage = AiOperationUsage::query()->findOrFail($queued['usage_id']);
    $payload = json_decode(Crypt::decryptString(Queue::pushed(\App\Services\RunAiOperation::class)->first()->encryptedPayload), true, flags: JSON_THROW_ON_ERROR);
    $result = app(AiOperationService::class)->runQueued($usage->id, $payload);
    $usage->refresh();
    app(SubtitleGenerationFilipinoWorkflowService::class)->publishProviderResult($usage);
    $usage->refresh();
    expect($provider->requests)->toBe(1)
        ->and($result['generation_uuid'])->toBe($generation->uuid)
        ->and(array_column($provider->receivedCues, 'text'))->toBe(['Hello,', 'world.'])
        ->and($usage->result['subtitle_draft']['srt_path'])->toStartWith($generation->workspace_reference.'/filipino-drafts/')
        ->and(Storage::disk('local')->get($usage->result['subtitle_draft']['srt_path']))->toContain("00:00:01,000 --> 00:00:01,400\nFilipino Hello,")
        ->and(Storage::disk('local')->get($usage->result['subtitle_draft']['srt_path']))->toContain("00:00:03,500 --> 00:00:04,000\nFilipino world.");
});

it('rejects stale generation workers before provider work and before result publication', function () {
    [$lesson, $generation, $english] = phase5Fixture();
    Queue::fake();
    $workflow = app(SubtitleGenerationFilipinoWorkflowService::class);
    $queued = $workflow->queue($lesson, $generation->uuid, $english->uuid, app(AiOperationService::class));
    $usage = AiOperationUsage::query()->findOrFail($queued['usage_id']);
    app(SubtitleGenerationService::class)->start($lesson, SubtitleProcessingMethod::OPENAI_WHISPER1, hash('sha256', 'new-generation'));
    expect(fn () => $workflow->assertOperationCurrent($usage))->toThrow(RuntimeException::class);
    $usage->update(['status' => 'succeeded', 'result' => $usage->result + ['translated_cues' => [['index' => 1, 'text' => 'x'], ['index' => 2, 'text' => 'y']]]]);
    expect(fn () => $workflow->publishProviderResult($usage))->toThrow(RuntimeException::class)
        ->and(Storage::disk('local')->exists($generation->workspace_reference.'/filipino-drafts/'.$usage->id.'.srt'))->toBeFalse();
});

it('preserves timings on Filipino edits and creates immutable source-linked approvals', function () {
    [$lesson, $generation, $english] = phase5Fixture();
    $operation = phase5Version([$lesson, $generation, $english, AiIntegration::query()->first()]);
    $workflow = app(SubtitleGenerationFilipinoWorkflowService::class);
    $englishBefore = Storage::disk('local')->get($english->artifact_reference);
    $admin = User::query()->create(['name' => 'Subtitle reviewer', 'email' => 'subtitle-reviewer-'.str()->uuid().'@example.test', 'password' => 'fixture', 'role' => 'admin']);
    $reviewUrl = '/api/admin/lessons/'.$lesson->id.'/subtitle-generations/'.$generation->uuid.'/filipino-translations/'.$operation->id;
    $this->actingAs($admin)->getJson($reviewUrl)->assertOk()->assertJsonPath('operation_id', $operation->id)
        ->assertJsonPath('source_english_version_uuid', $english->uuid)->assertJsonPath('cues.0.text', 'Kamusta,');
    $edited = str_replace('Kamusta,', 'Magandang araw,', Storage::disk('local')->get($operation->result['subtitle_draft']['srt_path']));
    $workflow->saveDraft($lesson, $generation->uuid, $operation->id, $edited);
    expect(Storage::disk('local')->get($english->artifact_reference))->toBe($englishBefore)
        ->and(\App\Models\SubtitleGenerationCue::query()->where('generation_id', $generation->id)->where('language', 'fil')->count())->toBe(0);
    $version = $workflow->approve($lesson, $generation->uuid, $operation->id, 10);
    $duplicate = $workflow->approve($lesson, $generation->uuid, $operation->id, 10);
    expect($duplicate['version_id'])->toBe($version['version_id'])
        ->and(SubtitleGenerationFilipinoVersion::query()->count())->toBe(1)
        ->and(SubtitleGenerationFilipinoVersion::query()->first()->sourceEnglishVersion->uuid)->toBe($english->uuid)
        ->and(app(ApprovedSubtitleService::class)->currentApprovedVersionForLesson($lesson->fresh(), 'fil')['version']['version_id'])->toBe($version['version_id']);
    $revised = str_replace('mundo.', 'daigdig.', $edited);
    $workflow->saveDraft($lesson, $generation->uuid, $operation->id, $revised);
    $revision = $workflow->approve($lesson, $generation->uuid, $operation->id, 10);
    expect($revision['version_id'])->not->toBe($version['version_id'])
        ->and($revision['version_number'])->toBe(2)
        ->and(SubtitleGenerationFilipinoVersion::query()->count())->toBe(2);
    $bad = str_replace('00:00:01,000', '00:00:01,200', $edited);
    expect(fn () => $workflow->saveDraft($lesson, $generation->uuid, $operation->id, $bad))->toThrow(RuntimeException::class, 'Filipino cue 1');
});

it('rejects Filipino approval when its exact English version is no longer current', function () {
    [$lesson, $generation, $english, $integration] = phase5Fixture();
    $operation = phase5Version([$lesson, $generation, $english, $integration]);
    $srt = Storage::disk('local')->get($english->artifact_reference);
    $path = $generation->workspace_reference.'/english-approved/new-current.srt';
    Storage::disk('local')->put($path, str_replace('Hello,', 'Greetings,', $srt));
    SubtitleGenerationEnglishVersion::query()->create(['uuid' => (string) str()->uuid(), 'generation_id' => $generation->id, 'lesson_id' => $lesson->id,
        'version_number' => 2, 'artifact_reference' => $path, 'sha256' => hash('sha256', str_replace('Hello,', 'Greetings,', $srt)), 'approved_by' => 1, 'approved_at' => now()->addSecond()]);
    expect(fn () => app(SubtitleGenerationFilipinoWorkflowService::class)->approve($lesson, $generation->uuid, $operation->id, 10))->toThrow(RuntimeException::class);
});

it('applies timing validation to saved drafts, uploaded approvals, and rejects the legacy approval route', function () {
    [$lesson, $generation, $english, $integration] = phase5Fixture();
    $operation = phase5Version([$lesson, $generation, $english, $integration]);
    $admin = User::query()->create(['name' => 'Phase 5 admin', 'email' => 'phase5-'.str()->uuid().'@example.test', 'password' => 'fixture-password', 'role' => 'admin']);
    $base = '/api/admin/lessons/'.$lesson->id.'/subtitle-generations/'.$generation->uuid.'/filipino-translations/'.$operation->id;
    $bad = str_replace('00:00:01,000', '00:00:01,010', Storage::disk('local')->get($operation->result['subtitle_draft']['srt_path']));
    $this->actingAs($admin)->putJson($base.'/draft', ['srt_text' => $bad])->assertUnprocessable();
    $this->postJson('/api/admin/lessons/'.$lesson->id.'/subtitles/'.$operation->id.'/fil/approve')->assertUnprocessable();
    $this->postJson($base.'/approve', ['srt_text' => $bad])->assertUnprocessable();
    $this->withHeader('Accept', 'application/json')->post($base.'/approve', ['srt_file' => Illuminate\Http\UploadedFile::fake()->createWithContent('bad.srt', $bad)])->assertUnprocessable();
    $valid = Storage::disk('local')->get($operation->result['subtitle_draft']['srt_path']);
    $direct = $this->postJson($base.'/approve', ['srt_text' => $valid])->assertCreated();
    $duplicate = $this->postJson($base.'/approve', ['srt_text' => $valid])->assertCreated();
    $uploaded = $this->withHeader('Accept', 'application/json')->post($base.'/approve', ['srt_file' => Illuminate\Http\UploadedFile::fake()->createWithContent('valid.srt', $valid)])->assertCreated();
    expect($duplicate->json('version_id'))->toBe($direct->json('version_id'))
        ->and($uploaded->json('sha256'))->not->toBeEmpty();
});

it('serves only a current approved generation Filipino subtitle to student playback', function () {
    [$lesson, $generation, $english, $integration] = phase5Fixture();
    $operation = phase5Version([$lesson, $generation, $english, $integration]);
    $version = app(SubtitleGenerationFilipinoWorkflowService::class)->approve($lesson, $generation->uuid, $operation->id, 10);
    $lesson->update(['is_published' => true]);
    $student = User::query()->create(['name' => 'Phase 5 student', 'email' => 'phase5-student-'.str()->uuid().'@example.test', 'password' => 'fixture-password', 'role' => 'student']);
    $this->actingAs($student)->getJson('/api/lessons/'.$lesson->id.'/subtitles')->assertOk()->assertJsonFragment(['language' => 'fil']);
    $this->get('/api/lessons/'.$lesson->id.'/subtitles/fil')->assertOk()->assertSee('Kamusta,');
    $this->get('/api/lessons/'.$lesson->id.'/subtitles/en')->assertOk()->assertSee('Hello,');

    app(SubtitleGenerationService::class)->start($lesson, SubtitleProcessingMethod::OPENAI_WHISPER1, hash('sha256', 'newest-generation'));
    $this->getJson('/api/lessons/'.$lesson->id.'/subtitles')->assertOk()->assertJsonMissing(['language' => 'fil']);
    expect($version['version_id'])->not->toBeEmpty();
});

function phase5GetApprovedEnglish(SubtitleGeneration $generation, SubtitleGenerationEnglishVersion $english): string
{
    return Storage::disk('local')->get($english->artifact_reference);
}
