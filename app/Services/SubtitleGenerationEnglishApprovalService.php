<?php

namespace App\Services;

use App\Models\Lesson;
use App\Models\SubtitleGeneration;
use App\Models\SubtitleGenerationEnglishVersion;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

/** Review and immutable approval versions for the generation's validated aggregate SRT. */
class SubtitleGenerationEnglishApprovalService
{
    public function __construct(
        private readonly SubtitleGenerationService $generations,
        private readonly SubtitleSrtCueService $cues,
    ) {}

    public function review(Lesson $lesson, string $generationUuid): array
    {
        return $this->generations->withLockedActiveGeneration($generationUuid, (int) $lesson->id, ['ready_for_review'],
            function (SubtitleGeneration $generation): array {
                [$baseline, $baselineCues, $hash] = $this->baseline($generation);
                return [
                    'lesson_id' => (int) $generation->lesson_id,
                    'generation_uuid' => $generation->uuid,
                    'status' => $generation->status,
                    'srt_text' => $baseline,
                    'draft_srt_text' => $this->readDraft($generation) ?? $baseline,
                    'cue_count' => count($baselineCues),
                    'baseline_sha256' => $hash,
                ];
            });
    }

    public function saveDraft(Lesson $lesson, string $generationUuid, string $contents): array
    {
        return $this->generations->withLockedActiveGeneration($generationUuid, (int) $lesson->id, ['ready_for_review'],
            function (SubtitleGeneration $generation) use ($contents): array {
                [, $baselineCues] = $this->baseline($generation);
                $candidateCues = $this->validateCandidate($contents, $baselineCues);
                $path = rtrim($generation->workspace_reference, '/\\').'/english-review-draft.srt';
                if (!$this->confined($path, $generation->workspace_reference)
                    || !Storage::disk('local')->put($path, $contents)) {
                    throw new RuntimeException('The English review draft could not be saved in the generation workspace.');
                }
                $metadata = is_array($generation->validation_metadata) ? $generation->validation_metadata : [];
                $metadata['english_review_draft'] = [
                    'artifact_reference' => $path,
                    'sha256' => hash('sha256', $contents),
                    'cue_count' => count($candidateCues),
                    'saved_at' => now()->toIso8601String(),
                ];
                $generation->update(['validation_metadata' => $metadata]);
                return ['generation_uuid' => $generation->uuid, 'saved_at' => $metadata['english_review_draft']['saved_at']];
            });
    }

    public function approve(
        Lesson $lesson,
        string $generationUuid,
        int $adminId,
        ?UploadedFile $upload = null,
        ?string $srtText = null,
    ): array {
        if ($upload && (strtolower($upload->getClientOriginalExtension()) !== 'srt' || $upload->getSize() > 5 * 1024 * 1024)) {
            throw new RuntimeException('Upload an SRT file no larger than 5 MB.');
        }
        $submitted = $upload ? @file_get_contents($upload->getRealPath()) : $srtText;
        if ($upload && !is_string($submitted)) throw new RuntimeException('The uploaded English SRT could not be read.');

        return $this->generations->withLockedActiveGeneration($generationUuid, (int) $lesson->id,
            ['ready_for_review', 'english_approved'], function (SubtitleGeneration $generation) use ($adminId, $submitted): array {
                [, $baselineCues] = $this->baseline($generation);
                $contents = $submitted ?? $this->readDraft($generation) ?? $this->baseline($generation)[0];
                $this->validateCandidate($contents, $baselineCues);
                $hash = hash('sha256', $contents);

                $existing = $generation->englishVersions()->where('sha256', $hash)->first();
                if ($existing) {
                    $this->assertVersionIntegrity($generation, $existing);
                    return $this->versionPayload($existing);
                }

                $versionUuid = (string) Str::uuid();
                $versionNumber = ((int) $generation->englishVersions()->max('version_number')) + 1;
                $relativePath = rtrim($generation->workspace_reference, '/\\').'/english-approved/'.$versionUuid.'.srt';
                if (!$this->confined($relativePath, $generation->workspace_reference)) {
                    throw new RuntimeException('The approved English artifact path is outside its generation workspace.');
                }
                $disk = Storage::disk('local');
                if ($disk->exists($relativePath)) {
                    if (!hash_equals($hash, hash('sha256', (string) $disk->get($relativePath)))) {
                        throw new RuntimeException('A conflicting approved English artifact already exists.');
                    }
                } elseif (!$disk->put($relativePath, $contents)) {
                    throw new RuntimeException('The approved English SRT could not be saved privately.');
                }

                $version = SubtitleGenerationEnglishVersion::query()->create([
                    'uuid' => $versionUuid,
                    'generation_id' => $generation->id,
                    'lesson_id' => $generation->lesson_id,
                    'version_number' => $versionNumber,
                    'artifact_reference' => $relativePath,
                    'sha256' => $hash,
                    'approved_by' => $adminId,
                    'approved_at' => now(),
                ]);
                $metadata = is_array($generation->validation_metadata) ? $generation->validation_metadata : [];
                $metadata['english_approval'] = ['version_uuid' => $versionUuid, 'sha256' => $hash,
                    'approved_at' => $version->approved_at->toIso8601String()];
                $generation->update(['status' => 'english_approved', 'validation_metadata' => $metadata]);
                return $this->versionPayload($version);
            });
    }

