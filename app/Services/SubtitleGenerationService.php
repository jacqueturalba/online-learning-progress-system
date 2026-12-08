<?php

namespace App\Services;

use App\Models\AiOperationUsage;
use App\Models\Lesson;
use App\Models\SubtitleGeneration;
use App\Models\SubtitleGenerationChunk;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

/** Persistence and stale-worker guard for fresh lesson subtitle generations. */
class SubtitleGenerationService
{
    private const PROVIDER_BY_METHOD = [
        SubtitleProcessingMethod::OPENAI_WHISPER1 => 'openai',
        SubtitleProcessingMethod::STANDARD => 'whisperx',
        SubtitleProcessingMethod::BOUNDED => 'whisperx',
    ];

    public function chunkIdempotencyKey(string $generationUuid, int $chunkIndex): string
    {
        if (!preg_match('/^[0-9a-f-]{36}$/i', $generationUuid) || $chunkIndex < 1) {
            throw new RuntimeException('A valid generation UUID and positive chunk index are required.');
        }
        return 'subtitle-gen-'.$generationUuid.'-chunk-'.$chunkIndex;
    }

    /** Every call starts a new generation; retries should retain and pass its UUID. */
    public function start(Lesson $lesson, string $processingMethod, string $sourceVideoFingerprint, bool $replaceApproved = false, bool $rejectInProgress = false): SubtitleGeneration
    {
        if (!isset(self::PROVIDER_BY_METHOD[$processingMethod])) {
            throw new RuntimeException('The subtitle processing method is not supported.');
        }
        if (!preg_match('/^[a-f0-9]{64}$/i', $sourceVideoFingerprint)) {
            throw new RuntimeException('A SHA-256 source video fingerprint is required.');
        }

        $uuid = (string) Str::uuid();
        $temporaryRoot = trim((string) config('ai_media.temp_directory', 'ai-audio-preparation'), '/\\');
        if ($temporaryRoot === '' || str_contains($temporaryRoot, '..')) {
            throw new RuntimeException('The configured private subtitle workspace root is invalid.');
        }
        $workspace = $temporaryRoot.'/generations/'.$uuid;
        $disk = Storage::disk('local');
        if (!$disk->makeDirectory($workspace)) {
            throw new RuntimeException('The private subtitle generation workspace could not be created.');
        }

        try {
            return DB::transaction(function () use ($lesson, $processingMethod, $sourceVideoFingerprint, $uuid, $workspace, $replaceApproved, $rejectInProgress): SubtitleGeneration {
                $lockedLesson = Lesson::query()->whereKey($lesson->id)->lockForUpdate()->firstOrFail();
                $activeUuid = $lockedLesson->active_subtitle_generation_uuid;
                if (is_string($activeUuid) && $activeUuid !== '') {
                    $activeGeneration = SubtitleGeneration::query()->where('lesson_id', $lockedLesson->id)->where('uuid', $activeUuid)->lockForUpdate()->first();
                    if ($rejectInProgress && $activeGeneration && in_array($activeGeneration->status, ['queued', 'preparing', 'prepared', 'transcribing'], true)) {
                        throw new RuntimeException('English subtitle generation is already in progress.');
                    }
                    if ($activeGeneration?->status === 'english_approved' && !$replaceApproved) {
                        throw new RuntimeException('Confirm replacement before generating over the existing approved English subtitles.');
                    }
                    SubtitleGeneration::query()->where('lesson_id', $lockedLesson->id)->where('uuid', $activeUuid)
                        ->whereNotIn('status', ['completed', 'failed', 'superseded', 'english_approved'])
                        ->update(['status' => 'superseded', 'superseded_at' => now(), 'updated_at' => now()]);
                }

                $generation = SubtitleGeneration::query()->create([
                    'uuid' => $uuid,
                    'lesson_id' => $lockedLesson->id,
                    'processing_method' => $processingMethod,
                    'provider' => self::PROVIDER_BY_METHOD[$processingMethod],
                    'source_video_fingerprint' => strtolower($sourceVideoFingerprint),
                    'status' => 'queued',
                    'expected_chunk_count' => 0,
                    'workspace_reference' => $workspace,
                ]);
                $lockedLesson->forceFill(['active_subtitle_generation_uuid' => $uuid])->save();

                return $generation;
            });
        } catch (\Throwable $exception) {
            $disk->deleteDirectory($workspace);
            throw $exception;
        }
    }

