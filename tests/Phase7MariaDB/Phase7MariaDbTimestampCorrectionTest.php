<?php

use App\Http\Controllers\AdminSubtitleGenerationController;
use App\Models\Category;
use App\Models\Lesson;
use App\Models\LessonSubtitleTrack;
use App\Models\LessonSubtitleTrackCue;
use App\Models\SubtitleGenerationWordTimestampCorrection;
use App\Models\User;
use App\Services\SubtitleGenerationAggregator;
use App\Services\SubtitleGenerationService;
use App\Services\SubtitleGenerationTimestampCorrectionService;
use App\Services\UploadedSubtitleCueService;
use App\Services\SubtitleProcessingMethod;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;



class Phase7MariaDbTestCase extends Illuminate\Foundation\Testing\TestCase
{
    public function createApplication()
    {
        $app = parent::createApplication();
        if (config('app.env') !== 'testing' || env('DB_CONNECTION') !== 'mysql' || config('database.default') !== 'mysql'
            || env('DB_HOST') !== '127.0.0.1' || env('DB_DATABASE') !== 'online_learning_subtitle_test'
            || config('database.connections.mysql.host') !== '127.0.0.1'
            || config('database.connections.mysql.database') !== 'online_learning_subtitle_test') {
            throw new RuntimeException('Refusing non-isolated Phase 7 MariaDB test target.');
        }
        return $app;
    }
}

uses(Phase7MariaDbTestCase::class);

function assertPhase7MariaDbTarget(): void
{
    $mysql = config('database.connections.mysql');
    expect(config('app.env'))->toBe('testing')
        ->and(config('database.default'))->toBe('mysql')
        ->and(env('DB_CONNECTION'))->toBe('mysql')
        ->and(env('DB_HOST'))->toBe('127.0.0.1')
        ->and(env('DB_DATABASE'))->toBe('online_learning_subtitle_test')
        ->and($mysql['host'] ?? null)->toBe('127.0.0.1')
        ->and($mysql['database'] ?? null)->toBe('online_learning_subtitle_test');
    $identity = DB::connection('mysql')->selectOne('SELECT DATABASE() AS db, VERSION() AS version');
    expect($identity->db)->toBe('online_learning_subtitle_test')
        ->and($identity->version)->toContain('10.11.16-MariaDB');
}

function phase7MariaDbFixture(): array
{
    assertPhase7MariaDbTarget();
    $suffix = bin2hex(random_bytes(8));
    $category = Category::query()->create(['name' => 'Phase7A MariaDB '.$suffix, 'sort_order' => 1, 'is_active' => true]);
    $lesson = Lesson::query()->create(['category_id' => $category->id, 'title' => 'Phase7A correction '.$suffix, 'sort_order' => 1]);
    $admin = User::query()->create(['name' => 'Phase7A admin', 'email' => 'phase7a-'.$suffix.'@example.test',
        'password' => 'local-fixture-only', 'role' => 'admin', 'email_verified_at' => now()]);
    $generations = app(SubtitleGenerationService::class);
    $generation = $generations->start($lesson, SubtitleProcessingMethod::OPENAI_WHISPER1, hash('sha256', $suffix));
    $generations->registerChunks($generation->uuid, [[
        'audio_path' => $generation->workspace_reference.'/chunk-001.mp3', 'timeline_offset_seconds' => 0, 'duration_seconds' => 10,
    ]]);
    $generations->updateChunk($generation->uuid, 1, ['status' => 'succeeded', 'normalized_result' => [
        'text' => 'Timestamp.', 'duration_seconds' => 10.0, 'chunk_index' => 1, 'timeline_offset_seconds' => 0.0,
        'diagnostics' => ['invalid_timestamp_count' => 1],
        'words' => [['text' => 'Timestamp.', 'start' => 1.0, 'end' => 1.0,
            'status' => 'invalid_timestamp', 'source_word_index' => 0]],
    ]]);
    expect(app(SubtitleGenerationAggregator::class)->coordinate($generation->uuid))->toBe('needs_timestamp_review');
    return [$lesson, $generation->fresh(), $admin];
}

function phase7MariaDbControllerSave(Lesson $lesson, User $admin, string $generation, array $payload): Illuminate\Http\JsonResponse
{
    assertPhase7MariaDbTarget();
    $request = Request::create('/api/admin/lessons/'.$lesson->id.'/subtitle-generations/'.$generation.'/chunks/1/words/0/timestamp-correction', 'PUT', $payload);
    $request->setUserResolver(fn () => $admin);
    return app(AdminSubtitleGenerationController::class)->saveTimestampCorrection($request, $lesson, $generation, 1, 0,
        app(SubtitleGenerationTimestampCorrectionService::class));
}

