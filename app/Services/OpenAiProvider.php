<?php

namespace App\Services;

use App\Support\AiProvider;
use App\Support\AiProviderException;
use App\Support\SubtitleCueTranslationProvider;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class OpenAiProvider implements AiProvider, SubtitleCueTranslationProvider
{
    private const MODELS = [
        'transcription' => ['gpt-transcribe', 'gpt-4o-mini-transcribe', 'gpt-4o-transcribe', 'whisper-1'],
        'translation' => ['gpt-6.1-terra', 'gpt-4o-mini', 'gpt-4o'],
    ];

    public function key(): string { return 'openai'; }
    public function name(): string { return 'OpenAI'; }
    public function capabilities(): array { return ['transcription', 'translation', 'connection_test']; }
    public function credentialFields(): array { return [['key' => 'api_key', 'label' => 'API key', 'secret' => true]]; }
    public function supportedModels(string $service): array { return self::MODELS[$service] ?? []; }

    public function testConnection(array $configuration, array $credentials): array
    {
        $response = $this->request($credentials)->get($this->url($configuration, '/models'));
        $this->assertSuccessful($response);
        return ['success' => true, 'message' => 'Connection successful.'];
    }

    public function transcribe(array $configuration, array $input): array
    {
        $path = $input['audio_path'] ?? null;
        if (!is_string($path) || !is_file($path) || !is_readable($path)) {
            throw new RuntimeException('The audio file is unavailable for transcription.');
        }
        $model = $input['model'];
        if ($model === 'whisper-1' && ($input['subtitle_processing_method'] ?? null) === SubtitleProcessingMethod::OPENAI_WHISPER1) {
            return $this->transcribeWordTimestamps(
                $configuration,
                $input['credentials'],
                $path,
                (string) ($input['idempotency_key'] ?? ''),
                null,
                is_numeric($input['job_attempt'] ?? null) ? (int) $input['job_attempt'] : null,
            );
        }
        $handle = fopen($path, 'rb');
        $parameters = ['model' => $model];
        if ($model === 'gpt-transcribe') {
            $parameters['languages[]'] = $input['languages'] ?? ($input['language'] ?? 'en');
        } else {
            $parameters['language'] = $input['language'] ?? 'en';
        }
        if ($model === 'whisper-1') {
            $parameters['response_format'] = 'verbose_json';
            $parameters['timestamp_granularities[]'] = 'segment';
        }
        try {
            $response = $this->request($input['credentials'])
                ->withHeaders($this->idempotencyHeaders($input['idempotency_key'] ?? null))
                ->attach('file', $handle, basename($path))
                ->post($this->url($configuration, '/audio/transcriptions'), $parameters);
        } finally {
            if (is_resource($handle)) fclose($handle);
        }
        $this->assertSuccessful($response);
        $body = $response->json();
        $rawSegments = $body['segments'] ?? null;
        $segments = is_array($rawSegments) ? array_map(function ($segment): ?array {
            if (!is_array($segment) || !isset($segment['start'], $segment['end']) || !is_numeric($segment['start']) || !is_numeric($segment['end'])) return null;
            $start = (float) $segment['start'];
            $end = (float) $segment['end'];
            if (!is_finite($start) || !is_finite($end) || $start < 0 || $end <= $start || !isset($segment['text']) || !is_string($segment['text'])) return null;
            return ['start' => $start, 'end' => $end, 'text' => $segment['text']];
        }, $rawSegments) : null;
        $segmentsWereProvided = array_key_exists('segments', $body) && $body['segments'] !== null;
        $hasInvalidSegments = ($segmentsWereProvided && !is_array($rawSegments)) || (is_array($segments) && in_array(null, $segments, true));
        $hasTimestampedSegments = is_array($segments) && $segments !== [] && !$hasInvalidSegments;

        return [
            'text' => (string) ($body['text'] ?? ''),
            'segments' => $hasTimestampedSegments ? $segments : null,
            'timestamp_status' => $hasTimestampedSegments ? 'timestamped' : ($hasInvalidSegments ? 'invalid_segments' : 'text_only'),
            'usage' => $this->usage($body), 'request_reference' => $response->header('x-request-id'),
        ];
    }

    /** Transcribe a prepared English chunk with Whisper-1 word timestamps. */
    public function transcribeWordTimestamps(
        array $configuration,
        array $credentials,
        string $audioPath,
        string $idempotencyKey,
        ?float $audioDurationSeconds = null,
        ?int $jobAttempt = null,
    ): array
    {
        if (!is_file($audioPath) || !is_readable($audioPath)) {
            throw new RuntimeException('The prepared audio file is unavailable for Whisper-1 timing.');
        }
        $handle = fopen($audioPath, 'rb');
        if (!is_resource($handle)) throw new RuntimeException('The prepared audio file could not be opened.');
        $requestStartedAt = now()->toIso8601String();
        $requestStartedClock = hrtime(true);
        $fileSizeBytes = filesize($audioPath);
        $diagnostics = [
            'audio_file_size_bytes' => $fileSizeBytes === false ? null : $fileSizeBytes,
            'audio_duration_seconds' => $audioDurationSeconds !== null && is_finite($audioDurationSeconds) ? $audioDurationSeconds : null,
            'request_started_at' => $requestStartedAt,
            'job_attempt' => $jobAttempt,
        ];
        try {
            $response = $this->request(
                $credentials,
                max(1, (int) config('openai.whisper_http_timeout', 1800)),
                max(1, (int) config('openai.whisper_connect_timeout', 30)),
            )
                ->withHeaders($this->idempotencyHeaders($idempotencyKey))
                ->attach('file', $handle, basename($audioPath))
                ->post($this->url($configuration, '/audio/transcriptions'), [
                    'model' => 'whisper-1',
                    'language' => 'en',
                    'response_format' => 'verbose_json',
                    'timestamp_granularities[]' => 'word',
                ]);
            $requestDurationMs = (int) round((hrtime(true) - $requestStartedClock) / 1_000_000);
        } catch (\Throwable $exception) {
            $requestDurationMs = (int) round((hrtime(true) - $requestStartedClock) / 1_000_000);
            Log::warning('OpenAI Whisper-1 timing request failed.', $diagnostics + [
                'request_ended_at' => now()->toIso8601String(),
                'request_duration_ms' => $requestDurationMs,
                'http_status' => null,
                'openai_request_id' => null,
                'curl_error_code' => $this->curlErrorCode($exception->getMessage()),
                'curl_error_message' => $this->safeDiagnosticMessage($exception->getMessage()),
                'exception_class' => $exception::class,
            ]);
            throw $exception;
        } finally {
            fclose($handle);
        }
        $apiDuration = is_numeric($response->json('duration')) ? (float) $response->json('duration') : null;
        $diagnostics['audio_duration_seconds'] = $apiDuration ?? $diagnostics['audio_duration_seconds'];
        $diagnostics += [
            'request_ended_at' => now()->toIso8601String(),
            'request_duration_ms' => $requestDurationMs,
            'http_status' => $response->status(),
            'openai_request_id' => $response->header('x-request-id'),
        ];
        if (!$response->successful()) {
            Log::warning('OpenAI Whisper-1 timing request returned an HTTP error.', $diagnostics);
        } else {
            Log::info('OpenAI Whisper-1 timing request completed.', $diagnostics);
        }
        $this->assertSuccessful($response);
        $body = $response->json();
        if (!is_array($body) || !is_string($body['text'] ?? null) || trim($body['text']) === ''
            || !is_numeric($body['duration'] ?? null) || !is_array($body['words'] ?? null) || $body['words'] === []) {
            throw new AiProviderException('invalid_word_timestamps', 'Whisper-1 returned no usable verbose word-timestamp response.', $response->status());
        }
        return [
            'text' => $body['text'],
            'duration_seconds' => (float) $body['duration'],
            'words' => $body['words'],
            'raw_response' => $response->body(),
            'request_duration_ms' => $requestDurationMs,
            'usage' => $this->usage($body),
            'request_reference' => $response->header('x-request-id'),
        ];
    }

    public function translate(array $configuration, array $input): array
    {
        $response = $this->request($input['credentials'])->withHeaders($this->idempotencyHeaders($input['idempotency_key'] ?? null))->post($this->url($configuration, '/chat/completions'), [
            'model' => $input['model'],
            'messages' => [
                ['role' => 'system', 'content' => 'Translate the supplied text faithfully into '.$input['target_language'].'. Preserve meaning; do not add or omit content. Preserve personal names, Bible book names, Bible references, chapter and verse numbers, and quotation boundaries exactly. Keep theological terms unchanged when there is no clear standard equivalent in the target language. Do not add commentary. Return only the translation.'],
                ['role' => 'user', 'content' => $input['text']],
            ],
        ]);
        $this->assertSuccessful($response);
        $body = $response->json();
        return [
            'text' => (string) ($body['choices'][0]['message']['content'] ?? ''),
            'usage' => $this->usage($body), 'request_reference' => $response->header('x-request-id'),
        ];
    }

    public function translateSubtitleCues(array $configuration, array $input): array
    {
        $response = $this->request($input['credentials'])->withHeaders($this->idempotencyHeaders($input['idempotency_key'] ?? null))->post($this->url($configuration, '/chat/completions'), [
            'model' => $input['model'],
            'response_format' => ['type' => 'json_object'],
            'messages' => [
                ['role' => 'system', 'content' => 'Translate each supplied subtitle cue faithfully into natural Filipino. Preserve meaning, names, Bible book names, references, numbers, punctuation intent, and theological terms. Use adjacent context only to resolve references and terminology. Do not add or omit meaning. Keep every cue ID exactly once and in the same order. Do not split, merge, renumber, or reorder cues. Keep each translation concise enough for its original subtitle timing. Return only JSON with shape {"cues":[{"index":1,"text":"..."}]} .'],
                ['role' => 'user', 'content' => json_encode(['context_before' => $input['context_before'] ?? [], 'cues' => $input['cues'] ?? [], 'context_after' => $input['context_after'] ?? []], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)],
            ],
        ]);
        $this->assertSuccessful($response);
        $body = $response->json();
        $content = $body['choices'][0]['message']['content'] ?? null;
        if (!is_string($content)) throw new RuntimeException('The translation provider returned no Filipino cue data.');
        try { $translated = json_decode($content, true, flags: JSON_THROW_ON_ERROR); }
        catch (\JsonException) { throw new RuntimeException('The translation provider returned malformed Filipino cue data.'); }
        if (!is_array($translated['cues'] ?? null)) throw new RuntimeException('The translation provider returned no Filipino cue list.');
        return ['cues' => $translated['cues'], 'usage' => $this->usage($body), 'request_reference' => $response->header('x-request-id')];
    }

    private function request(array $credentials, int $timeoutSeconds = 90, int $connectTimeoutSeconds = 10)
    {
        $key = $credentials['api_key'] ?? null;
        if (!is_string($key) || trim($key) === '') throw new RuntimeException('The provider credential is not configured.');
        return Http::acceptJson()->withToken($key)->timeout($timeoutSeconds)->connectTimeout($connectTimeoutSeconds);
    }

    private function curlErrorCode(string $message): ?int
    {
        return preg_match('/cURL error\s+(\d+)/i', $message, $matches) === 1 ? (int) $matches[1] : null;
    }

    private function safeDiagnosticMessage(string $message): string
    {
        if (preg_match('/cURL error\s+\d+\s*:\s*([^\r\n]+)/i', $message, $matches) !== 1) {
            return 'Request failed before a response was received.';
        }

        $message = $matches[1];
        $message = preg_replace('/Authorization\s*:\s*[^\s,;]+(?:\s+[^\s,;]+)?/i', 'Authorization: [redacted]', $message) ?? '';
        $message = preg_replace('/Bearer\s+[^\s,;]+/i', 'Bearer [redacted]', $message) ?? '';
        $message = preg_replace('/\bsk-[A-Za-z0-9_-]+/i', '[redacted-api-key]', $message) ?? '';
        return mb_substr($message, 0, 500);
    }

    private function url(array $configuration, string $path): string
    {
        return rtrim($configuration['endpoint'] ?: 'https://api.openai.com/v1', '/').$path;
    }

    private function assertSuccessful(Response $response): void
    {
        if ($response->successful()) return;

        $status = $response->status();
        $providerCode = $response->json('error.code');
        $providerType = $response->json('error.type');
        $code = is_string($providerCode) ? $providerCode : (is_string($providerType) ? $providerType : 'provider_error');

        [$safeCode, $message] = match (true) {
            $status === 401 => ['invalid_credentials', 'The OpenAI API key was rejected. Check the key and try again.'],
            in_array($code, ['insufficient_quota', 'billing_hard_limit_reached'], true) => ['insufficient_credits', 'The OpenAI account has no available API credits or has reached its spending limit.'],
            $status === 403 => ['access_denied', 'The OpenAI account or API key does not have access to this request. Check account permissions and model access.'],
            $status === 404 || $code === 'model_not_found' => ['unsupported_model', 'The selected model is unavailable to this OpenAI account. Choose an available model and try again.'],
            $status === 429 => ['rate_limited', 'The OpenAI request limit was reached. Wait briefly and try again.'],
            $status >= 500 => ['provider_unavailable', 'OpenAI is temporarily unavailable. Try again later.'],
            $status === 400 => ['invalid_request', 'OpenAI rejected the request. Check the selected model and request settings.'],
            default => ['provider_error', 'OpenAI could not complete the request (HTTP '.$status.').'],
        };

        throw new AiProviderException($safeCode, $message, $status);
    }

    private function usage(array $body): array
    {
        $usage = $body['usage'] ?? [];
        return array_filter([
            'audio_minutes' => isset($usage['seconds']) ? $usage['seconds'] / 60 : null,
            'input_tokens' => $usage['prompt_tokens'] ?? $usage['input_tokens'] ?? null,
            'output_tokens' => $usage['completion_tokens'] ?? $usage['output_tokens'] ?? null,
        ], fn ($value) => $value !== null);
    }

    private function idempotencyHeaders(mixed $key): array
    {
        return is_string($key) && preg_match('/^[A-Za-z0-9._:-]{8,100}$/', $key)
            ? ['Idempotency-Key' => $key]
            : [];
    }
}
