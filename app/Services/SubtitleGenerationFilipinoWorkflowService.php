<?php

namespace App\Services;

use App\Models\AiOperationUsage;
use App\Models\Lesson;
use App\Models\SubtitleGeneration;
use App\Models\SubtitleGenerationEnglishVersion;
use App\Models\SubtitleGenerationFilipinoVersion;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

/** Generation-scoped Filipino drafts and immutable approvals. */
class SubtitleGenerationFilipinoWorkflowService
{
    public function __construct(private readonly SubtitleGenerationService $generations, private readonly SubtitleSrtCueService $cues) {}

    public function queue(Lesson $lesson, string $generationUuid, string $englishVersionUuid, AiOperationService $operations): array
    {
        return $this->generations->withLockedActiveGeneration($generationUuid, (int) $lesson->id, ['english_approved'], function (SubtitleGeneration $generation) use ($englishVersionUuid, $operations, $lesson): array {
            $source = $this->lockCurrentEnglish($generation, $englishVersionUuid);
            [$srt, $cues] = $this->readEnglish($generation, $source);
            $assignment = $operations->assigned('translation')['integration'];
            if (!in_array(mb_strtolower((string) $assignment->target_language), ['fil', 'fil-ph', 'filipino'], true)) {
                throw new RuntimeException('Set the translation assignment target language to Filipino before queueing subtitles.');
            }
            $configHash = substr(hash('sha256', implode('|', [$assignment->ai_integration_id, $assignment->model, $assignment->target_language])), 0, 14);
            $key = 'genfil-'.$generation->uuid.'-'.substr(hash('sha256', $source->uuid), 0, 20).'-'.$configHash;
            return $operations->queueGenerationSubtitleCueTranslation($cues, [
                'generation_uuid' => $generation->uuid,
                'source_english_version_uuid' => $source->uuid,
                'source_english_version_id' => $source->id,
                'source_english_srt_sha256' => $source->sha256,
            ], $key, (int) $lesson->id);
        });
    }

    /** Called before an asynchronous provider request. */
    public function assertOperationCurrent(AiOperationUsage $operation): void
    {
        $result = is_array($operation->result) ? $operation->result : [];
        $generationUuid = $result['generation_uuid'] ?? null;
        $englishUuid = $result['source_english_version_uuid'] ?? null;
        if (!is_string($generationUuid) || !is_string($englishUuid)) throw new RuntimeException('The generation Filipino translation source is missing.');
        $this->generations->withLockedActiveGeneration($generationUuid, (int) $operation->lesson_id, ['english_approved'], function (SubtitleGeneration $generation) use ($englishUuid, $operation): void {
            $this->lockCurrentEnglish($generation, $englishUuid);
            $locked = AiOperationUsage::query()->whereKey($operation->id)->lockForUpdate()->firstOrFail();
            $this->assertOperationSource($locked, $generation, $englishUuid);
        });
    }

    /** Publish translated provider results only after rechecking freshness under locks. */
    public function publishProviderResult(AiOperationUsage $operation): void
    {
        $result = is_array($operation->result) ? $operation->result : [];
        $generationUuid = $result['generation_uuid'] ?? null;
        $englishUuid = $result['source_english_version_uuid'] ?? null;
        if (!is_string($generationUuid) || !is_string($englishUuid)) throw new RuntimeException('The generation Filipino translation source is missing.');
        $this->generations->withLockedActiveGeneration($generationUuid, (int) $operation->lesson_id, ['english_approved'], function (SubtitleGeneration $generation) use ($englishUuid, $operation): void {
            $source = $this->lockCurrentEnglish($generation, $englishUuid);
            [$englishSrt, $englishCues] = $this->readEnglish($generation, $source);
            $locked = AiOperationUsage::query()->whereKey($operation->id)->lockForUpdate()->firstOrFail();
            $this->assertOperationSource($locked, $generation, $englishUuid);
            $result = is_array($locked->result) ? $locked->result : [];
            $translated = $result['translated_cues'] ?? null;
            if (!is_array($translated)) throw new RuntimeException('The translation provider returned no cue-preserving result.');
            $translatedCues = $this->cues->withTranslatedText($englishCues, $translated);
            $srt = $this->cues->render($translatedCues);
            $path = rtrim($generation->workspace_reference, '/\\').'/filipino-drafts/'.$locked->id.'.srt';
            $this->assertConfined($path, $generation->workspace_reference);
            if (!Storage::disk('local')->put($path, $srt)) throw new RuntimeException('The Filipino SRT draft could not be saved in the generation workspace.');
            $result['generation_uuid'] = $generation->uuid;
            $result['source_english_version_uuid'] = $source->uuid;
            $result['source_english_version_id'] = $source->id;
            $result['source_english_srt_sha256'] = $source->sha256;
            $result['translated_cues'] = $translatedCues;
            $result['subtitle_draft'] = ['text' => implode("\n", array_column($translatedCues, 'text')), 'cues' => $translatedCues,
                'srt_path' => $path, 'srt_sha256' => hash('sha256', $srt)];
            $result['approval_statuses']['fil'] = 'pending_review';
            $locked->update(['result' => $result]);
        });
    }

