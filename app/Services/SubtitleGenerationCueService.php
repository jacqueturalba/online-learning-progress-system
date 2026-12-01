<?php

namespace App\Services;

use App\Models\Lesson;
use App\Models\AiOperationUsage;
use App\Models\SubtitleGeneration;
use App\Models\SubtitleGenerationCue;
use App\Models\SubtitleGenerationCueCorrection;
use App\Models\SubtitleGenerationEnglishVersion;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

/** Stable cue identities, segmentation, timing correction history, and SRT publication. */
class SubtitleGenerationCueService
{
    public function __construct(private readonly SubtitleGenerationService $generations, private readonly SubtitleCueSegmentationService $segmentation,
        private readonly SubtitleSrtCueService $srt) {}

    public function initializeEnglish(Lesson $lesson, string $uuid): array
    {
        return $this->generations->withLockedActiveGeneration($uuid, (int) $lesson->id,
            ['needs_timestamp_review', 'ready_for_review'], function (SubtitleGeneration $generation): array {
                $existing = $generation->subtitleCues()->where('language', 'en')->with('chunks')->orderBy('cue_order')->get();
                if ($existing->isNotEmpty()) return $this->payload($generation, $existing->all());
                $chunks = $generation->chunks()->orderBy('chunk_index')->get();
                if ($chunks->count() !== (int) $generation->expected_chunk_count || $chunks->contains(fn ($chunk) => $chunk->status !== 'succeeded' || !is_array($chunk->normalized_result))) {
                    throw new RuntimeException('Cues cannot be initialized until every lesson chunk has a normalized result.');
                }
                $words = [];
                foreach ($chunks as $chunk) {
                    foreach (array_values($chunk->normalized_result['words'] ?? []) as $position => $word) {
                        if (!is_array($word) || trim((string) ($word['text'] ?? '')) === '') continue;
                        $timed = ($word['status'] ?? null) === 'timed' && is_numeric($word['start'] ?? null) && is_numeric($word['end'] ?? null)
                            && is_finite((float) $word['start']) && is_finite((float) $word['end']) && (float) $word['end'] > (float) $word['start'];
                        $offsetMs = (int) round((float) $chunk->timeline_offset_seconds * 1000);
                        $words[] = ['text' => (string) $word['text'], 'start_ms' => $timed ? $offsetMs + (int) round((float) $word['start'] * 1000) : null,
                            'end_ms' => $timed ? $offsetMs + (int) round((float) $word['end'] * 1000) : null,
                            'chunk_id' => (int) $chunk->id, 'chunk_index' => (int) $chunk->chunk_index,
                            'source_word_index' => (int) ($word['source_word_index'] ?? $position)];
                    }
                }
                $words = $this->deduplicateOverlaps($chunks->all(), $words);
                $cues = $this->segmentation->segment($words, config('subtitle_cues.rules', []));
                if ($cues === []) throw new RuntimeException('No subtitle cue text could be generated from the normalized results.');
                $cueSetUuid = (string) Str::uuid();
                $created = [];
                foreach ($cues as $index => $cueData) {
                    $cue = $generation->subtitleCues()->create($cueData + ['uuid' => (string) Str::uuid(), 'cue_set_uuid' => $cueSetUuid,
                        'source_english_version_id' => null, 'source_translation_operation_id' => null,
                        'language' => 'en', 'cue_order' => $index + 1]);
                    foreach ($cueData['sources'] as $source) {
                        DB::table('subtitle_generation_cue_sources')->insert(['cue_id' => $cue->id, 'chunk_id' => $source['chunk_id'],
                            'source_start_word_index' => $source['source_start_word_index'], 'source_end_word_index' => $source['source_end_word_index']]);
                    }
                    $created[] = $cue->load('chunks');
                }
                return $this->payload($generation, $created);
            });
    }