function phase7MariaDbSpawnConflictingHttpUpdates(Lesson $lesson, User $admin, string $generation): array
{
    assertPhase7MariaDbTarget();
    $sync = storage_path('framework/phase7a-mariadb-sync-'.bin2hex(random_bytes(8)));
    if (!mkdir($sync, 0777, true)) throw new RuntimeException('Could not create fresh Phase7A worker barrier.');
    $processes = [];
    foreach (['a' => [1.1, 1.4], 'b' => [1.2, 1.6]] as $id => [$start, $end]) {
        $pipes = [];
        $environment = array_merge(getenv(), [
            'APP_ENV' => 'testing', 'APP_KEY' => (string) env('APP_KEY'),
            'DB_CONNECTION' => 'mysql', 'DB_HOST' => '127.0.0.1',
            'DB_DATABASE' => 'online_learning_subtitle_test', 'DB_PORT' => (string) env('DB_PORT', '3306'),
            'DB_USERNAME' => (string) config('database.connections.mysql.username'),
            'DB_PASSWORD' => (string) config('database.connections.mysql.password'),
            'CACHE_STORE' => 'array', 'SESSION_DRIVER' => 'array',
        ]);
        $process = proc_open([PHP_BINARY, base_path('.tmp-phase7-mariadb/phase7-http-correction-worker.php'),
            $sync, $id, (string) $lesson->id, (string) $admin->id, $generation, (string) $start, (string) $end],
            [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes, base_path(), $environment);
        if (!is_resource($process)) throw new RuntimeException('Could not start the independent HTTP correction worker.');
        $processes[$id] = [$process, $pipes];
    }
    $deadline = microtime(true) + 30;
    while (microtime(true) < $deadline && (!is_file($sync.'/ready-a') || !is_file($sync.'/ready-b'))) usleep(10000);
    expect(is_file($sync.'/ready-a') && is_file($sync.'/ready-b'))->toBeTrue();
    file_put_contents($sync.'/go', 'go');
    $responses = [];
    foreach ($processes as $id => [$process, $pipes]) {
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[0]); fclose($pipes[1]); fclose($pipes[2]);
        expect(proc_close($process))->toBe(0, $stderr.' stdout='.$stdout);
        $responses[$id] = json_decode($stdout, true, flags: JSON_THROW_ON_ERROR);
    }
    return $responses;
}

it('uses revision checks for conflicting MariaDB HTTP updates and aggregates the persisted winner', function () {
    assertPhase7MariaDbTarget();
    $schema = DB::connection('mysql')->selectOne("SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'subtitle_generation_word_timestamp_corrections'");
    $revisionColumn = DB::connection('mysql')->selectOne("SELECT COLUMN_NAME, COLUMN_DEFAULT FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'subtitle_generation_word_timestamp_corrections' AND COLUMN_NAME = 'revision'");
    expect($schema->ENGINE)->toBe('InnoDB')->and($revisionColumn->COLUMN_NAME)->toBe('revision')->and((int) $revisionColumn->COLUMN_DEFAULT)->toBe(1);

    [$lesson, $generation, $admin] = phase7MariaDbFixture();
    $responses = phase7MariaDbSpawnConflictingHttpUpdates($lesson, $admin, $generation->uuid);
    $statuses = array_column($responses, 'status');
    sort($statuses);
    expect($statuses)->toBe([200, 409]);
    $winner = collect($responses)->firstWhere('status', 200)['body'];
    $loser = collect($responses)->firstWhere('status', 409)['body'];
    expect($winner['changed'])->toBeTrue()->and($winner['revision'])->toBe(1)
        ->and($loser['current_revision'])->toBe(1);

    assertPhase7MariaDbTarget();
    $correction = SubtitleGenerationWordTimestampCorrection::query()
        ->where('generation_id', $generation->id)->where('chunk_id', $generation->chunks()->firstOrFail()->id)
        ->where('source_word_index', 0)->firstOrFail();
    expect((int) $correction->revision)->toBe(1)
        ->and((float) $correction->start_seconds)->toBe((float) $winner['start_seconds'])
        ->and((float) $correction->end_seconds)->toBe((float) $winner['end_seconds']);

    $sameRetry = phase7MariaDbControllerSave($lesson, $admin, $generation->uuid, [
        'word_position' => 1, 'start_seconds' => $winner['start_seconds'], 'end_seconds' => $winner['end_seconds'],
        'expected_revision' => null,
    ]);
    expect($sameRetry->getStatusCode())->toBe(200)->and($sameRetry->getData(true)['changed'])->toBeFalse()
        ->and($sameRetry->getData(true)['revision'])->toBe(1);

    $edit = phase7MariaDbControllerSave($lesson, $admin, $generation->uuid, [
        'word_position' => 1, 'start_seconds' => 2.0, 'end_seconds' => 2.4, 'expected_revision' => 1,
    ]);
    expect($edit->getStatusCode())->toBe(200)->and($edit->getData(true)['revision'])->toBe(2);
    $repeatEdit = phase7MariaDbControllerSave($lesson, $admin, $generation->uuid, [
        'word_position' => 1, 'start_seconds' => 2.0, 'end_seconds' => 2.4, 'expected_revision' => 1,
    ]);
    expect($repeatEdit->getStatusCode())->toBe(200)->and($repeatEdit->getData(true)['changed'])->toBeFalse()
        ->and($repeatEdit->getData(true)['revision'])->toBe(2);
    assertPhase7MariaDbTarget();
    expect((int) $correction->fresh()->revision)->toBe(2);

    expect(app(SubtitleGenerationAggregator::class)->coordinate($generation->uuid))->toBe('ready');
    $generation->refresh();
    $srt = Storage::disk('local')->get($generation->aggregate_srt_reference);
    expect($srt)->toContain('00:00:02,000 --> 00:00:02,400', 'Timestamp.');
});

