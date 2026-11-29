<?php

namespace App\Http\Controllers;

use App\Models\Lesson;
use App\Services\SubtitleGenerationEnglishApprovalService;
use App\Services\SubtitleGenerationAggregator;
use App\Services\SubtitleGenerationTimestampCorrectionService;
use App\Services\TimestampCorrectionConflictException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class AdminSubtitleGenerationController extends Controller
{
    public function timestampReview(Lesson $lesson, string $generation, SubtitleGenerationTimestampCorrectionService $corrections)
    {
        try {
            return response()->json($corrections->review($lesson, $generation), 200, [
                'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff',
            ]);
        } catch (RuntimeException $exception) {
            throw ValidationException::withMessages(['generation' => $exception->getMessage()]);
        }
    }

    public function saveTimestampCorrection(Request $request, Lesson $lesson, string $generation, int $chunk, int $sourceWord,
        SubtitleGenerationTimestampCorrectionService $corrections)
    {
        $data = $request->validate([
            'word_position' => ['required', 'integer', 'min:1'],
            'start_seconds' => ['required', 'numeric'], 'end_seconds' => ['required', 'numeric'],
            'expected_revision' => ['nullable', 'integer', 'min:1'],
        ]);
        try {
            $saved = $corrections->save($lesson, $generation, $chunk, $sourceWord, (int) $data['word_position'],
                $data['start_seconds'], $data['end_seconds'], (int) $request->user()->id,
                isset($data['expected_revision']) ? (int) $data['expected_revision'] : null);
            return response()->json($saved, 200, ['Cache-Control' => 'private, no-store']);
        } catch (TimestampCorrectionConflictException $exception) {
            return response()->json([
                'message' => $exception->getMessage(),
                'current_revision' => $exception->currentRevision,
                'current_start_seconds' => $exception->currentStart,
                'current_end_seconds' => $exception->currentEnd,
            ], 409, ['Cache-Control' => 'private, no-store']);
        } catch (RuntimeException $exception) {
            throw ValidationException::withMessages(['timestamp' => $exception->getMessage()]);
        }
    }

    public function retryAggregation(Lesson $lesson, string $generation, SubtitleGenerationAggregator $aggregator)
    {
        try {
            if (!\App\Models\SubtitleGeneration::query()->where('lesson_id', $lesson->id)->where('uuid', $generation)->exists()) {
                throw new RuntimeException('This generation does not belong to the requested lesson.');
            }
            $result = $aggregator->coordinate($generation);
            if (!in_array($result, ['ready', 'needs_timestamp_review'], true)) {
                throw new RuntimeException('This active generation could not be aggregated: '.$result.'.');
            }
            return response()->json(['generation_uuid' => $generation, 'status' => $result], 200,
                ['Cache-Control' => 'private, no-store']);
        } catch (RuntimeException $exception) {
            throw ValidationException::withMessages(['generation' => $exception->getMessage()]);
        }
    }

    public function review(Lesson $lesson, string $generation, SubtitleGenerationEnglishApprovalService $approvals)
    {
        try {
            return response()->json($approvals->review($lesson, $generation), 200, [
                'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff',
            ]);
        } catch (RuntimeException $exception) {
            throw ValidationException::withMessages(['generation' => $exception->getMessage()]);
        }
    }

    public function saveDraft(Request $request, Lesson $lesson, string $generation, SubtitleGenerationEnglishApprovalService $approvals)
    {
        $data = $request->validate(['srt_text' => ['required', 'string', 'max:5000000']]);
        try {
            return response()->json($approvals->saveDraft($lesson, $generation, $data['srt_text']), 200, [
                'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff',
            ]);
        } catch (RuntimeException $exception) {
            throw ValidationException::withMessages(['srt_text' => $exception->getMessage()]);
        }
    }

    public function approve(Request $request, Lesson $lesson, string $generation, SubtitleGenerationEnglishApprovalService $approvals)
    {
        $request->validate([
            'srt_file' => ['nullable', 'file', 'max:5120'],
            'srt_text' => ['nullable', 'string', 'max:5000000', 'prohibits:srt_file'],
        ]);
        try {
            $version = $approvals->approve($lesson, $generation, (int) $request->user()->id,
                $request->file('srt_file'), $request->input('srt_text'));
        } catch (RuntimeException $exception) {
            throw ValidationException::withMessages(['subtitle' => $exception->getMessage()]);
        }

        return response()->json([
            'lesson_id' => $lesson->id,
            'generation_uuid' => $generation,
            'version_id' => $version['version_id'],
            'version_number' => $version['version_number'],
            'sha256' => $version['sha256'],
            'approved_at' => $version['approved_at'],
            'download_url' => route('admin.subtitles.generation-download', [$lesson->id, $generation, $version['version_id']]),
        ], 201, ['Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
    }

    public function download(Lesson $lesson, string $generation, string $version, SubtitleGenerationEnglishApprovalService $approvals)
    {
        try {
            $approved = $approvals->approvedVersion($lesson, $generation, $version);
        } catch (RuntimeException) {
            abort(404, 'The approved English subtitle version is unavailable.');
        }
        return response(Storage::disk('local')->get($approved['path']), 200, [
            'Content-Type' => 'application/x-subrip; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="lesson-'.$lesson->id.'-en.srt"',
            'Cache-Control' => 'private, no-store, no-cache, must-revalidate',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