    /** Segment the exact current Filipino translation independently; no English cue timing is reused. */
    public function initializeFilipino(Lesson $lesson, string $uuid, int $operationId): array
    {
        $review = app(SubtitleGenerationFilipinoWorkflowService::class)->review($lesson, $uuid, $operationId);
        $sourceUuid = $review['source_english_version_uuid'] ?? null;
        if (!is_string($sourceUuid)) throw new RuntimeException('The translation is missing its approved English source identity.');
        $translatedText = implode("\n", array_map(fn (array $cue): string => (string) $cue['text'], $review['cues'] ?? []));
        if (trim($translatedText) === '') throw new RuntimeException('The current Filipino translation has no cue text to segment.');
        preg_match_all('/\\S+\\s*/u', $translatedText, $matches);
        $words = array_map(fn (string $text, int $index): array => ['text' => $text, 'start_ms' => null, 'end_ms' => null,
            'chunk_id' => 0, 'source_word_index' => $index], $matches[0], array_keys($matches[0]));

        return $this->generations->withLockedActiveGeneration($uuid, (int) $lesson->id, ['english_approved'],
            function (SubtitleGeneration $generation) use ($operationId, $sourceUuid, $translatedText, $words): array {
                $operation = AiOperationUsage::query()->whereKey($operationId)->where('lesson_id', $generation->lesson_id)
                    ->where('service', 'translation')->where('status', 'succeeded')->lockForUpdate()->firstOrFail();
                $this->assertTranslationSource($operation, $generation, $sourceUuid);
                $source = $generation->englishVersions()->where('uuid', $sourceUuid)->firstOrFail();
                $currentSourceId = $generation->englishVersions()->reorder()->orderByDesc('version_number')->value('id');
                if ((int) $source->id !== (int) $currentSourceId) throw new RuntimeException('This translation uses an outdated English approval.');

                $existing = $generation->subtitleCues()->where('language', 'fil')->where('source_translation_operation_id', $operationId)
                    ->with(['chunks', 'corrections', 'sourceEnglishVersion'])->orderBy('cue_order')->get();
                if ($existing->isNotEmpty()) return $this->payload($generation, $existing->all());

                $tokens = $this->segmentation->segment($words, config('subtitle_cues.rules', []));
                if ($tokens === []) throw new RuntimeException('No Filipino subtitle cues could be generated.');
                $cueSetUuid = (string) Str::uuid();
                $translationHash = hash('sha256', $translatedText);
                $created = [];
                foreach ($tokens as $index => $data) {
                    $data['segmentation_metadata']['manual_timing_required'] = true;
                    $data['segmentation_metadata']['timing_source'] = 'none';
                    $data['segmentation_metadata']['source_translation_sha256'] = $translationHash;
                    $data['segmentation_metadata']['source_english_version_uuid'] = $sourceUuid;
                    $cue = $generation->subtitleCues()->create($data + ['uuid' => (string) Str::uuid(), 'cue_set_uuid' => $cueSetUuid,
                        'source_english_version_id' => $source->id, 'source_translation_operation_id' => $operationId,
                        'language' => 'fil', 'cue_order' => $index + 1]);
                    $created[] = $cue->load(['chunks', 'corrections', 'sourceEnglishVersion']);
                }
                return $this->payload($generation, $created);
            });
    }

