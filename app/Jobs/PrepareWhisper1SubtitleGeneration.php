<?php

namespace App\Jobs;

use App\Models\AiOperationUsage;
use App\Models\Lesson;
use App\Models\SubtitleGeneration;
use App\Services\AiOperationService;
use App\Services\LessonAudioPreparationService;
use App\Services\SubtitleChunkResultNormalizer;
use App\Services\SubtitleGenerationService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Throwable;

/** Prepares a fresh generation and registers every chunk before queuing any provider work. */
class PrepareWhisper1SubtitleGeneration implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 2;
    public array $backoff = [30, 120];
    public int $timeout = 3600;

    public function __construct(public readonly string $generationUuid, public readonly int $preparationOperationId) {}

    public function handle(
        LessonAudioPreparationService $preparation,
        AiOperationService $operations,
        SubtitleGenerationService $generations,
        SubtitleChunkResultNormalizer $normalizer,
        ?\App\Services\SubtitleGenerationAggregator $aggregator = null,
    ): void {
        $aggregator ??= app(\App\Services\SubtitleGenerationAggregator::class);
        $generation = SubtitleGeneration::query()->where('uuid', $this->generationUuid)->firstOrFail();
        $preparationUsage = AiOperationUsage::query()->where('service', 'audio_preparation')->findOrFail($this->preparationOperationId);
        if (!$generations->isActive($generation)) {
            $preparationUsage->update(['status' => 'failed', 'error_code' => 'StaleSubtitleGeneration',
                'error_message' => 'A newer subtitle generation replaced this preparation request.']);
            return;
        }

        $preparationUsage->update(['status' => 'processing', 'error_code' => null, 'error_message' => null]);
        $generations->updateGenerationStatus($generation->uuid, 'preparing');

        try {
            $lesson = Lesson::query()->findOrFail($generation->lesson_id);
            $disk = Storage::disk('local');
            $sourcePath = is_string($lesson->video_path) ? realpath($disk->path($lesson->video_path)) : false;
            $sourceFingerprint = $sourcePath && is_file($sourcePath) && is_readable($sourcePath) ? hash_file('sha256', $sourcePath) : false;
            if (!is_string($sourceFingerprint) || !hash_equals($generation->source_video_fingerprint, $sourceFingerprint)) {
                $generations->updateGenerationStatus($generation->uuid, 'failed', 'SourceVideoChanged',
                    'The lesson video changed after this generation was requested. Start a fresh generation.');
                $preparationUsage->update(['status' => 'failed', 'error_code' => 'SourceVideoChanged',
                    'error_message' => 'The lesson video changed after this generation was requested.']);
                return;
            }
            $prepared = $preparation->prepare($lesson, $generation->workspace_reference);
            $registered = $generations->registerChunks($generation->uuid, array_map(
                fn (array $chunk): array => [
                    'audio_path' => $chunk['path'],
                    'timeline_offset_seconds' => $chunk['offset_seconds'],
                    'duration_seconds' => $chunk['duration_seconds'],
                ],
                $prepared['chunks'],
            ),
                (float) $prepared['timeline_start_seconds'],
                (float) $prepared['timeline_start_seconds'] + (float) $prepared['duration_seconds'],
            );

            $result = is_array($preparationUsage->result) ? $preparationUsage->result : [];
            $prepared['generation_uuid'] = $generation->uuid;
            $prepared['processing_method'] = $generation->processing_method;
            $prepared['transcription_operations'] = is_array($result['preparation']['transcription_operations'] ?? null)
                ? $result['preparation']['transcription_operations'] : [];
            $result['generation_uuid'] = $generation->uuid;

            foreach ($registered as $position => $chunk) {
                if (!$generations->isActive($generation)) return;

                $existing = $chunk->aiOperation()->first();
                if ($existing && in_array($existing->status, ['queued', 'processing', 'succeeded'], true)) {
                    $queued = ['usage_id' => $existing->id, 'status' => $existing->status];
                    if ($existing->status === 'succeeded' && !is_array($chunk->normalized_result)) {
                        $normalized = $normalizer->fromWhisper1(is_array($existing->result) ? $existing->result : [], $chunk)->toArray();
                        $generations->updateChunk($generation->uuid, $chunk->chunk_index, [
                            'status' => 'succeeded', 'normalized_result' => $normalized,
                        ]);
                    }
                } else {
                    $queued = $operations->queueTranscription(
                        Storage::disk('local')->path($chunk->audio_path),
                        $generations->chunkIdempotencyKey($generation->uuid, (int) $chunk->chunk_index),
                        (int) $generation->lesson_id,
                        'en',
                        (float) $chunk->timeline_offset_seconds,
                        null,
                        $generation->processing_method,
                        $generation->uuid,
                        (int) $chunk->chunk_index,
                    );
                }

                $generationStillActive = $generations->updateChunk($generation->uuid, (int) $chunk->chunk_index, [
                    'ai_operation_usage_id' => (int) $queued['usage_id'],
                ]);
                if (!$generationStillActive) return;
                $prepared['transcription_operations'][$position] = [
                    'operation_id' => (int) $queued['usage_id'],
                    'status' => $queued['status'] ?? 'queued',
                ];
                $result['preparation'] = $prepared;
                $preparationUsage->update(['result' => $result]);
            }

            $generations->updateGenerationStatus($generation->uuid, 'transcribing');
            $result['preparation'] = $prepared;
            $result['processing_completed_at'] = now()->toIso8601String();
            $preparationUsage->update(['status' => 'succeeded', 'result' => $result]);
            // A preparation retry can encounter chunk operations that already
            // succeeded before a worker was interrupted; re-check the barrier.
            $aggregator->coordinate($generation->uuid);
        } catch (Throwable $exception) {
            $terminal = $this->attempts() >= $this->tries;
            if ($terminal) {
                $generations->updateGenerationStatus($generation->uuid, 'failed', class_basename($exception),
                    'Generation audio preparation or chunk queueing failed.');
            }
            $preparationUsage->fresh()->update([
                'status' => $terminal ? 'failed' : 'queued',
                'error_code' => class_basename($exception),
                'error_message' => 'Generation audio preparation or chunk queueing failed. Check operation details.',
            ]);
            Log::warning('Whisper-1 subtitle generation preparation failed.', [
                'generation_uuid' => $generation->uuid,
                'preparation_operation_id' => $preparationUsage->id,
                'exception' => class_basename($exception),
            ]);
            throw $exception;
        }
    }

    public function failed(?Throwable $exception): void
    {
        $generation = SubtitleGeneration::query()->where('uuid', $this->generationUuid)->first();
        if (!$generation) return;
        app(SubtitleGenerationService::class)->updateGenerationStatus(
            $generation->uuid, 'failed', $exception ? class_basename($exception) : 'GenerationPreparationFailed',
            'Generation audio preparation or chunk queueing failed after retry attempts.',
        );
        AiOperationUsage::query()->where('service', 'audio_preparation')->whereKey($this->preparationOperationId)
            ->whereNotIn('status', ['succeeded'])->update([
                'status' => 'failed', 'error_code' => $exception ? class_basename($exception) : 'GenerationPreparationFailed',
                'error_message' => 'Generation audio preparation or chunk queueing failed after retries.',
            ]);
    }
}