    public function review(Lesson $lesson, string $generationUuid, int $operationId): array
    {
        return $this->withOperation($lesson, $generationUuid, $operationId, function (SubtitleGeneration $generation, SubtitleGenerationEnglishVersion $source, AiOperationUsage $operation): array {
            $draft = $this->draftContents($generation, $operation);
            return ['generation_uuid' => $generation->uuid, 'operation_id' => $operation->id,
                'source_english_version_uuid' => $source->uuid, 'status' => $operation->status,
                'srt_text' => $draft, 'cues' => $this->cues->parse($draft),
                'cue_editor_active' => \App\Models\SubtitleGenerationCue::query()->where('generation_id', $generation->id)
                    ->where('language', 'fil')->where('source_translation_operation_id', $operation->id)->exists(),
                'cue_aggregate_ready' => isset($operation->result['subtitle_cue_aggregation']),
                'approved' => ($operation->result['approval_statuses']['fil'] ?? null) === 'approved'];
        });
    }

    public function saveDraft(Lesson $lesson, string $generationUuid, int $operationId, string $contents): array
    {
        return $this->withOperation($lesson, $generationUuid, $operationId, function (SubtitleGeneration $generation, SubtitleGenerationEnglishVersion $source, AiOperationUsage $operation) use ($contents): array {
            if (\App\Models\SubtitleGenerationCue::query()->where('generation_id', $generation->id)->where('language', 'fil')
                ->where('source_translation_operation_id', $operation->id)->exists()) {
                throw new RuntimeException('This translation is using Filipino cue timing. Edit or approve it through the cue editor.');
            }
            [, $sourceCues] = $this->readEnglish($generation, $source);
            $candidate = $this->validateCandidate($contents, $sourceCues);
            $path = rtrim($generation->workspace_reference, '/\\').'/filipino-drafts/'.$operation->id.'.srt';
            $this->assertConfined($path, $generation->workspace_reference);
            if (!Storage::disk('local')->put($path, $contents)) throw new RuntimeException('The Filipino SRT draft could not be saved privately.');
            $result = is_array($operation->result) ? $operation->result : [];
            $result['translated_cues'] = $candidate;
            $result['subtitle_draft'] = ['text' => implode("\n", array_column($candidate, 'text')), 'cues' => $candidate,
                'srt_path' => $path, 'srt_sha256' => hash('sha256', $contents), 'updated_at' => now()->toIso8601String()];
            $result['approval_statuses']['fil'] = 'pending_review';
            $operation->update(['result' => $result]);
            return ['operation_id' => $operation->id, 'cues' => $candidate];
        });
    }