    /** Register prepared chunks idempotently within one generation and in source order. */
    public function registerChunks(string $generationUuid, array $chunks, ?float $timelineStart = null, ?float $timelineEnd = null): array
    {
        if ($chunks === []) throw new RuntimeException('A subtitle generation must contain at least one audio chunk.');
        if (($timelineStart === null) !== ($timelineEnd === null)
            || ($timelineStart !== null && (!is_finite($timelineStart) || !is_finite($timelineEnd) || $timelineStart < 0 || $timelineEnd <= $timelineStart))) {
            throw new RuntimeException('The expected lesson audio timeline is invalid.');
        }

        return DB::transaction(function () use ($generationUuid, $chunks, $timelineStart, $timelineEnd): array {
            [$lesson, $generation, $active] = $this->lockGenerationContext($generationUuid);
            if (!$active) throw new RuntimeException('This subtitle generation has been superseded and cannot accept chunk changes.');
            if (in_array($generation->status, ['failed', 'needs_timestamp_review', 'english_approved'], true)) {
                throw new RuntimeException('A failed, timestamp-review, or approved subtitle generation cannot register or replace chunks.');
            }
            $registered = [];

            foreach (array_values($chunks) as $index => $input) {
                $chunkIndex = $index + 1;
                $path = $input['audio_path'] ?? null;
                $offset = $input['timeline_offset_seconds'] ?? null;
                $duration = $input['duration_seconds'] ?? null;
                if (!is_string($path) || !$this->isConfinedWorkspacePath($path, $generation->workspace_reference)
                    || !is_numeric($offset) || !is_finite((float) $offset) || (float) $offset < 0
                    || !is_numeric($duration) || !is_finite((float) $duration) || (float) $duration <= 0) {
                    throw new RuntimeException('A prepared chunk has an invalid private path, offset, or duration.');
                }

                $chunk = SubtitleGenerationChunk::query()->where('generation_id', $generation->id)
                    ->where('chunk_index', $chunkIndex)->lockForUpdate()->first();
                if (!$chunk) {
                    $chunk = SubtitleGenerationChunk::query()->create([
                        'generation_id' => $generation->id,
                        'chunk_index' => $chunkIndex,
                        'audio_path' => $path,
                        'timeline_offset_seconds' => $offset,
                        'duration_seconds' => $duration,
                        'status' => 'pending',
                    ]);
                }
                if ($chunk->audio_path !== $path
                    || abs((float) $chunk->timeline_offset_seconds - (float) $offset) > 0.001
                    || abs((float) $chunk->duration_seconds - (float) $duration) > 0.001) {
                    throw new RuntimeException('A chunk retry supplied different input for an existing generation chunk.');
                }
                $registered[] = $chunk;
            }

            if ($generation->expected_chunk_count !== 0 && $generation->expected_chunk_count !== count($registered)) {
                throw new RuntimeException('A chunk retry supplied a different chunk count for this generation.');
            }
            if ($timelineStart === null) {
                $timelineStart = min(array_map(fn (SubtitleGenerationChunk $chunk): float => (float) $chunk->timeline_offset_seconds, $registered));
                $timelineEnd = max(array_map(fn (SubtitleGenerationChunk $chunk): float => (float) $chunk->timeline_offset_seconds + (float) $chunk->duration_seconds, $registered));
            }
            if ($generation->expected_timeline_start_seconds !== null
                && (abs((float) $generation->expected_timeline_start_seconds - $timelineStart) > 0.001
                    || abs((float) $generation->expected_timeline_end_seconds - $timelineEnd) > 0.001)) {
                throw new RuntimeException('A chunk retry supplied different expected audio bounds.');
            }
            $generation->update([
                'expected_chunk_count' => count($registered),
                'status' => $generation->status === 'ready_for_review' ? 'ready_for_review' : 'prepared',
                'expected_timeline_start_seconds' => $timelineStart,
                'expected_timeline_end_seconds' => $timelineEnd,
            ]);
            return $registered;
        });
    }