    public function show(Lesson $lesson, string $uuid, string $language = 'en', ?int $operationId = null): array
    {
        if (!in_array($language, ['en', 'fil'], true)) throw new RuntimeException('Unsupported subtitle cue language.');
        return $this->generations->withLockedActiveGeneration($uuid, (int) $lesson->id,
            $language === 'en' ? ['needs_timestamp_review', 'ready_for_review'] : ['english_approved'],
            function (SubtitleGeneration $generation) use ($language, $operationId): array {
                if ($language === 'en' && $generation->subtitleCues()->where('language', 'en')->doesntExist()) {
                    throw new RuntimeException('Initialize English cues before opening the correction editor.');
                }
                $query = $generation->subtitleCues()->where('language', $language);
                if ($language === 'fil') {
                    if (!$operationId) throw new RuntimeException('Select the translation operation to review Filipino cues.');
                    $query->where('source_translation_operation_id', $operationId);
                }
                $cues = $query->with(['chunks', 'corrections', 'sourceEnglishVersion'])->orderBy('cue_order')->get();
                if ($cues->isEmpty()) throw new RuntimeException('No subtitle cues are available for this language.');
                $payload = $this->payload($generation, $cues->all());
                if ($language === 'fil') {
                    $this->assertCurrentFilipinoCue($generation, $cues[0]);
                    $payload['status'] = $this->filipinoAggregateReady($generation, $cues[0]) ? 'ready_for_review' : 'needs_timestamp_review';
                }
                return $payload;
            });
    }

    public function aggregateFilipino(Lesson $lesson, string $uuid, int $operationId): array
    {
        return $this->generations->withLockedActiveGeneration($uuid, (int) $lesson->id, ['english_approved'],
            function (SubtitleGeneration $generation) use ($operationId, $lesson): array {
                $cues = $generation->subtitleCues()->where('language', 'fil')
                    ->where('source_translation_operation_id', $operationId)->orderBy('cue_order')->get();
                if ($cues->isEmpty()) throw new RuntimeException('Initialize Filipino cues for this translation before aggregation.');
                $this->assertCurrentFilipinoCue($generation, $cues[0]);
                if ($generation->expected_timeline_start_seconds === null || $generation->expected_timeline_end_seconds === null) {
                    throw new RuntimeException('The generation has no validated lesson audio bounds for Filipino cue review.');
                }
                $startMs = (int) round((float) $generation->expected_timeline_start_seconds * 1000);
                $endMs = (int) round((float) $generation->expected_timeline_end_seconds * 1000);
                $this->validateAll($cues->all(), $startMs, $endMs);
                $srtCues = [];
                foreach ($cues as $index => $cue) $srtCues[] = ['index' => $index + 1,
                    'start' => $this->formatSrt((int) $cue->start_ms), 'end' => $this->formatSrt((int) $cue->end_ms), 'text' => $cue->text];
                $text = $this->srt->render($srtCues);
                $result = app(SubtitleGenerationFilipinoWorkflowService::class)
                    ->saveIndependentCueDraft($lesson, $generation->uuid, $operationId, $text, (string) $cues[0]->cue_set_uuid);
                return ['generation_uuid' => $generation->uuid, 'language' => 'fil', 'cue_set_uuid' => $cues[0]->cue_set_uuid,
                    'source_english_version_uuid' => $cues[0]->sourceEnglishVersion?->uuid,
                    'operation_id' => $operationId, 'srt_text' => $text, 'cue_count' => $cues->count(),
                    'sha256' => hash('sha256', $text), 'status' => 'ready_for_review', 'draft' => $result];
            });
    }