    /** Save only an SRT produced by the active, source-linked Filipino cue set. */
    public function saveIndependentCueDraft(Lesson $lesson, string $generationUuid, int $operationId, string $contents, string $cueSetUuid): array
    {
        return $this->withOperation($lesson, $generationUuid, $operationId,
            function (SubtitleGeneration $generation, SubtitleGenerationEnglishVersion $source, AiOperationUsage $operation) use ($contents, $cueSetUuid): array {
                $set = \App\Models\SubtitleGenerationCue::query()->where('generation_id', $generation->id)->where('language', 'fil')
                    ->where('cue_set_uuid', $cueSetUuid)->where('source_english_version_id', $source->id)
                    ->where('source_translation_operation_id', $operation->id)->orderBy('cue_order')->get();
                if ($set->isEmpty()) throw new RuntimeException('The Filipino cue set does not belong to this approved source and translation.');
                $candidate = $this->validateIndependentCueSrt($generation, $contents);
                $this->assertCandidateMatchesCueSet($candidate, $set->all());
                $hash = hash('sha256', $contents);
                $path = rtrim($generation->workspace_reference, '/\\').'/filipino-drafts/'.$operation->id.'-cue-'.$hash.'.srt';
                $this->assertConfined($path, $generation->workspace_reference);
                if (!Storage::disk('local')->exists($path) && !Storage::disk('local')->put($path, $contents)) {
                    throw new RuntimeException('The Filipino cue aggregate could not be saved privately.');
                }
                $result = is_array($operation->result) ? $operation->result : [];
                $result['subtitle_draft'] = ['text' => implode("\n", array_column($candidate, 'text')), 'cues' => $candidate,
                    'srt_path' => $path, 'srt_sha256' => $hash, 'updated_at' => now()->toIso8601String()];
                $result['subtitle_cue_aggregation'] = ['cue_set_uuid' => $cueSetUuid,
                    'source_english_version_uuid' => $source->uuid, 'sha256' => $hash, 'artifact_reference' => $path,
                    'cue_count' => count($candidate), 'aggregated_at' => now()->toIso8601String()];
                $result['approval_statuses']['fil'] = 'pending_review';
                $operation->update(['result' => $result]);
                return ['operation_id' => $operation->id, 'cue_set_uuid' => $cueSetUuid, 'sha256' => $hash, 'path' => $path];
            });
    }

    public function approve(Lesson $lesson, string $generationUuid, int $operationId, int $adminId, ?UploadedFile $upload = null, ?string $srtText = null): array
    {
        if ($upload && (strtolower($upload->getClientOriginalExtension()) !== 'srt' || $upload->getSize() > 5 * 1024 * 1024)) throw new RuntimeException('Upload an SRT file no larger than 5 MB.');
        $submitted = $upload ? @file_get_contents($upload->getRealPath()) : $srtText;
        if ($upload && !is_string($submitted)) throw new RuntimeException('The uploaded Filipino SRT could not be read.');
        return $this->withOperation($lesson, $generationUuid, $operationId, function (SubtitleGeneration $generation, SubtitleGenerationEnglishVersion $source, AiOperationUsage $operation) use ($adminId, $submitted): array {
            [$englishSrt, $englishCues] = $this->readEnglish($generation, $source);
            $contents = $submitted ?? $this->draftContents($generation, $operation);
            $hasCueSet = \App\Models\SubtitleGenerationCue::query()->where('generation_id', $generation->id)->where('language', 'fil')
                ->where('source_translation_operation_id', $operation->id)->exists();
            if ($hasCueSet) {
                $aggregation = $operation->result['subtitle_cue_aggregation'] ?? null;
                if (!is_array($aggregation) || ($aggregation['source_english_version_uuid'] ?? null) !== $source->uuid
                    || !is_string($aggregation['sha256'] ?? null) || !hash_equals($aggregation['sha256'], hash('sha256', $contents))) {
                    throw new RuntimeException('Finish timing and aggregate the current Filipino cue set before approval.');
                }
                $candidate = $this->validateIndependentCueSrt($generation, $contents);
                $set = \App\Models\SubtitleGenerationCue::query()->where('generation_id', $generation->id)->where('language', 'fil')
                    ->where('cue_set_uuid', $aggregation['cue_set_uuid'] ?? null)->where('source_english_version_id', $source->id)
                    ->where('source_translation_operation_id', $operation->id)->orderBy('cue_order')->get();
                $this->assertCandidateMatchesCueSet($candidate, $set->all());
            } else {
                $candidate = $this->validateCandidate($contents, $englishCues);
            }
            $hash = hash('sha256', $contents);
            $existing = $generation->filipinoVersions()->where('source_english_version_id', $source->id)->where('sha256', $hash)->first();
            if ($existing) {
                $this->assertVersionIntegrity($generation, $existing);
                $this->setApprovedDraft($generation, $operation, $contents, $candidate, $existing->uuid);
                return $this->versionPayload($existing);
            }
            $uuid = (string) Str::uuid();
            $number = ((int) $generation->filipinoVersions()->max('version_number')) + 1;
            $path = rtrim($generation->workspace_reference, '/\\').'/filipino-approved/'.$uuid.'.srt';
            $this->assertConfined($path, $generation->workspace_reference);
            if (!Storage::disk('local')->put($path, $contents)) throw new RuntimeException('The approved Filipino SRT could not be saved privately.');
            $version = SubtitleGenerationFilipinoVersion::query()->create([
                'uuid' => $uuid, 'generation_id' => $generation->id, 'lesson_id' => $generation->lesson_id,
                'source_english_version_id' => $source->id, 'ai_operation_usage_id' => $operation->id,
                'version_number' => $number, 'artifact_reference' => $path, 'sha256' => $hash,
                'approved_by' => $adminId, 'approved_at' => now(),
            ]);
            $this->setApprovedDraft($generation, $operation, $contents, $candidate, $uuid);
            return $this->versionPayload($version);
        });
    }

