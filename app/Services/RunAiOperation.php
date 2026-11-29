<?php

namespace App\Services;

use App\Models\AiOperationUsage;
use App\Models\SubtitleGeneration;
use App\Models\SubtitleGenerationChunk;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Event;
use Throwable;

class RunAiOperation implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;
    public array $backoff = [10, 60, 180];
    public int $timeout;

    public function __construct(public readonly int $usageId, public readonly string $encryptedPayload, ?int $timeout = null)
    {
        $this->timeout = max(60, $timeout ?? 600);
    }

    public function handle(
        AiOperationService $operations,
        Whisper1CombinedSubtitleService $combinedSubtitles,
        ?SubtitleGenerationService $generations = null,
        ?SubtitleChunkResultNormalizer $normalizer = null,
        ?SubtitleGenerationAggregator $aggregator = null,
        ?SubtitleGenerationFilipinoWorkflowService $filipino = null,
    ): void
    {
        $generations ??= app(SubtitleGenerationService::class);
        $normalizer ??= app(SubtitleChunkResultNormalizer::class);
        $aggregator ??= app(SubtitleGenerationAggregator::class);
        $filipino ??= app(SubtitleGenerationFilipinoWorkflowService::class);
        try {
            $payload = json_decode(Crypt::decryptString($this->encryptedPayload), true, flags: JSON_THROW_ON_ERROR);
            $payload['job_attempt'] = $this->attempts();

            $generationUuid = $payload['generation_uuid'] ?? null;
            $generationChunkIndex = $payload['generation_chunk_index'] ?? null;
            $generationBound = is_string($generationUuid) && is_numeric($generationChunkIndex);
            $queuedUsage = AiOperationUsage::query()->findOrFail($this->usageId);
            $queuedResult = is_array($queuedUsage->result) ? $queuedUsage->result : [];
            $generationTranslation = ($payload['generation_cue_translation'] ?? false) === true
                && is_string($queuedResult['generation_uuid'] ?? null)
                && is_string($queuedResult['source_english_version_uuid'] ?? null);
            if ($generationTranslation) {
                try {
                    $filipino->assertOperationCurrent($queuedUsage);
                } catch (Throwable) {
                    $queuedUsage->update(['status' => 'failed', 'error_code' => 'StaleSubtitleSource',
                        'error_message' => 'The approved English source or active subtitle generation changed before translation.']);
                    return;
                }
            }
            if ($generationBound) {
                $generation = SubtitleGeneration::query()->where('uuid', $generationUuid)->first();
                $usage = AiOperationUsage::query()->findOrFail($this->usageId);
                if (!$generation || !$generations->isActive($generation)) {
                    $usage->update(['status' => 'failed', 'error_code' => 'StaleSubtitleGeneration',
                        'error_message' => 'A newer subtitle generation replaced this chunk operation.']);
                    return;
                }
                if ($usage->status !== 'succeeded' && !$generations->updateChunk($generationUuid, (int) $generationChunkIndex, [
                    'status' => 'processing', 'ai_operation_usage_id' => $usage->id,
                ])) {
                    $usage->update(['status' => 'failed', 'error_code' => 'StaleSubtitleGeneration',
                        'error_message' => 'A newer subtitle generation replaced this chunk operation.']);
                    return;
                }
            }

            $result = $operations->runQueued($this->usageId, $payload);
            $alreadyCompleted = (bool) ($result['already_completed'] ?? false);
            $alreadyProcessing = (bool) ($result['already_processing'] ?? false);
            if ($generationBound && !$alreadyProcessing) {
                $usage = AiOperationUsage::query()->findOrFail($this->usageId);
                if ($usage->status === 'succeeded') {
                    $chunk = SubtitleGenerationChunk::query()->whereHas('generation', fn ($query) => $query->where('uuid', $generationUuid))
                        ->where('chunk_index', (int) $generationChunkIndex)->firstOrFail();
                    $normalized = $normalizer->fromWhisper1(is_array($usage->result) ? $usage->result : [], $chunk)->toArray();
                    $saved = $generations->updateChunk($generationUuid, (int) $generationChunkIndex, [
                        'status' => 'succeeded', 'ai_operation_usage_id' => $usage->id, 'normalized_result' => $normalized,
                    ]);
                    if ($saved) $aggregator->coordinate($generationUuid);
                    $result = $usage->result;
                }
            } elseif (!$generationBound && ($payload['service'] ?? null) === 'transcription'
                && ($payload['subtitle_processing_method'] ?? null) === SubtitleProcessingMethod::OPENAI_WHISPER1) {
                $transcription = AiOperationUsage::query()->where('service', 'transcription')->find($this->usageId);
                if ($transcription) {
                    $combinedSubtitles->createFromTranscript($transcription);
                    $result = $transcription->fresh()->result ?? $result;
                }
            }
            if ($generationTranslation && !$alreadyProcessing) {
                $usage = AiOperationUsage::query()->findOrFail($this->usageId);
                if ($usage->status === 'succeeded') {
                    try {
                        $filipino->publishProviderResult($usage);
                        $result = $usage->fresh()->result ?? $result;
                    } catch (Throwable) {
                        $usage->refresh();
                        $result = is_array($usage->result) ? $usage->result : [];
                        unset($result['text'], $result['translated_cues'], $result['subtitle_draft']);
                        $result['approval_statuses']['fil'] = 'stale';
                        $usage->update(['status' => 'failed', 'result' => $result, 'error_code' => 'StaleSubtitleSource',
                            'error_message' => 'The approved English source or active subtitle generation changed before the translation could be published.']);
                        return;
                    }
                }
            }
            if (!$alreadyCompleted && !$alreadyProcessing) {
                Event::dispatch(new AiOperationCompleted($this->usageId, $payload['service'], $payload['lesson_id'] ?? null, $result));
            }
        } catch (Throwable $exception) {
            $completed = AiOperationUsage::query()->whereKey($this->usageId)->where('status', 'succeeded')->exists();
            if (!$completed && $this->attempts() < $this->tries) {
                AiOperationUsage::query()->whereKey($this->usageId)->update(['status' => 'queued', 'updated_at' => now()]);
            }
            throw $exception;
        }
    }

    public function failed(?Throwable $exception): void
    {
        $usage = AiOperationUsage::query()->find($this->usageId);
        $generationUuid = $usage?->result['generation_uuid'] ?? null;
        if ($usage && is_string($generationUuid) && is_numeric($usage->result['generation_chunk_index'] ?? null)) {
            app(SubtitleGenerationService::class)->updateChunk(
                $usage->result['generation_uuid'],
                (int) $usage->result['generation_chunk_index'],
                ['status' => 'failed', 'ai_operation_usage_id' => $usage->id,
                    'error_code' => $exception ? class_basename($exception) : 'QueueFailed',
                    'error_message' => 'Whisper-1 chunk transcription failed after retries.'],
            );
        }
        $combinedWhisper1 = ($usage?->result['processing_method'] ?? null) === SubtitleProcessingMethod::OPENAI_WHISPER1;
        AiOperationUsage::query()->whereKey($this->usageId)->update([
            'status' => 'failed', 'error_code' => $exception ? class_basename($exception) : 'QueueFailed',
            'error_message' => $combinedWhisper1
                ? 'OpenAI Whisper-1 transcription and word timestamp generation failed after retries.'
                : 'AI operation failed after retry attempts.',
            'updated_at' => now(),
        ]);
        if (is_string($generationUuid)) app(SubtitleGenerationAggregator::class)->coordinate($generationUuid);
    }
}