it('ignores a correction whose generation and chunk do not belong together', function () {
    assertPhase7MariaDbTarget();
    $suffix = bin2hex(random_bytes(8));
    $category = Category::query()->create(['name' => 'Phase7A isolation '.$suffix, 'sort_order' => 1, 'is_active' => true]);
    $targetLesson = Lesson::query()->create(['category_id' => $category->id, 'title' => 'Correction target '.$suffix, 'sort_order' => 1]);
    $otherLesson = Lesson::query()->create(['category_id' => $category->id, 'title' => 'Correction owner '.$suffix, 'sort_order' => 2]);
    $admin = User::query()->create(['name' => 'Phase7A isolation admin', 'email' => 'phase7a-isolation-'.$suffix.'@example.test',
        'password' => 'local-fixture-only', 'role' => 'admin', 'email_verified_at' => now()]);

    $generations = app(SubtitleGenerationService::class);
    $target = $generations->start($targetLesson, SubtitleProcessingMethod::OPENAI_WHISPER1, hash('sha256', 'target-'.$suffix));
    $generations->registerChunks($target->uuid, [[
        'audio_path' => $target->workspace_reference.'/chunk-001.mp3', 'timeline_offset_seconds' => 0, 'duration_seconds' => 10,
    ]]);
    $targetChunk = $target->chunks()->firstOrFail();
    $generations->updateChunk($target->uuid, 1, ['status' => 'succeeded', 'normalized_result' => [
        'text' => 'Original timing.', 'duration_seconds' => 10.0, 'chunk_index' => 1, 'timeline_offset_seconds' => 0.0,
        'diagnostics' => ['invalid_timestamp_count' => 0],
        'words' => [['text' => 'Original timing.', 'start' => 1.0, 'end' => 1.4, 'status' => 'timed', 'source_word_index' => 0]],
    ]]);
    $generations->updateGenerationStatus($target->uuid, 'transcribing');

    $other = $generations->start($otherLesson, SubtitleProcessingMethod::OPENAI_WHISPER1, hash('sha256', 'other-'.$suffix));
    assertPhase7MariaDbTarget();
    SubtitleGenerationWordTimestampCorrection::query()->create([
        'generation_id' => $other->id, 'chunk_id' => $targetChunk->id, 'source_word_index' => 0,
        'start_seconds' => 3.0, 'end_seconds' => 3.4, 'revision' => 7, 'corrected_by' => $admin->id,
    ]);

    assertPhase7MariaDbTarget();
    app(SubtitleGenerationService::class)->recordAggregationDiagnostics($target->uuid,
        ['state' => 'test_timestamp_review'], false, null, null, 'needs_timestamp_review');
    $review = app(SubtitleGenerationTimestampCorrectionService::class)->review($targetLesson, $target->uuid);
    expect($review['issues'])->toBe([]);

    assertPhase7MariaDbTarget();
    expect(app(SubtitleGenerationAggregator::class)->coordinate($target->uuid))->toBe('ready');
    $target->refresh();
    $metadata = $target->validation_metadata;
    expect($metadata['timestamp_diagnostics_by_chunk'][0]['corrected_timestamp_count'])->toBe(0);
    $srt = Storage::disk('local')->get($target->aggregate_srt_reference);
    expect($srt)->toContain('00:00:01,000 --> 00:00:01,400', 'Original timing.')
        ->not->toContain('00:00:03,000 --> 00:00:03,400');
});