    /** Guard all worker state writes against a generation superseded by a newer request. */
    public function updateChunk(string $generationUuid, int $chunkIndex, array $changes): bool
    {
        $allowed = ['pending', 'processing', 'succeeded', 'failed'];
        if (array_key_exists('status', $changes) && !in_array($changes['status'], $allowed, true)) {
            throw new RuntimeException('The subtitle chunk status is invalid.');
        }

        return DB::transaction(function () use ($generationUuid, $chunkIndex, $changes): bool {
            [$lesson, $generation, $active] = $this->lockGenerationContext($generationUuid);
            if (!$active) return false;
            if (!in_array($generation->status, ['queued', 'preparing', 'prepared', 'transcribing'], true)) return false;

            $chunk = SubtitleGenerationChunk::query()->where('generation_id', $generation->id)
                ->where('chunk_index', $chunkIndex)->lockForUpdate()->firstOrFail();
            if ($chunk->status === 'succeeded' && isset($changes['status']) && $changes['status'] !== 'succeeded') return false;

            $safe = array_intersect_key($changes, array_flip([
                'status', 'ai_operation_usage_id', 'artifact_references', 'normalized_result', 'error_code', 'error_message', 'started_at', 'completed_at',
            ]));
            if (array_key_exists('artifact_references', $safe)) {
                $this->assertArtifactReferencesConfined($safe['artifact_references'], $generation->workspace_reference);
            }
            if (array_key_exists('normalized_result', $safe)) {
                $this->assertNormalizedResultMatchesChunk($safe['normalized_result'], $chunk);
            }
            if (isset($safe['ai_operation_usage_id'])) {
                $operation = AiOperationUsage::query()->findOrFail($safe['ai_operation_usage_id']);
                if ((int) $operation->lesson_id !== (int) $lesson->id) {
                    throw new RuntimeException('The AI operation belongs to a different lesson.');
                }
                if ($operation->idempotency_key !== $this->chunkIdempotencyKey($generation->uuid, $chunkIndex)) {
                    throw new RuntimeException('The AI operation does not belong to this generation chunk.');
                }
            }

            if ($chunk->status === 'succeeded') {
                // A succeeded result is immutable. A queue redelivery is a no-op
                // only when it carries the same result and any supplied references.
                if (($safe['status'] ?? null) !== 'succeeded'
                    || !array_key_exists('normalized_result', $safe)
                    || !$this->sameJsonValue($safe['normalized_result'], $chunk->normalized_result)
                    || (array_key_exists('artifact_references', $safe)
                        && !$this->sameJsonValue($safe['artifact_references'], $chunk->artifact_references))
                    || (array_key_exists('ai_operation_usage_id', $safe)
                        && (int) $safe['ai_operation_usage_id'] !== (int) $chunk->ai_operation_usage_id)
                    || array_diff(array_keys($safe), ['status', 'normalized_result', 'artifact_references', 'ai_operation_usage_id']) !== []) {
                    return false;
                }

                return true;
            }

            $chunk->update($safe);
            return true;
        });
    }

    /** Change generation state only while its lesson pointer is locked and still current. */
    public function updateGenerationStatus(string $generationUuid, string $status, ?string $errorCode = null, ?string $errorMessage = null): bool
    {
        if (!in_array($status, ['queued', 'preparing', 'prepared', 'transcribing', 'needs_timestamp_review', 'failed', 'superseded', 'ready_for_review', 'english_approved'], true)) {
            throw new RuntimeException('The subtitle generation status is invalid.');
        }
        return DB::transaction(function () use ($generationUuid, $status, $errorCode, $errorMessage): bool {
            [, $generation, $active] = $this->lockGenerationContext($generationUuid);
            if (!$active) return false;
            if (in_array($generation->status, ['failed', 'needs_timestamp_review', 'ready_for_review', 'english_approved'], true)
                && $generation->status !== $status) return false;
            $generation->update([
                'status' => $status,
                'error_code' => $errorCode,
                'error_message' => $errorMessage,
            ]);
            return true;
        });
    }

