<?php

use App\Models\Category;
use App\Models\Lesson;
use App\Models\SubtitleGeneration;
use App\Services\SubtitleGenerationAggregator;
use App\Services\SubtitleGenerationService;
use App\Services\SubtitleProcessingMethod;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

function phase3bGeneration(int $chunkCount = 2): SubtitleGeneration
{
    Storage::fake('local');
    $category = Category::query()->create(['name' => 'Phase 3B '.str()->uuid(), 'sort_order' => 1, 'is_active' => true]);
    $lesson = Lesson::query()->create(['category_id' => $category->id, 'title' => 'Aggregation fixture', 'sort_order' => 1]);
    $service = app(SubtitleGenerationService::class);
    $generation = $service->start($lesson, SubtitleProcessingMethod::OPENAI_WHISPER1, hash('sha256', 'phase3b-video'));
    $chunks = [];
    for ($index = 1; $index <= $chunkCount; $index++) {
        $offset = ($index - 1) * 8.0;
        $chunks[] = ['audio_path' => $generation->workspace_reference.'/chunk-'.sprintf('%03d', $index).'.mp3',
            'timeline_offset_seconds' => $offset, 'duration_seconds' => 10.0];
    }
    $service->registerChunks($generation->uuid, $chunks);
    return $generation->fresh();
}

function phase3bWords(int $chunkIndex, float $offset, array $items, float $duration = 10.0): array
{
    return ['text' => implode(' ', array_map(fn (array $item): string => $item[0], $items)), 'duration_seconds' => $duration,
        'chunk_index' => $chunkIndex, 'timeline_offset_seconds' => $offset,
        'diagnostics' => ['invalid_timestamp_count' => 0], 'words' => array_map(
            fn (array $item, int $index): array => ['text' => $item[0], 'start' => $item[1], 'end' => $item[2],
                'status' => $item[3] ?? 'timed', 'source_word_index' => $index], $items, array_keys($items))];
}

function phase3bSucceed(SubtitleGeneration $generation, int $index, array $result): void
{
    expect(app(SubtitleGenerationService::class)->updateChunk($generation->uuid, $index, [
        'status' => 'succeeded', 'normalized_result' => $result,
    ]))->toBeTrue();
}

it('waits at the completion barrier until every registered chunk has succeeded, then publishes one complete SRT', function () {
    $generation = phase3bGeneration();
    $aggregator = app(SubtitleGenerationAggregator::class);
    phase3bSucceed($generation, 1, phase3bWords(1, 0, [['Hello,', 1.0, 1.4], ['world.', 1.5, 2.0]]));

    expect($aggregator->coordinate($generation->uuid))->toBe('waiting')
        ->and(Storage::disk('local')->allFiles($generation->workspace_reference))->not->toContain($generation->workspace_reference.'/english-subtitles.srt');

    phase3bSucceed($generation, 2, phase3bWords(2, 8, [['Again.', 1.0, 1.5]]));
    expect($aggregator->coordinate($generation->uuid))->toBe('ready');
    $stored = $generation->fresh();
    $path = $stored->aggregate_srt_reference;
    expect($stored->status)->toBe('ready_for_review')
        ->and($path)->toBe($generation->workspace_reference.'/english-subtitles.srt')
        ->and(Storage::disk('local')->exists($path))->toBeTrue()
        ->and(Storage::disk('local')->get($path))->toContain('00:00:01,000 --> 00:00:02,000', 'Hello, world.')
        ->and(collect(Storage::disk('local')->allFiles($generation->workspace_reference))->filter(fn ($file) => str_ends_with($file, '.srt'))->count())->toBe(1)
        ->and($stored->validation_metadata['validation']['all_chunks_succeeded'])->toBeTrue();

    expect(app(SubtitleGenerationService::class)->updateGenerationStatus($generation->uuid, 'transcribing'))->toBeFalse()
        ->and($generation->fresh()->status)->toBe('ready_for_review');
});

it('holds substantial Korean output back from review while allowing foreign names in English text', function () {
    $korean = phase3bGeneration(1);
    phase3bSucceed($korean, 1, phase3bWords(1, 0, [['안녕하세요', 1.0, 1.5], ['세계입니다', 1.6, 2.0]]));
    expect(app(SubtitleGenerationAggregator::class)->coordinate($korean->uuid))->toBe('failed')
        ->and($korean->fresh()->status)->toBe('failed')
        ->and($korean->fresh()->error_code)->toBe('UnexpectedSubtitleLanguage')
        ->and($korean->fresh()->aggregate_srt_reference)->toBeNull();

    $english = phase3bGeneration(1);
    phase3bSucceed($english, 1, phase3bWords(1, 0, [['Jesus', 1.0, 1.3], ['met', 1.4, 1.6], ['민수.', 1.7, 2.0]]));
    expect(app(SubtitleGenerationAggregator::class)->coordinate($english->uuid))->toBe('ready')
        ->and($english->fresh()->status)->toBe('ready_for_review');
});

