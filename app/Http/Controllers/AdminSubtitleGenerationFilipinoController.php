<?php

namespace App\Http\Controllers;

use App\Models\Lesson;
use App\Services\AiOperationService;
use App\Services\SubtitleGenerationFilipinoWorkflowService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class AdminSubtitleGenerationFilipinoController extends Controller
{
    public function queue(Request $request, Lesson $lesson, string $generation, SubtitleGenerationFilipinoWorkflowService $workflow, AiOperationService $operations)
    {
        $data = $request->validate(['english_version_uuid' => ['required', 'uuid']]);
        try { $queued = $workflow->queue($lesson, $generation, $data['english_version_uuid'], $operations); }
        catch (RuntimeException $exception) { throw ValidationException::withMessages(['translation' => $exception->getMessage()]); }
        return response()->json(['operation_id' => $queued['usage_id'], 'status' => $queued['status'], 'generation_uuid' => $generation,
            'source_english_version_uuid' => $data['english_version_uuid'], 'already_submitted' => $queued['already_submitted'] ?? false],
            ($queued['already_submitted'] ?? false) ? 200 : 202, ['Cache-Control' => 'private, no-store']);
    }

    public function review(Lesson $lesson, string $generation, int $operation, SubtitleGenerationFilipinoWorkflowService $workflow)
    {
        try { return response()->json($workflow->review($lesson, $generation, $operation), 200, ['Cache-Control' => 'private, no-store']); }
        catch (RuntimeException $exception) { throw ValidationException::withMessages(['translation' => $exception->getMessage()]); }
    }

    public function saveDraft(Request $request, Lesson $lesson, string $generation, int $operation, SubtitleGenerationFilipinoWorkflowService $workflow)
    {
        $data = $request->validate(['srt_text' => ['required', 'string', 'max:5000000']]);
        try { return response()->json($workflow->saveDraft($lesson, $generation, $operation, $data['srt_text']), 200, ['Cache-Control' => 'private, no-store']); }
        catch (RuntimeException $exception) { throw ValidationException::withMessages(['srt_text' => $exception->getMessage()]); }
    }

    public function approve(Request $request, Lesson $lesson, string $generation, int $operation, SubtitleGenerationFilipinoWorkflowService $workflow)
    {
        $request->validate(['srt_file' => ['nullable', 'file', 'max:5120'], 'srt_text' => ['nullable', 'string', 'max:5000000', 'prohibits:srt_file']]);
        try { $version = $workflow->approve($lesson, $generation, $operation, (int) $request->user()->id, $request->file('srt_file'), $request->input('srt_text')); }
        catch (RuntimeException $exception) { throw ValidationException::withMessages(['subtitle' => $exception->getMessage()]); }
        return response()->json(['lesson_id' => $lesson->id, ...$version,
            'download_url' => route('admin.subtitles.generation-filipino-download', [$lesson->id, $generation, $version['version_id']])], 201, ['Cache-Control' => 'private, no-store']);
    }

    public function download(Lesson $lesson, string $generation, string $version, SubtitleGenerationFilipinoWorkflowService $workflow)
    {
        try { $approved = $workflow->approvedVersion($lesson, $generation, $version); }
        catch (RuntimeException) { abort(404, 'The approved Filipino subtitle version is unavailable.'); }
        return response(Storage::disk('local')->get($approved['path']), 200, [
            'Content-Type' => 'application/x-subrip; charset=UTF-8', 'Content-Disposition' => 'attachment; filename="lesson-'.$lesson->id.'-fil.srt"',
            'Cache-Control' => 'private, no-store, no-cache, must-revalidate', 'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