    public function correctTiming(Lesson $lesson, string $generationUuid, string $cueUuid, string $language, int $startMs, int $endMs,
        int $expectedRevision, int $administratorId, ?string $note = null): array
    {
        if (!in_array($language, ['en', 'fil'], true) || $startMs < 0 || $endMs <= $startMs) throw new RuntimeException('Cue timing must be a nonnegative start and a later end.');
        return DB::transaction(function () use ($lesson, $generationUuid, $cueUuid, $language, $startMs, $endMs, $expectedRevision, $administratorId, $note): array {
            $eligible = $language === 'en' ? ['needs_timestamp_review', 'ready_for_review'] : ['english_approved'];
            return $this->generations->withLockedActiveGeneration($generationUuid, (int) $lesson->id, $eligible,
                function (SubtitleGeneration $generation) use ($cueUuid, $language, $startMs, $endMs, $expectedRevision, $administratorId, $note): array {
                    $cue = $generation->subtitleCues()->where('language', $language)->where('uuid', $cueUuid)->lockForUpdate()->firstOrFail();
                    if ($language === 'fil') $this->assertCurrentFilipinoCue($generation, $cue);
                    $latest = $cue->corrections()->lockForUpdate()->orderByDesc('revision')->first();
                    $revision = (int) ($latest?->revision ?? 0);
                    if ($revision !== $expectedRevision) throw new SubtitleCueConflictException($revision);
                    $lessonStart = $generation->expected_timeline_start_seconds !== null
                        ? (int) round((float) $generation->expected_timeline_start_seconds * 1000) : 0;
                    $lessonEnd = $generation->expected_timeline_end_seconds !== null
                        ? (int) round((float) $generation->expected_timeline_end_seconds * 1000)
                        : (int) round((float) $generation->chunks()->max(DB::raw('timeline_offset_seconds + duration_seconds')) * 1000);
                    if ($startMs < $lessonStart || $endMs > $lessonEnd) throw new RuntimeException('Cue timing exceeds the available lesson audio.');
                    $rules = config('subtitle_cues.rules', []);
                    if ($endMs - $startMs < (int) ($rules['min_duration_ms'] ?? 50)
                        || $endMs - $startMs > (int) ($rules['max_duration_ms'] ?? 15000)) throw new RuntimeException('Cue duration is outside the configured limits.');
                    $readingCps = mb_strlen(trim($cue->text), 'UTF-8') / (($endMs - $startMs) / 1000);
                    if ($readingCps > (int) ($rules['max_reading_cps'] ?? 50)) throw new RuntimeException('This cue exceeds the maximum reading speed.');
                    if (count(preg_split('/\R/u', trim($cue->text)) ?: []) > (int) ($rules['max_lines'] ?? 2)) throw new RuntimeException('A cue contains too many subtitle lines.');
                    $neighbors = $generation->subtitleCues()->where('language', $language)->where('cue_set_uuid', $cue->cue_set_uuid)
                        ->where('id', '!=', $cue->id)->orderBy('cue_order')->get(['cue_order', 'start_ms', 'end_ms']);
                    foreach ($neighbors as $neighbor) {
                        if ($neighbor->start_ms === null || $neighbor->end_ms === null) continue;
                        if (($neighbor->cue_order < $cue->cue_order && $startMs < $neighbor->end_ms)
                            || ($neighbor->cue_order > $cue->cue_order && $endMs > $neighbor->start_ms)) {
                            throw new RuntimeException('Cue timing overlaps or crosses a neighboring cue.');
                        }
                    }
                    if ($cue->start_ms === $startMs && $cue->end_ms === $endMs) return $this->cuePayload($cue, $revision);
                    SubtitleGenerationCueCorrection::query()->create([
                        'cue_id' => $cue->id, 'revision' => $revision + 1,
                        'previous_start_ms' => $cue->start_ms, 'previous_end_ms' => $cue->end_ms,
                        'start_ms' => $startMs, 'end_ms' => $endMs, 'corrected_by' => $administratorId,
                        'note' => $note, 'corrected_at' => now(),
                    ]);
                    $cue->update(['start_ms' => $startMs, 'end_ms' => $endMs, 'timing_status' => 'corrected']);
                    if ($language === 'en') {
                        $generation->update(['aggregate_srt_reference' => null, 'status' => 'needs_timestamp_review', 'completed_at' => null]);
                    } else {
                        $this->invalidateFilipinoCueAggregate($cue);
                    }
                    return $this->cuePayload($cue->fresh(), $revision + 1);
                });
        });
    }