    public function approvedVersion(Lesson $lesson, string $generationUuid, string $versionUuid): array
    {
        $generation = SubtitleGeneration::query()->where('lesson_id', $lesson->id)->where('uuid', $generationUuid)->firstOrFail();
        $version = $generation->englishVersions()->where('uuid', $versionUuid)->first();
        if (!$version) throw new RuntimeException('The approved English subtitle version is unavailable.');
        $this->assertVersionIntegrity($generation, $version);
        return $this->versionPayload($version);
    }

    public function currentApprovedVersionForLesson(Lesson $lesson): ?array
    {
        foreach (SubtitleGenerationEnglishVersion::query()->where('lesson_id', $lesson->id)->latest('approved_at')->cursor() as $version) {
            $generation = $version->generation;
            if (!$generation) continue;
            try {
                $this->assertVersionIntegrity($generation, $version);
                return ['generation' => $generation, 'version' => $this->versionPayload($version)];
            } catch (RuntimeException) {
                continue;
            }
        }
        return null;
    }

    private function baseline(SubtitleGeneration $generation): array
    {
        $path = $generation->aggregate_srt_reference;
        $basePath = rtrim($generation->workspace_reference, '/\\').'/english-subtitles';
        $expectedPath = $basePath.'.srt';
        $versionedPathPattern = '~^'.preg_quote($basePath, '~').'-[a-f0-9]{64}\.srt$~';
        if (!in_array($generation->status, ['ready_for_review', 'english_approved'], true)
            || !is_string($path) || ($path !== $expectedPath && !preg_match($versionedPathPattern, $path))
            || !$this->confined($path, $generation->workspace_reference)
            || !Storage::disk('local')->exists($path)) {
            throw new RuntimeException('The generation aggregate English SRT is unavailable or invalid.');
        }
        $contents = Storage::disk('local')->get($path);
        $expectedHash = $generation->validation_metadata['srt_sha256'] ?? null;
        if (!is_string($expectedHash) || !hash_equals($expectedHash, hash('sha256', $contents))) {
            throw new RuntimeException('The generated English SRT failed its integrity check.');
        }
        $parsed = $this->cues->parse($contents);
        foreach (['all_chunks_succeeded', 'audio_coverage_contiguous', 'chronological_words', 'srt_cues_valid'] as $validation) {
            if (($generation->validation_metadata['validation'][$validation] ?? false) !== true) {
                throw new RuntimeException('This generation does not have complete validated word timestamps and lesson-wide SRT structure.');
            }
        }
        if (($generation->validation_metadata['validation']['all_word_timestamps_valid'] ?? false) !== true
            && ($generation->validation_metadata['cue_validation']['valid'] ?? false) !== true) {
            throw new RuntimeException('This generation has neither complete word timestamps nor independently validated subtitle cue timings.');
        }
        return [$contents, $parsed, $expectedHash];
    }

    private function validateCandidate(string $contents, array $baselineCues): array
    {
        if (strlen($contents) > 5 * 1024 * 1024 || !mb_check_encoding($contents, 'UTF-8')) {
            throw new RuntimeException('The reviewed SRT must be valid UTF-8 and no larger than 5 MB.');
        }
        $candidateCues = $this->cues->parse($contents);
        $this->cues->assertSameTiming($baselineCues, $candidateCues);
        return $candidateCues;
    }

    private function readDraft(SubtitleGeneration $generation): ?string
    {
        $draft = $generation->validation_metadata['english_review_draft'] ?? null;
        $path = is_array($draft) ? ($draft['artifact_reference'] ?? null) : null;
        if (!is_string($path) || !$this->confined($path, $generation->workspace_reference) || !Storage::disk('local')->exists($path)) return null;
        $contents = Storage::disk('local')->get($path);
        $hash = is_array($draft) ? ($draft['sha256'] ?? null) : null;
        return is_string($hash) && hash_equals($hash, hash('sha256', $contents)) ? $contents : null;
    }

    private function assertVersionIntegrity(SubtitleGeneration $generation, SubtitleGenerationEnglishVersion $version): void
    {
        if ((int) $version->lesson_id !== (int) $generation->lesson_id
            || (int) $version->generation_id !== (int) $generation->id
            || !$this->confined($version->artifact_reference, $generation->workspace_reference)
            || !Storage::disk('local')->exists($version->artifact_reference)
            || !hash_equals($version->sha256, hash('sha256', Storage::disk('local')->get($version->artifact_reference)))) {
            throw new RuntimeException('The approved English subtitle version failed its integrity check.');
        }
    }

    private function versionPayload(SubtitleGenerationEnglishVersion $version): array
    {
        return ['version_id' => $version->uuid, 'language' => 'en', 'version_number' => (int) $version->version_number,
            'generation_uuid' => $version->generation?->uuid, 'path' => $version->artifact_reference,
            'sha256' => $version->sha256, 'approved_by' => $version->approved_by,
            'approved_at' => $version->approved_at?->toIso8601String()];
    }

    private function confined(string $path, string $workspace): bool
    {
        $prefix = rtrim($workspace, '/\\').'/';
        if ($path === '' || str_starts_with($path, '/') || str_contains($path, '\\') || !str_starts_with($path, $prefix)) return false;
        foreach (explode('/', substr($path, strlen($prefix))) as $segment) if (in_array($segment, ['', '.', '..'], true)) return false;
        return true;
    }
}