it('does not finalize when a registered chunk record is missing', function () {
    $generation = phase3bGeneration(1);
    $generation->update(['expected_chunk_count' => 2]);
    phase3bSucceed($generation, 1, phase3bWords(1, 0, [['Hello.', 1, 1.5]]));

    expect(app(SubtitleGenerationAggregator::class)->coordinate($generation->uuid))->toBe('waiting')
        ->and($generation->fresh()->status)->toBe('transcribing')
        ->and($generation->fresh()->aggregate_srt_reference)->toBeNull()
        ->and($generation->fresh()->validation_metadata['state'])->toBe('waiting_for_registered_chunks');
});

it('fails the generation when an expected chunk has failed', function () {
    $generation = phase3bGeneration(1);
    app(SubtitleGenerationService::class)->updateChunk($generation->uuid, 1, ['status' => 'failed', 'error_code' => 'FixtureFailure']);

    expect(app(SubtitleGenerationAggregator::class)->coordinate($generation->uuid))->toBe('failed')
        ->and($generation->fresh()->status)->toBe('failed')
        ->and($generation->fresh()->error_code)->toBe('ChunkTranscriptionFailed')
        ->and($generation->fresh()->aggregate_srt_reference)->toBeNull();
});

it('waits for every chunk to become terminal before recording a failed generation', function () {
    $generation = phase3bGeneration();
    app(SubtitleGenerationService::class)->updateChunk($generation->uuid, 1, ['status' => 'failed', 'error_code' => 'FixtureFailure']);

    expect(app(SubtitleGenerationAggregator::class)->coordinate($generation->uuid))->toBe('waiting')
        ->and($generation->fresh()->status)->toBe('transcribing')
        ->and($generation->fresh()->validation_metadata['failed_chunk_indexes'])->toBe([1])
        ->and($generation->fresh()->aggregate_srt_reference)->toBeNull();

    app(SubtitleGenerationService::class)->updateChunk($generation->uuid, 2, ['status' => 'failed', 'error_code' => 'FixtureFailure']);
    expect(app(SubtitleGenerationAggregator::class)->coordinate($generation->uuid))->toBe('failed')
        ->and($generation->fresh()->status)->toBe('failed');
});

it('blocks incomplete, invalid, and out-of-range normalized timestamps', function (array $word) {
    $generation = phase3bGeneration(1);
    phase3bSucceed($generation, 1, phase3bWords(1, 0, [$word]));

    expect(app(SubtitleGenerationAggregator::class)->coordinate($generation->uuid))->toBe('needs_timestamp_review')
        ->and($generation->fresh()->status)->toBe('needs_timestamp_review')
        ->and($generation->fresh()->aggregate_srt_reference)->toBeNull()
        ->and($generation->fresh()->error_code)->toBe('UnresolvedWordTimestamps');
})->with([
    'missing timestamp' => [['word', null, 1.5, 'invalid_timestamp']],
    'zero duration' => [['word', 1.5, 1.5, 'timed']],
    'outside chunk' => [['word', 9.5, 10.5, 'timed']],
]);

it('offsets timestamps, removes only strongly overlapping duplicates, and preserves genuine repeated words', function () {
    $generation = phase3bGeneration();
    phase3bSucceed($generation, 1, phase3bWords(1, 0, [
        ['We', 7.5, 7.8], ['really', 8.0, 8.4], ['go,', 8.5, 8.8],
    ]));
    phase3bSucceed($generation, 2, phase3bWords(2, 8, [
        ['really', 0.0, 0.4], ['go,', 0.5, 0.8], ['go.', 0.9, 1.2], ['now.', 1.3, 1.7],
    ]));

    expect(app(SubtitleGenerationAggregator::class)->coordinate($generation->uuid))->toBe('ready');
    $srt = Storage::disk('local')->get($generation->fresh()->aggregate_srt_reference);
    expect($srt)->toContain('We really go, go. now.')
        ->and(substr_count(mb_strtolower($srt), 'really'))->toBe(1)
        ->and(substr_count(mb_strtolower($srt), 'go'))->toBe(2)
        ->and($generation->fresh()->validation_metadata['overlap_duplicate_count'])->toBe(2);
});