    public function approvedVersion(Lesson $lesson, string $generationUuid, string $versionUuid): array
    {
        $generation = SubtitleGeneration::query()->where('lesson_id', $lesson->id)->where('uuid', $generationUuid)->firstOrFail();
        $version = $generation->filipinoVersions()->where('uuid', $versionUuid)->firstOrFail();
        $this->assertVersionIntegrity($generation, $version);
        return $this->versionPayload($version);
    }

    public function currentApprovedVersionForLesson(Lesson $lesson): ?array
    {
        $uuid = $lesson->active_subtitle_generation_uuid;
        if (!is_string($uuid)) return null;
        $generation = SubtitleGeneration::query()->where('lesson_id', $lesson->id)->where('uuid', $uuid)->where('status', 'english_approved')->first();
        if (!$generation) return null;
        $version = SubtitleGenerationFilipinoVersion::query()->where('generation_id', $generation->id)->orderByDesc('approved_at')->orderByDesc('version_number')->first();
        if (!$version) return null;
        try {
            $source = $version->sourceEnglishVersion;
            $currentEnglishUuid = SubtitleGenerationEnglishVersion::query()->where('generation_id', $generation->id)->orderByDesc('version_number')->value('uuid');
            if (!$source || $source->uuid !== $currentEnglishUuid) return null;
            $this->assertVersionIntegrity($generation, $version);
            return ['generation' => $generation, 'version' => $this->versionPayload($version)];
        } catch (RuntimeException) { return null; }
    }

    private function withOperation(Lesson $lesson, string $generationUuid, int $operationId, callable $callback): mixed
    {
        return $this->generations->withLockedActiveGeneration($generationUuid, (int) $lesson->id, ['english_approved'], function (SubtitleGeneration $generation) use ($operationId, $callback): mixed {
            $resultRef = AiOperationUsage::query()->whereKey($operationId)->firstOrFail();
            $englishUuid = $resultRef->result['source_english_version_uuid'] ?? null;
            if (!is_string($englishUuid)) throw new RuntimeException('The translation does not identify its approved English source.');
            $source = $this->lockCurrentEnglish($generation, $englishUuid);
            $operation = AiOperationUsage::query()->whereKey($operationId)->where('lesson_id', $generation->lesson_id)->where('service', 'translation')->lockForUpdate()->firstOrFail();
            $this->assertOperationSource($operation, $generation, $englishUuid);
            if ($operation->status !== 'succeeded') throw new RuntimeException('Wait for a completed Filipino translation before review or approval.');
            return $callback($generation, $source, $operation);
        });
    }

    private function lockCurrentEnglish(SubtitleGeneration $generation, string $uuid): SubtitleGenerationEnglishVersion
    {
        $source = SubtitleGenerationEnglishVersion::query()->where('generation_id', $generation->id)->where('uuid', $uuid)->lockForUpdate()->firstOrFail();
        $currentId = SubtitleGenerationEnglishVersion::query()->where('generation_id', $generation->id)->orderByDesc('version_number')->value('id');
        if ((int) $currentId !== (int) $source->id) throw new RuntimeException('This English subtitle version has been superseded.');
        $this->readEnglish($generation, $source);
        return $source;
    }