    public function showCue(Lesson $lesson, string $uuid, string $cueUuid, string $language = 'en'): array
    {
        if (!in_array($language, ['en', 'fil'], true)) throw new RuntimeException('Unsupported subtitle cue language.');
        return $this->generations->withLockedActiveGeneration($uuid, (int) $lesson->id,
            $language === 'en' ? ['needs_timestamp_review', 'ready_for_review'] : ['english_approved'],
            function (SubtitleGeneration $generation) use ($cueUuid, $language): array {
                $cue = $generation->subtitleCues()->where('language', $language)->where('uuid', $cueUuid)
                    ->with(['chunks', 'corrections', 'sourceEnglishVersion', 'sourceTranslationOperation'])->firstOrFail();
                if ($language === 'fil') $this->assertCurrentFilipinoCue($generation, $cue);
                return ['generation_uuid' => $generation->uuid, 'status' => $generation->status,
                    'cue' => $this->cuePayload($cue, (int) ($cue->corrections->last()?->revision ?? 0))];
            });
    }

    public function history(Lesson $lesson, string $uuid, string $cueUuid, string $language = 'en'): array
    {
        return $this->generations->withLockedActiveGeneration($uuid, (int) $lesson->id,
            $language === 'en' ? ['needs_timestamp_review', 'ready_for_review'] : ['english_approved'], function (SubtitleGeneration $generation) use ($cueUuid, $language): array {
                $cue = $generation->subtitleCues()->where('language', $language)->where('uuid', $cueUuid)
                    ->with(['sourceEnglishVersion', 'sourceTranslationOperation'])->firstOrFail();
                if ($language === 'fil') $this->assertCurrentFilipinoCue($generation, $cue);
                return ['cue_uuid' => $cueUuid, 'history' => $cue->corrections()->with('administrator:id,name')->orderBy('revision')->get()
                    ->map(fn ($row) => ['revision' => $row->revision, 'previous_start_ms' => $row->previous_start_ms,
                        'previous_end_ms' => $row->previous_end_ms, 'start_ms' => $row->start_ms, 'end_ms' => $row->end_ms,
                        'corrected_at' => $row->corrected_at?->toIso8601String(), 'administrator' => $row->administrator?->name,
                        'note' => $row->note])->all()];
            });
    }

    public function aggregateEnglish(Lesson $lesson, string $uuid): array
    {
        return $this->generations->withLockedActiveGeneration($uuid, (int) $lesson->id, ['needs_timestamp_review', 'ready_for_review'], function (SubtitleGeneration $generation): array {
            $cues = $generation->subtitleCues()->where('language', 'en')->orderBy('cue_order')->get();
            $audioStartMs = $generation->expected_timeline_start_seconds === null ? null : (int) round((float) $generation->expected_timeline_start_seconds * 1000);
            $audioEndMs = $generation->expected_timeline_end_seconds === null ? null : (int) round((float) $generation->expected_timeline_end_seconds * 1000);
            $this->validateAll($cues->all(), $audioStartMs, $audioEndMs);
            $srtCues = [];
            foreach ($cues as $index => $cue) $srtCues[] = ['index' => $index + 1, 'start' => $this->formatSrt((int) $cue->start_ms),
                'end' => $this->formatSrt((int) $cue->end_ms), 'text' => $cue->text];
            $text = $this->srt->render($srtCues);
            $hash = hash('sha256', $text);
            $path = rtrim($generation->workspace_reference, '/\\').'/english-subtitles-'.$hash.'.srt';
            if (!Storage::disk('local')->put($path, $text)) throw new RuntimeException('The corrected English SRT could not be published.');
            $metadata = is_array($generation->validation_metadata) ? $generation->validation_metadata : [];
            $metadata['srt_sha256'] = $hash;
            $metadata['validation'] = array_merge($metadata['validation'] ?? [], ['all_chunks_succeeded' => true,
                'audio_coverage_contiguous' => true, 'chronological_words' => true, 'srt_cues_valid' => true]);
            $metadata['cue_validation'] = ['cue_count' => $cues->count(), 'corrected_count' => $cues->where('timing_status', 'corrected')->count(),
                'valid' => true, 'independent_of_word_timestamp_quality' => true];
            $generation->update(['aggregate_srt_reference' => $path, 'status' => 'ready_for_review', 'completed_at' => now(), 'validation_metadata' => $metadata]);
            return ['generation_uuid' => $generation->uuid, 'language' => 'en', 'srt_text' => $text, 'sha256' => $hash,
                'cue_count' => $cues->count(), 'status' => 'ready_for_review'];
        });
    }