it('stores uploaded cue revisions and final SRTs on the isolated MariaDB target', function () {
    assertPhase7MariaDbTarget();
    $tables = DB::connection('mysql')->select("SELECT TABLE_NAME, ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ('lesson_subtitle_tracks', 'lesson_subtitle_track_cues', 'lesson_subtitle_track_cue_corrections')");
    expect(collect($tables)->pluck('ENGINE')->unique()->values()->all())->toBe(['InnoDB']);
    DB::beginTransaction();
    $directory = null;
    try {
        $suffix = bin2hex(random_bytes(8));
        $category = Category::query()->create(['name' => 'Uploaded cue MariaDB '.$suffix, 'sort_order' => 1, 'is_active' => true]);
        $lesson = Lesson::query()->create(['category_id' => $category->id, 'title' => 'Uploaded cue '.$suffix, 'sort_order' => 1, 'duration_seconds' => 60]);
        $admin = User::query()->create(['name' => 'Uploaded cue admin', 'email' => 'uploaded-cue-'.$suffix.'@example.test',
            'password' => 'local-fixture-only', 'role' => 'admin', 'email_verified_at' => now()]);
        $directory = 'uploaded-subtitles/'.$lesson->id.'/mariadb-'.$suffix;
        if (Storage::disk('local')->exists($directory)) throw new RuntimeException('Unique MariaDB fixture storage path already exists.');
        Storage::disk('local')->makeDirectory($directory);
        $original = "1\n00:00:01,000 --> 00:00:03,000\nOriginal MariaDB cue.\n";
        Storage::disk('local')->put($directory.'/original.srt', $original);
        $track = LessonSubtitleTrack::query()->create(['lesson_id' => $lesson->id, 'language' => 'en', 'label' => 'English',
            'source_type' => 'uploaded', 'filename' => 'original.srt', 'format' => 'srt',
            'original_path' => $directory.'/original.srt', 'final_path' => $directory.'/original.srt']);

        $service = app(UploadedSubtitleCueService::class);
        $initial = $service->initialize($lesson, (int) $track->id);
        $cue = $initial['cues'][0];
        expect($initial['track_id'])->toBe((int) $track->id)->and($cue['revision'])->toBe(0);
        $saved = $service->correct($lesson, (int) $track->id, $cue['id'], 'Corrected MariaDB cue.',
            1200, 3400, 0, (int) $admin->id);
        expect($saved['revision'])->toBe(1);
        try {
            $service->correct($lesson, (int) $track->id, $cue['id'], 'Stale correction.', 1300, 3500, 0, (int) $admin->id);
            throw new RuntimeException('The stale uploaded cue revision was unexpectedly accepted.');
        } catch (\App\Services\SubtitleCueConflictException $conflict) {
            expect($conflict->currentRevision)->toBe(1);
        }
        $history = $service->history($lesson, (int) $track->id, $cue['id']);
        expect($history['history'])->toHaveCount(1)->and($history['history'][0]['previous_text'])->toBe('Original MariaDB cue.');
        $final = $service->aggregate($lesson, (int) $track->id);
        $track->refresh();
        expect($final['status'])->toBe('pending_approval')
            ->and($service->hasUnaggregatedCorrections($track))->toBeFalse()
            ->and(Storage::disk('local')->get($track->original_path))->toBe($original)
            ->and(Storage::disk('local')->get($track->final_path))->toContain('Corrected MariaDB cue.')
            ->and(LessonSubtitleTrackCue::where('track_id', $track->id)->firstOrFail()->revision)->toBe(1);
        assertPhase7MariaDbTarget();
    } finally {
        DB::rollBack();
        if ($directory !== null && Storage::disk('local')->exists($directory)) Storage::disk('local')->deleteDirectory($directory);
    }
});