    /** Store barrier diagnostics without allowing a stale generation to update itself. */
    public function recordAggregationDiagnostics(string $generationUuid, array $metadata, bool $failed = false, ?string $errorCode = null, ?string $errorMessage = null, ?string $statusOverride = null): bool
    {
        if ($statusOverride !== null && !in_array($statusOverride, ['transcribing', 'needs_timestamp_review', 'failed'], true)) {
            throw new RuntimeException('The aggregation diagnostic status is invalid.');
        }
        return DB::transaction(function () use ($generationUuid, $metadata, $failed, $errorCode, $errorMessage, $statusOverride): bool {
            [, $generation, $active] = $this->lockGenerationContext($generationUuid);
            if (!$active || in_array($generation->status, ['ready_for_review', 'english_approved'], true)) return false;
            $generation->update([
                'status' => $statusOverride ?? ($failed ? 'failed' : 'transcribing'),
                'error_code' => ($failed || $statusOverride === 'needs_timestamp_review') ? $errorCode : null,
                'error_message' => $failed ? $errorMessage : ($statusOverride === 'needs_timestamp_review' ? $errorMessage : null),
                'validation_metadata' => $metadata,
            ]);
            return true;
        });
    }

    /** Run a review or approval mutation under the shared lesson -> generation lock order. */
    public function withLockedActiveGeneration(string $generationUuid, int $lessonId, array $eligibleStatuses, callable $callback): mixed
    {
        return DB::transaction(function () use ($generationUuid, $lessonId, $eligibleStatuses, $callback): mixed {
            [$lesson, $generation, $active] = $this->lockGenerationContext($generationUuid);
            if (!$active || (int) $lesson->id !== $lessonId) {
                throw new RuntimeException('This subtitle generation is no longer active for the requested lesson.');
            }
            if (!in_array($generation->status, $eligibleStatuses, true)) {
                throw new RuntimeException('This subtitle generation is not eligible for English subtitle review or approval.');
            }
            return $callback($generation);
        });
    }

    /** Build and publish an aggregate from one locked, ordered chunk snapshot. */
    public function publishAggregate(string $generationUuid, callable $build): bool
    {
        return DB::transaction(function () use ($generationUuid, $build): bool {
            [, $generation, $active] = $this->lockGenerationContext($generationUuid);
            if (!$active || in_array($generation->status, ['failed', 'superseded', 'completed'], true)) return false;

            $chunks = SubtitleGenerationChunk::query()->where('generation_id', $generation->id)->orderBy('chunk_index')->lockForUpdate()->get();
            if ($generation->expected_chunk_count < 1 || $chunks->count() !== $generation->expected_chunk_count
                || $chunks->contains(fn (SubtitleGenerationChunk $chunk, int $position): bool => (int) $chunk->chunk_index !== $position + 1
                    || $chunk->status !== 'succeeded' || !is_array($chunk->normalized_result))) {
                return false;
            }

            $built = $build($generation, $chunks->all());
            $srt = $built['srt'] ?? null;
            $metadata = $built['metadata'] ?? null;
            if (!is_string($srt) || trim($srt) === '' || !is_array($metadata)) {
                throw new RuntimeException('The aggregate builder returned an invalid SRT or validation metadata.');
            }

            $relativePath = rtrim($generation->workspace_reference, '/\\').'/english-subtitles.srt';
            $disk = Storage::disk('local');
            if (in_array($generation->status, ['ready_for_review', 'english_approved'], true)) {
                return $generation->aggregate_srt_reference === $relativePath
                    && $disk->exists($relativePath)
                    && hash_equals(hash('sha256', (string) $disk->get($relativePath)), hash('sha256', $srt));
            }
            if ($disk->exists($relativePath) && !hash_equals(hash('sha256', (string) $disk->get($relativePath)), hash('sha256', $srt))) {
                // A previous valid aggregate remains in private storage for audit;
                // changed corrections publish to a content-addressed path.
                $relativePath = rtrim($generation->workspace_reference, '/\\').'/english-subtitles-'.hash('sha256', $srt).'.srt';
            }
            $this->assertArtifactReferencesConfined([$relativePath], $generation->workspace_reference);
            if ($disk->exists($relativePath) && !hash_equals(hash('sha256', (string) $disk->get($relativePath)), hash('sha256', $srt))) {
                throw new RuntimeException('A conflicting aggregate SRT already exists in this generation workspace.');
            }
            if (!$disk->put($relativePath, $srt)) throw new RuntimeException('The validated aggregate English SRT could not be stored.');

            $generation->update([
                'status' => 'ready_for_review', 'aggregate_srt_reference' => $relativePath,
                'validation_metadata' => $metadata, 'error_code' => null, 'error_message' => null,
                'completed_at' => now(),
            ]);
            return true;
        });
    }