it('produces identical aggregate output independent of chunk completion order and repeated finalization', function () {
    $results = [];
    foreach ([ [1, 2], [2, 1] ] as $completionOrder) {
        $generation = phase3bGeneration();
        $fixtures = [
            1 => phase3bWords(1, 0, [['Start.', 1, 1.5], ['same', 7.5, 7.9]]),
            2 => phase3bWords(2, 8, [['same', 0, 0.4], ['finish.', 1, 1.5]]),
        ];
        foreach ($completionOrder as $index) phase3bSucceed($generation, $index, $fixtures[$index]);
        $aggregator = app(SubtitleGenerationAggregator::class);
        expect($aggregator->coordinate($generation->uuid))->toBe('ready');
        $path = $generation->fresh()->aggregate_srt_reference;
        $firstSrt = Storage::disk('local')->get($path);
        expect($aggregator->coordinate($generation->uuid))->toBe('ready')
            ->and($generation->fresh()->aggregate_srt_reference)->toBe($path)
            ->and(Storage::disk('local')->get($path))->toBe($firstSrt);
        $results[] = $firstSrt;
    }
    expect($results[0])->toBe($results[1]);
});

it('publishes exactly the persisted chunk snapshot and rejects late changes after finalization', function () {
    $generation = phase3bGeneration(1);
    $service = app(SubtitleGenerationService::class);
    $snapshotResult = phase3bWords(1, 0, [['Stable.', 1.0, 1.5]]);
    phase3bSucceed($generation, 1, $snapshotResult);

    $aggregator = app(SubtitleGenerationAggregator::class);
    $expected = $aggregator->build($generation->fresh(), $generation->fresh()->chunks->all())['srt'];
    expect($aggregator->coordinate($generation->uuid))->toBe('ready');

    $generation->refresh();
    $published = Storage::disk('local')->get($generation->aggregate_srt_reference);
    $hash = hash('sha256', $published);
    expect($published)->toBe($expected)
        ->and($service->updateChunk($generation->uuid, 1, [
            'status' => 'succeeded', 'normalized_result' => phase3bWords(1, 0, [['Changed.', 4.0, 4.5]]),
        ]))->toBeFalse()
        ->and($generation->fresh()->chunks()->firstOrFail()->normalized_result)->toEqual($snapshotResult)
        ->and($aggregator->coordinate($generation->uuid))->toBe('ready')
        ->and(hash('sha256', Storage::disk('local')->get($generation->fresh()->aggregate_srt_reference)))->toBe($hash);
});

it('builds inside the transaction from the complete ordered locked chunk set', function () {
    $generation = phase3bGeneration(2);
    phase3bSucceed($generation, 1, phase3bWords(1, 0, [['First.', 1.0, 1.5]]));
    phase3bSucceed($generation, 2, phase3bWords(2, 8, [['Second.', 1.0, 1.5]]));
    $calledInsideTransaction = false;
    $aggregator = app(SubtitleGenerationAggregator::class);

    $published = app(SubtitleGenerationService::class)->publishAggregate(
        $generation->uuid,
        function (SubtitleGeneration $lockedGeneration, array $lockedChunks) use ($aggregator, &$calledInsideTransaction): array {
            $calledInsideTransaction = Illuminate\Support\Facades\DB::transactionLevel() > 0;
            expect(array_map(fn ($chunk) => (int) $chunk->chunk_index, $lockedChunks))->toBe([1, 2])
                ->and(collect($lockedChunks)->every(fn ($chunk) => $chunk->status === 'succeeded'))->toBeTrue();
            return $aggregator->build($lockedGeneration, $lockedChunks);
        },
    );

    expect($published)->toBeTrue()
        ->and($calledInsideTransaction)->toBeTrue()
        ->and(Storage::disk('local')->get($generation->fresh()->aggregate_srt_reference))
            ->toBe($aggregator->build($generation->fresh(), $generation->fresh()->chunks->all())['srt']);
});

it('prevents a stale generation from publishing after a newer generation becomes active', function () {
    $old = phase3bGeneration(1);
    phase3bSucceed($old, 1, phase3bWords(1, 0, [['Old.', 1, 1.5]]));
    $new = app(SubtitleGenerationService::class)->start($old->lesson, SubtitleProcessingMethod::OPENAI_WHISPER1, hash('sha256', 'phase3b-video'));

    expect(app(SubtitleGenerationAggregator::class)->coordinate($old->uuid))->toBe('stale')
        ->and($old->fresh()->status)->toBe('superseded')
        ->and($old->fresh()->aggregate_srt_reference)->toBeNull()
        ->and($new->fresh()->uuid)->toBe($old->lesson->fresh()->active_subtitle_generation_uuid);
});