    private function validateAll(array $cues, ?int $audioStartMs = null, ?int $audioEndMs = null): void
    {
        if ($cues === []) throw new RuntimeException('There are no cues to aggregate.');
        $previousEnd = null;
        foreach ($cues as $cue) {
            if (!is_int($cue->start_ms) || !is_int($cue->end_ms) || $cue->start_ms < 0 || $cue->end_ms <= $cue->start_ms) throw new RuntimeException("Cue {$cue->cue_order} needs valid timing before aggregation.");
            $duration = $cue->end_ms - $cue->start_ms;
            $rules = config('subtitle_cues.rules', []);
            if ($duration < (int) ($rules['min_duration_ms'] ?? 50) || $duration > (int) ($rules['max_duration_ms'] ?? 15000)) throw new RuntimeException("Cue {$cue->cue_order} duration is outside the configured range.");
            if (($audioStartMs !== null && $cue->start_ms < $audioStartMs) || ($audioEndMs !== null && $cue->end_ms > $audioEndMs)) throw new RuntimeException("Cue {$cue->cue_order} is outside the lesson audio range.");
            if ($previousEnd !== null && $cue->start_ms < $previousEnd) throw new RuntimeException("Cue {$cue->cue_order} overlaps the preceding cue.");
            if (count(preg_split('/\R/u', trim($cue->text)) ?: []) > (int) ($rules['max_lines'] ?? 2)) throw new RuntimeException("Cue {$cue->cue_order} exceeds the configured line limit.");
            foreach (preg_split('/\R/u', trim($cue->text)) ?: [] as $line) if (mb_strlen($line, 'UTF-8') > (int) ($rules['max_line_chars'] ?? 42)) throw new RuntimeException("Cue {$cue->cue_order} exceeds the configured subtitle line length.");
            $readingCps = mb_strlen(trim($cue->text), 'UTF-8') / ($duration / 1000);
            if ($readingCps > (int) ($rules['max_reading_cps'] ?? 50)) throw new RuntimeException("Cue {$cue->cue_order} exceeds the configured maximum reading speed.");
            $previousEnd = $cue->end_ms;
        }
    }

    private function payload(SubtitleGeneration $generation, array $cues): array
    {
        $items = array_map(fn (SubtitleGenerationCue $cue): array => $this->cuePayload($cue, (int) ($cue->corrections->last()?->revision ?? 0)), $cues);
        return ['generation_uuid' => $generation->uuid, 'status' => $generation->status, 'language' => $items[0]['language'] ?? 'en',
            'cues' => $items, 'progress' => ['total' => count($items), 'corrected' => count(array_filter($items, fn ($item) => $item['correction_status'] === 'corrected')),
                'needs_review' => count(array_filter($items, fn ($item) => !$item['validation']['valid']))]];
    }