    private function readEnglish(SubtitleGeneration $generation, SubtitleGenerationEnglishVersion $source): array
    {
        $this->assertConfined($source->artifact_reference, $generation->workspace_reference);
        $disk = Storage::disk('local');
        if (!$disk->exists($source->artifact_reference)) throw new RuntimeException('The approved English SRT is unavailable.');
        $srt = $disk->get($source->artifact_reference);
        if (!hash_equals($source->sha256, hash('sha256', $srt))) throw new RuntimeException('The approved English SRT failed its integrity check.');
        return [$srt, $this->cues->parse($srt)];
    }

    private function assertOperationSource(AiOperationUsage $operation, SubtitleGeneration $generation, string $englishUuid): void
    {
        $result = is_array($operation->result) ? $operation->result : [];
        if ((int) $operation->lesson_id !== (int) $generation->lesson_id || ($result['generation_uuid'] ?? null) !== $generation->uuid
            || ($result['source_english_version_uuid'] ?? null) !== $englishUuid) throw new RuntimeException('This translation belongs to a different subtitle source.');
    }

    private function draftContents(SubtitleGeneration $generation, AiOperationUsage $operation): string
    {
        $draft = $operation->result['subtitle_draft'] ?? [];
        $path = $draft['srt_path'] ?? null;
        if (!is_string($path)) throw new RuntimeException('The complete Filipino SRT draft is unavailable.');
        $this->assertConfined($path, $generation->workspace_reference);
        $disk = Storage::disk('local');
        if (!$disk->exists($path)) throw new RuntimeException('The Filipino SRT draft is unavailable.');
        $srt = $disk->get($path);
        if (!is_string($draft['srt_sha256'] ?? null) || !hash_equals($draft['srt_sha256'], hash('sha256', $srt))) throw new RuntimeException('The Filipino SRT draft failed its integrity check.');
        return $srt;
    }

    private function validateCandidate(string $contents, array $sourceCues): array
    {
        if (strlen($contents) > 5 * 1024 * 1024 || !mb_check_encoding($contents, 'UTF-8')) throw new RuntimeException('The Filipino SRT must be valid UTF-8 and no larger than 5 MB.');
        $candidate = $this->cues->parse($contents);
        $this->cues->assertSameTiming($sourceCues, $candidate);
        return $candidate;
    }

    private function validateIndependentCueSrt(SubtitleGeneration $generation, string $contents): array
    {
        if (strlen($contents) > 5 * 1024 * 1024 || !mb_check_encoding($contents, 'UTF-8')) {
            throw new RuntimeException('The Filipino SRT must be valid UTF-8 and no larger than 5 MB.');
        }
        if ($generation->expected_timeline_start_seconds === null || $generation->expected_timeline_end_seconds === null) {
            throw new RuntimeException('The generation has no validated audio bounds for Filipino cue approval.');
        }
        $cues = $this->cues->parse($contents);
        $rules = config('subtitle_cues.rules', []);
        $audioStart = (int) round((float) $generation->expected_timeline_start_seconds * 1000);
        $audioEnd = (int) round((float) $generation->expected_timeline_end_seconds * 1000);
        $previousEnd = null;
        foreach ($cues as $position => $cue) {
            $start = $this->toMilliseconds($cue['start']);
            $end = $this->toMilliseconds($cue['end']);
            $duration = $end - $start;
            $lines = preg_split('/\R/u', trim($cue['text'])) ?: [];
            if ((int) $cue['index'] !== $position + 1) throw new RuntimeException('Filipino cue indexes must be contiguous and ordered.');
            if ($start < $audioStart || $end > $audioEnd) throw new RuntimeException('A Filipino cue is outside the lesson audio range.');
            if ($duration < (int) ($rules['min_duration_ms'] ?? 50) || $duration > (int) ($rules['max_duration_ms'] ?? 15000)) {
                throw new RuntimeException('A Filipino cue duration is outside the configured limits.');
            }
            if ($previousEnd !== null && $start < $previousEnd) throw new RuntimeException('Filipino cues overlap or are out of order.');
            if (count($lines) > (int) ($rules['max_lines'] ?? 2)) throw new RuntimeException('A Filipino cue exceeds the configured line count.');
            foreach ($lines as $line) if (mb_strlen($line, 'UTF-8') > (int) ($rules['max_line_chars'] ?? 42)) {
                throw new RuntimeException('A Filipino subtitle line exceeds the configured length.');
            }
            $readingCps = mb_strlen(trim($cue['text']), 'UTF-8') / ($duration / 1000);
            if ($readingCps > (int) ($rules['max_reading_cps'] ?? 50)) {
                throw new RuntimeException('A Filipino cue exceeds the configured maximum reading speed.');
            }
            $previousEnd = $end;
        }
        return $cues;
    }