    public function isActive(SubtitleGeneration $generation): bool
    {
        return $generation->status !== 'superseded'
            && Lesson::query()->whereKey($generation->lesson_id)
                ->where('active_subtitle_generation_uuid', $generation->uuid)->exists();
    }

    /** Lock order is shared with start(): lesson, generation, then (caller) chunk. */
    private function lockGenerationContext(string $generationUuid): array
    {
        // The first read only discovers the immutable lesson_id. All authoritative
        // reads and writes happen again after taking locks in the shared order.
        $reference = SubtitleGeneration::query()->where('uuid', $generationUuid)->firstOrFail(['id', 'lesson_id']);
        $lesson = Lesson::query()->whereKey($reference->lesson_id)->lockForUpdate()->firstOrFail();
        $generation = SubtitleGeneration::query()->whereKey($reference->id)
            ->where('lesson_id', $lesson->id)->lockForUpdate()->firstOrFail();
        $active = $generation->status !== 'superseded'
            && $lesson->active_subtitle_generation_uuid === $generation->uuid;

        return [$lesson, $generation, $active];
    }

    private function isConfinedWorkspacePath(string $path, string $workspace): bool
    {
        $prefix = rtrim($workspace, '/\\').'/';
        if ($path === '' || str_contains($path, '\\') || str_starts_with($path, '/') || !str_starts_with($path, $prefix)) {
            return false;
        }

        foreach (explode('/', substr($path, strlen($prefix))) as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') return false;
        }

        return true;
    }

    private function assertArtifactReferencesConfined(mixed $references, string $workspace): void
    {
        if (!is_array($references)) throw new RuntimeException('Artifact references must be paths inside the generation workspace.');

        $validate = function (mixed $value) use (&$validate, $workspace): void {
            if (is_array($value)) {
                foreach ($value as $nested) $validate($nested);
                return;
            }
            if (!is_string($value) || !$this->isConfinedWorkspacePath($value, $workspace)) {
                throw new RuntimeException('An artifact reference points outside the generation workspace.');
            }
        };
        $validate($references);
    }

    private function assertNormalizedResultMatchesChunk(mixed $result, SubtitleGenerationChunk $chunk): void
    {
        if (!is_array($result) || !is_string($result['text'] ?? null) || !is_array($result['words'] ?? null)
            || !is_numeric($result['duration_seconds'] ?? null) || !is_finite((float) $result['duration_seconds'])
            || (float) $result['duration_seconds'] <= 0 || (int) ($result['chunk_index'] ?? 0) !== (int) $chunk->chunk_index
            || !is_numeric($result['timeline_offset_seconds'] ?? null)
            || abs((float) $result['timeline_offset_seconds'] - (float) $chunk->timeline_offset_seconds) > 0.001
            || !is_array($result['diagnostics'] ?? null)) {
            throw new RuntimeException('The normalized result does not match its registered generation chunk.');
        }
    }

    private function sameJsonValue(mixed $left, mixed $right): bool
    {
        try {
            return json_encode($left, JSON_THROW_ON_ERROR) === json_encode($right, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return false;
        }
    }
}