    private function cuePayload(SubtitleGenerationCue $cue, int $revision): array
    {
        $start = $cue->start_ms;
        $end = $cue->end_ms;
        $duration = is_int($start) && is_int($end) ? $end - $start : null;
        $lineCount = count(preg_split('/\R/u', trim($cue->text)) ?: []);
        $rules = config('subtitle_cues.rules', []);
        $readingCps = $duration !== null && $duration > 0 ? mb_strlen(trim($cue->text), 'UTF-8') / ($duration / 1000) : null;
        $readable = $readingCps !== null && $readingCps <= (int) ($rules['max_reading_cps'] ?? 50);
        $valid = $start !== null && $end !== null && $start >= 0 && $duration !== null
            && $duration >= (int) ($rules['min_duration_ms'] ?? 50)
            && $duration <= (int) ($rules['max_duration_ms'] ?? 15000)
            && $lineCount <= (int) ($rules['max_lines'] ?? 2) && $readable;

        $sources = $cue->relationLoaded('chunks') ? $cue->chunks->map(fn ($chunk): array => [
            'chunk_index' => (int) $chunk->chunk_index,
            'source_start_word_index' => $chunk->pivot->source_start_word_index === null ? null : (int) $chunk->pivot->source_start_word_index,
            'source_end_word_index' => $chunk->pivot->source_end_word_index === null ? null : (int) $chunk->pivot->source_end_word_index,
        ])->values()->all() : [];

        $cue->loadMissing(['sourceEnglishVersion', 'sourceTranslationOperation']);
        return ['id' => $cue->uuid, 'generation_uuid' => $cue->generation?->uuid, 'cue_set_uuid' => $cue->cue_set_uuid,
            'language' => $cue->language, 'order' => (int) $cue->cue_order, 'text' => $cue->text,
            'start_ms' => $cue->start_ms, 'end_ms' => $cue->end_ms,
            'original_start_ms' => $cue->original_start_ms, 'original_end_ms' => $cue->original_end_ms,
            'source_english_version_uuid' => $cue->sourceEnglishVersion?->uuid,
            'source_translation_operation_id' => $cue->source_translation_operation_id === null ? null : (int) $cue->source_translation_operation_id,
            'correction_status' => $revision > 0 ? 'corrected' : 'pending', 'validation_status' => $valid ? 'valid' : 'needs_review',
            'revision' => $revision, 'source_chunks' => array_values(array_unique(array_column($sources, 'chunk_index'))),
            'sources' => $sources,
            'validation' => ['valid' => $valid, 'duration_ms' => $duration, 'line_count' => $lineCount,
                'within_duration_limits' => $duration !== null && $duration >= (int) ($rules['min_duration_ms'] ?? 50)
                    && $duration <= (int) ($rules['max_duration_ms'] ?? 15000),
                'within_two_lines' => $lineCount <= (int) ($rules['max_lines'] ?? 2), 'reading_speed_acceptable' => $readable,
                'reading_speed_cps' => $readingCps, 'maximum_reading_cps' => (int) ($rules['max_reading_cps'] ?? 50),
                'warnings' => $valid ? [] : ['Cue timing or readability requires review.']]];
    }

    private function formatSrt(int $milliseconds): string
    {
        $hours = intdiv($milliseconds, 3_600_000); $minutes = intdiv($milliseconds % 3_600_000, 60_000);
        $seconds = intdiv($milliseconds % 60_000, 1000); $millis = $milliseconds % 1000;
        return sprintf('%02d:%02d:%02d,%03d', $hours, $minutes, $seconds, $millis);
    }

    private function assertCurrentFilipinoCue(SubtitleGeneration $generation, SubtitleGenerationCue $cue): void
    {
        if ($cue->source_english_version_id === null || $cue->source_translation_operation_id === null) {
            throw new RuntimeException('The Filipino cue set is missing translation provenance.');
        }
        $source = SubtitleGenerationEnglishVersion::query()->whereKey($cue->source_english_version_id)
            ->where('generation_id', $generation->id)->lockForUpdate()->firstOrFail();
        $currentSourceId = $generation->englishVersions()->reorder()->orderByDesc('version_number')->value('id');
        if ((int) $source->id !== (int) $currentSourceId) throw new RuntimeException('This Filipino cue set uses an outdated English approval.');
        $operation = AiOperationUsage::query()->whereKey($cue->source_translation_operation_id)
            ->where('lesson_id', $generation->lesson_id)->where('service', 'translation')->where('status', 'succeeded')
            ->lockForUpdate()->firstOrFail();
        $this->assertTranslationSource($operation, $generation, $source->uuid);
    }