    private function assertCandidateMatchesCueSet(array $candidate, array $set): void
    {
        if ($set === [] || count($candidate) !== count($set)) {
            throw new RuntimeException('The Filipino SRT cue count differs from its validated cue set.');
        }
        foreach ($candidate as $index => $cue) {
            $sourceCue = $set[$index];
            if ((int) $cue['index'] !== (int) $sourceCue->cue_order || $cue['text'] !== $sourceCue->text
                || $this->toMilliseconds($cue['start']) !== (int) $sourceCue->start_ms
                || $this->toMilliseconds($cue['end']) !== (int) $sourceCue->end_ms) {
                throw new RuntimeException('The Filipino SRT must match the corrected text and timing of every cue.');
            }
        }
    }

    private function toMilliseconds(string $timestamp): int
    {
        if (!preg_match('/^(\d{2,}):(\d{2}):(\d{2}),(\d{3})$/', $timestamp, $matches)) {
            throw new RuntimeException('A Filipino SRT timestamp is invalid.');
        }
        if ((int) $matches[2] > 59 || (int) $matches[3] > 59) throw new RuntimeException('A Filipino SRT timestamp is invalid.');
        return (((int) $matches[1] * 60 + (int) $matches[2]) * 60 + (int) $matches[3]) * 1000 + (int) $matches[4];
    }

    private function setApprovedDraft(SubtitleGeneration $generation, AiOperationUsage $operation, string $contents, array $cues, string $versionUuid): void
    {
        $path = rtrim($generation->workspace_reference, '/\\').'/filipino-drafts/'.$operation->id.'.srt';
        $this->assertConfined($path, $generation->workspace_reference);
        if (!Storage::disk('local')->put($path, $contents)) throw new RuntimeException('The approved Filipino SRT draft could not be preserved privately.');
        $result = is_array($operation->result) ? $operation->result : [];
        $result['translated_cues'] = $cues;
        $result['subtitle_draft'] = ['text' => implode("\n", array_column($cues, 'text')), 'cues' => $cues,
            'srt_path' => $path, 'srt_sha256' => hash('sha256', $contents), 'updated_at' => now()->toIso8601String()];
        $result['approval_statuses']['fil'] = 'approved';
        $result['approved_filipino_version_uuid'] = $versionUuid;
        $operation->update(['result' => $result]);
    }

    private function assertVersionIntegrity(SubtitleGeneration $generation, SubtitleGenerationFilipinoVersion $version): void
    {
        $disk = Storage::disk('local');
        $this->assertConfined($version->artifact_reference, $generation->workspace_reference);
        if ((int) $version->generation_id !== (int) $generation->id || (int) $version->lesson_id !== (int) $generation->lesson_id
            || !$disk->exists($version->artifact_reference) || !hash_equals($version->sha256, hash('sha256', $disk->get($version->artifact_reference)))) throw new RuntimeException('The approved Filipino subtitle version failed its integrity check.');
    }

    private function versionPayload(SubtitleGenerationFilipinoVersion $version): array
    {
        return ['version_id' => $version->uuid, 'version_number' => (int) $version->version_number, 'generation_uuid' => $version->generation?->uuid,
            'source_english_version_uuid' => $version->sourceEnglishVersion?->uuid, 'path' => $version->artifact_reference,
            'sha256' => $version->sha256, 'approved_at' => $version->approved_at?->toIso8601String(), 'language' => 'fil'];
    }

    private function assertConfined(string $path, string $workspace): void
    {
        $prefix = rtrim($workspace, '/\\').'/';
        if ($path === '' || str_starts_with($path, '/') || str_contains($path, '\\') || !str_starts_with($path, $prefix)) throw new RuntimeException('The subtitle artifact is outside its private generation workspace.');
        foreach (explode('/', substr($path, strlen($prefix))) as $segment) if (in_array($segment, ['', '.', '..'], true)) throw new RuntimeException('The subtitle artifact path is invalid.');
    }
}