    private function assertTranslationSource(?AiOperationUsage $operation, SubtitleGeneration $generation, ?string $sourceUuid): void
    {
        $result = $operation && is_array($operation->result) ? $operation->result : [];
        if (!$operation || $operation->status !== 'succeeded' || $operation->service !== 'translation'
            || (int) $operation->lesson_id !== (int) $generation->lesson_id
            || ($result['generation_uuid'] ?? null) !== $generation->uuid
            || !is_string($sourceUuid) || ($result['source_english_version_uuid'] ?? null) !== $sourceUuid) {
            throw new RuntimeException('The Filipino translation no longer matches this generation and approved English source.');
        }
    }

    private function invalidateFilipinoCueAggregate(SubtitleGenerationCue $cue): void
    {
        if ($cue->source_translation_operation_id === null) return;
        $operation = AiOperationUsage::query()->whereKey($cue->source_translation_operation_id)->lockForUpdate()->first();
        if (!$operation) return;
        $result = is_array($operation->result) ? $operation->result : [];
        unset($result['subtitle_cue_aggregation']);
        $result['approval_statuses']['fil'] = 'pending_review';
        $result['subtitle_cue_aggregation_invalidated_at'] = now()->toIso8601String();
        $operation->update(['result' => $result]);
    }

    private function filipinoAggregateReady(SubtitleGeneration $generation, SubtitleGenerationCue $cue): bool
    {
        $operation = AiOperationUsage::query()->whereKey($cue->source_translation_operation_id)->first();
        $aggregation = $operation?->result['subtitle_cue_aggregation'] ?? null;
        return is_array($aggregation) && ($aggregation['cue_set_uuid'] ?? null) === $cue->cue_set_uuid
            && ($aggregation['source_english_version_uuid'] ?? null) === $cue->sourceEnglishVersion?->uuid
            && (int) $operation->lesson_id === (int) $generation->lesson_id;
    }

    private function deduplicateOverlaps(array $chunks, array $words): array
    {
        $byChunk = [];
        foreach ($words as $word) $byChunk[$word['chunk_index']][] = $word;
        $drop = [];
        for ($i = 0; $i + 1 < count($chunks); $i++) {
            $leftChunk = $chunks[$i]; $rightChunk = $chunks[$i + 1];
            $overlapStart = max((float) $leftChunk->timeline_offset_seconds, (float) $rightChunk->timeline_offset_seconds);
            $overlapEnd = min((float) $leftChunk->timeline_offset_seconds + (float) $leftChunk->duration_seconds,
                (float) $rightChunk->timeline_offset_seconds + (float) $rightChunk->duration_seconds);
            if ($overlapEnd <= $overlapStart) continue;
            $left = array_values(array_filter($byChunk[$leftChunk->chunk_index] ?? [], fn ($word) => $word['start_ms'] !== null && $word['end_ms'] !== null && $word['end_ms'] / 1000 > $overlapStart && $word['start_ms'] / 1000 < $overlapEnd));
            $right = array_values(array_filter($byChunk[$rightChunk->chunk_index] ?? [], fn ($word) => $word['start_ms'] !== null && $word['end_ms'] !== null && $word['end_ms'] / 1000 > $overlapStart && $word['start_ms'] / 1000 < $overlapEnd));
            $used = [];
            foreach ($right as $r) foreach ($left as $l) {
                $same = mb_strtolower(preg_replace('/[^\pL\pN]+/u', '', $l['text']) ?? '', 'UTF-8') === mb_strtolower(preg_replace('/[^\pL\pN]+/u', '', $r['text']) ?? '', 'UTF-8');
                $intersection = min($l['end_ms'], $r['end_ms']) - max($l['start_ms'], $r['start_ms']);
                $shorter = min($l['end_ms'] - $l['start_ms'], $r['end_ms'] - $r['start_ms']);
                if ($same && $shorter > 0 && $intersection >= $shorter * 0.5) { $drop[$r['chunk_id'].':'.$r['source_word_index']] = true; break; }
            }
        }
        return array_values(array_filter($words, fn ($word) => !isset($drop[$word['chunk_id'].':'.$word['source_word_index']])));
    }
}
