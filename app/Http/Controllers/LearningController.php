<?php

namespace App\Http\Controllers;

use App\Models\Category;
use App\Models\Lesson;
use App\Models\StudentLessonProgress;
use App\Models\StudentCategoryProgress;
use App\Models\User;
use App\Models\SiteSetting;
use App\Models\ZoomSession;
use App\Models\StudentMilestoneResponse;
use App\Services\StudentPaceGroupAssigner;
use App\Support\StudentLessonAccess;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

class LearningController extends Controller
{
    public function index(Request $request)
    {
        $studentId = $request->user()->id;
        $categories = Category::query()->where('is_active', true)->with(['lessons' => function ($query) use ($studentId) {
            $query->where('is_published', true)->with([
                'progress' => fn ($progress) => $progress->where('student_id', $studentId),
                'realizations' => fn ($realizations) => $realizations->where('student_id', $studentId)->orderByDesc('id'),
            ]);
        }])->orderBy('sort_order')->orderBy('id')->get();
        $allowedLessonIds = array_fill_keys(StudentLessonAccess::allowedLessonIds($studentId, $categories), true);
        $categories = $categories->map(function (Category $category) use ($studentId, $allowedLessonIds) {
            $completed = $category->lessons->filter(fn ($lesson) => $lesson->progress->contains('is_completed', true))->count();
            $lessons = $category->lessons->map(function ($lesson) use ($studentId, $allowedLessonIds) {
                $progress = $lesson->progress->first();
                $hasRealization = $lesson->realizations->isNotEmpty();
                $isUnlocked = isset($allowedLessonIds[$lesson->id]);

                return [
                'id' => $lesson->id,
                    'thumbnail_url' => $lesson->thumbnail_path ? Storage::disk('public')->url($lesson->thumbnail_path) : null,
                    'title' => $lesson->title,
                    'description' => $lesson->description,
                    'video_stream_url' => null,
                    'has_video' => (bool) $lesson->video_path,
                    'duration_seconds' => $lesson->duration_seconds,
                    'required_watch_percentage' => (int) ($lesson->required_watch_percentage ?? 50),
                    'sort_order' => $lesson->sort_order,
                    'is_unlocked' => $isUnlocked,
                    'realization_submitted' => $hasRealization,
                    'realization_questions' => $lesson->realizations->first()?->questions,
                    'realization_text' => $lesson->realizations->first()?->realization,
                    'progress' => $progress ? ['last_position_seconds' => $progress->last_position_seconds, 'furthest_position_seconds' => (int) ($progress->furthest_position_seconds ?? $progress->last_position_seconds), 'verified_watched_intervals' => $progress->verified_watched_intervals ?? [], 'watched_seconds' => $progress->watched_seconds, 'progress_percentage' => $progress->progress_percentage, 'is_completed' => $progress->is_completed, 'last_watched_at' => $progress->last_watched_at, 'sync_revision' => (int) ($progress->sync_revision ?? 0)] : null,
                ];
            });

            return ['id' => $category->id, 'name' => $category->name, 'description' => $category->description, 'thumbnail_url' => $category->thumbnail_path ? Storage::disk('public')->url($category->thumbnail_path) : null, 'background_color' => $category->background_color, 'enable_first_lesson_access' => $category->enable_first_lesson_access, 'unlock_all_lessons' => $category->unlock_all_lessons, 'completed_lessons' => $completed, 'total_lessons' => $lessons->count(), 'progress_percentage' => $lessons->count() ? round($completed / $lessons->count() * 100, 1) : 0, 'lessons' => $lessons];
        });
        $setting = DB::table('student_enrollment_settings')->where('student_id',$request->user()->id)->first() ?: DB::table('enrollment_settings')->where('id', 1)->first();
        $eligible = !$setting || !$setting->enabled;
        if (!$eligible && $setting->category_id && $setting->lesson_number > 0) {
            $required = Category::find($setting->category_id)?->lessons()->where('is_published', true)->orderBy('sort_order')->orderBy('id')->skip($setting->lesson_number - 1)->first();
            $eligible = $required && $request->user()->lessonProgress()->where('lesson_id', $required->id)->where('is_completed', true)->exists();
        }
        $form = $request->user()->enrollmentForms()->latest('revision')->first();
        return response()->json(['categories' => $categories, 'enrollment' => ['eligible'=>(bool)$eligible, 'requirement_enabled'=>(bool)($setting->enabled ?? false), 'category_name'=>Category::find($setting->category_id ?? 0)?->name, 'lesson_number'=>(int)($setting->lesson_number ?? 0), 'status'=>$form?->status ?? 'not_started', 'revision_reason'=>$form?->revision_reason], 'milestone' => $this->milestoneFor($request->user())]);
    }

    public function submitMilestoneResponse(Request $request)
    {
        $data = $request->validate(['response' => ['required','string','min:3','max:10000']]);
        $student = $request->user();
        $settings = json_decode((string) SiteSetting::where('key', 'lesson_milestone')->value('value'), true) ?: [];
        abort_unless(($settings['enabled'] ?? false) && !empty($settings['lesson_id']) && !empty($settings['zoom_session_id']), 404);
        abort_unless($student->lessonProgress()->where('lesson_id', $settings['lesson_id'])->where('is_completed', true)->exists(), 403, 'Complete the milestone lesson before submitting a response.');
        $session = ZoomSession::find($settings['zoom_session_id']);
        abort_unless($session && $session->scheduled_at && $session->scheduled_at->isFuture(), 422, 'This milestone meeting is no longer upcoming.');
        $key = hash('sha256', $settings['lesson_id'].'|'.$settings['zoom_session_id']);
        $response = StudentMilestoneResponse::firstOrCreate(['student_id' => $student->id, 'milestone_key' => $key], [
            'lesson_id' => $settings['lesson_id'], 'zoom_session_id' => $session->id, 'scheduled_at' => $session->scheduled_at,
            'response' => trim($data['response']), 'submitted_at' => now(),
        ]);
        return response()->json(['submitted' => true, 'response' => $response->response], $response->wasRecentlyCreated ? 201 : 200);
    }

    private function milestoneFor(User $student): ?array
    {
        $settings = json_decode((string) SiteSetting::where('key', 'lesson_milestone')->value('value'), true) ?: [];
        if (!($settings['enabled'] ?? false) || empty($settings['lesson_id']) || empty($settings['zoom_session_id'])) return null;
        $session = ZoomSession::whereKey($settings['zoom_session_id'])->where('is_active', true)->whereNotNull('zoom_meeting_id')->first();
        if (!$session || !$session->scheduled_at || $session->scheduled_at->isPast()) return null;
        $lesson = Lesson::find($settings['lesson_id']);
        if (!$lesson) return null;
        $completed = $student->lessonProgress()->where('lesson_id', $lesson->id)->where('is_completed', true)->exists();
        if (!$completed) return null;
        $key = hash('sha256', $lesson->id.'|'.$session->id);
        $saved = StudentMilestoneResponse::where('student_id', $student->id)->where('milestone_key', $key)->first();
        $assignment = $student->zoomAssignments()->where('zoom_session_id', $session->id)->where('registration_status', 'registered')->first();
        return ['key' => $key, 'lesson_id' => $lesson->id, 'lesson_title' => $lesson->title,
            'message' => $settings['message'] ?? '', 'image_url' => !empty($settings['image_path']) ? Storage::disk('public')->url($settings['image_path']) : null,
            'scheduled_at' => $session->scheduled_at, 'response_submitted' => (bool)$saved,
            'response' => $saved?->response, 'join_url' => $assignment?->zoom_url];
    }

    public function myZoom(Request $request)
    {
        $student = $request->user();
        $membership = $student->zoomBatchMemberships()->where('status', 'active')->with('zoomBatch')->orderByDesc('id')->first();
        $meetings = collect();
        if ($membership) {
            $session = $membership->zoomBatch->zoomSessions()->whereNotNull('zoom_meeting_id')->orderByDesc('id')->first();
            $assignment = $session ? $student->zoomAssignments()->where('zoom_session_id', $session->id)->first() : null;
            $meetings->push([
                'id' => $session?->id ?? $membership->id,
                'pseudocode' => $student->pseudocode,
                'join_url' => $assignment?->registration_status === 'registered' ? $assignment->zoom_url : null,
                'registered_at' => $assignment?->registered_at,
                'batch_name' => $membership->zoomBatch->name,
                'topic' => $session?->title,
                'scheduled_at' => $session?->scheduled_at,
                'recurrence' => $session?->recurrence_config,
                'registration_status' => $assignment?->registration_status ?? 'pending',
                'registration_error' => $assignment?->registration_error,
            ]);
        }
        return response()->json(['pseudocode' => $student->pseudocode, 'meetings' => $meetings]);
    }

    public function video(Request $request, Lesson $lesson)
    {
        abort_unless($request->user()->is_learner, 403);
        $this->assertOfficialPlayerRequest($request);
        $playbackToken = (string) $request->query('playback');
        $this->validPlaybackSession($request, $lesson, $playbackToken);
        abort_unless(StudentLessonAccess::allows($request->user()->id, $lesson->id), 404);
        abort_unless($lesson->video_path && Storage::disk('local')->exists($lesson->video_path), 404);

        return $this->streamLessonVideo($request, $lesson, $this->playbackCacheKey($playbackToken));
    }

    public function memberStudentView(Request $request)
    {
        abort_unless($request->user()->role === 'member', 403);
        $data = $this->index($request)->getData(true);
        foreach ($data['categories'] as &$category) {
            foreach ($category['lessons'] as &$lesson) {
                $lesson['progress'] = null;
                $lesson['realization_submitted'] = false;
                $lesson['realization_questions'] = null;
                $lesson['realization_text'] = null;
            }
            unset($lesson);
        }
        unset($category);
        $data['milestone'] = null;
        $data['enrollment'] = ['eligible' => false, 'requirement_enabled' => false, 'category_name' => null, 'lesson_number' => 0, 'status' => 'not_started', 'revision_reason' => null];
        return response()->json($data, 200, ['Cache-Control' => 'private, no-store']);
    }

    public function startMemberPreview(Request $request, Lesson $lesson)
    {
        abort_unless($request->user()->role === 'member', 403);
        abort_unless($lesson->is_published && $lesson->category?->is_active && !$lesson->category?->trashed(), 404);
        abort_unless(StudentLessonAccess::allows($request->user()->id, $lesson->id, true), 404);
        abort_unless($lesson->video_path && Storage::disk('local')->exists($lesson->video_path), 404);
        $token = Str::random(64);
        $expiresAt = now()->addMinutes($this->playbackSessionMinutes());
        $cacheKey = 'member-preview:'.$request->user()->id.':'.$token;
        $sessionHash = hash_hmac('sha256', $request->session()->token(), config('app.key'));
        Cache::put($cacheKey, ['member_id' => $request->user()->id, 'lesson_id' => $lesson->id, 'session_hash' => $sessionHash, 'expires_at' => $expiresAt->timestamp], $expiresAt);
        return response()->json(['video_url' => url('/api/member/lessons/'.$lesson->id.'/video?preview='.$token), 'expires_in_seconds' => $expiresAt->diffInSeconds(now())], 200, ['Cache-Control' => 'private, no-store']);
    }

    public function memberPreviewVideo(Request $request, Lesson $lesson)
    {
        abort_unless($request->user()->role === 'member', 403);
        $token = (string) $request->query('preview');
        abort_unless(preg_match('/^[A-Za-z0-9]{64}$/', $token), 403);
        $cacheKey = 'member-preview:'.$request->user()->id.':'.$token;
        $session = Cache::get($cacheKey);
        abort_unless(is_array($session) && ($session['expires_at'] ?? 0) > now()->timestamp
            && (int) ($session['lesson_id'] ?? 0) === $lesson->id
            && (int) ($session['member_id'] ?? 0) === $request->user()->id
            && hash_equals((string) ($session['session_hash'] ?? ''), hash_hmac('sha256', $request->session()->token(), config('app.key'))), 403);
        $this->assertOfficialPlayerRequest($request);
        abort_unless($lesson->is_published && $lesson->category?->is_active && !$lesson->category?->trashed()
            && StudentLessonAccess::allows($request->user()->id, $lesson->id, true), 404);
        abort_unless($lesson->video_path && Storage::disk('local')->exists($lesson->video_path), 404);
        return $this->streamLessonVideo($request, $lesson, $cacheKey);
    }

    private function streamLessonVideo(Request $request, Lesson $lesson, string $sessionCacheKey)
    {

        $path = Storage::disk('local')->path($lesson->video_path);
        $size = filesize($path);
        $start = 0;
        $end = $size - 1;
        $status = 200;
        $headers = [
            'Content-Type' => Storage::disk('local')->mimeType($lesson->video_path) ?: 'application/octet-stream',
            'Accept-Ranges' => 'bytes',
            'Cache-Control' => 'private, no-store, no-cache, must-revalidate',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Disposition' => 'inline; filename="lesson-video"',
        ];
        if ($range = $request->header('Range')) {
            if (preg_match('/^bytes=(\d*)-(\d*)$/', trim($range), $matches) && ($matches[1] !== '' || $matches[2] !== '')) {
                if ($matches[1] === '' && $matches[2] !== '') {
                    $suffix = (int) $matches[2];
                    if ($suffix === 0) return response('', 416, ['Content-Range' => "bytes */{$size}", 'Accept-Ranges' => 'bytes']);
                    $start = max(0, $size - $suffix);
                } else {
                    $start = (int) $matches[1];
                    if ($matches[2] !== '') $end = min($end, (int) $matches[2]);
                }
                if ($start >= $size || $end < $start) {
                    return response('', 416, ['Content-Range' => "bytes */{$size}", 'Accept-Ranges' => 'bytes']);
                }
                $status = 206;
                $headers['Content-Range'] = "bytes {$start}-{$end}/{$size}";
            } else {
                return response('', 416, ['Content-Range' => "bytes */{$size}", 'Accept-Ranges' => 'bytes']);
            }
        }
        $length = $end - $start + 1;
        $headers['Content-Length'] = (string) $length;

        return response()->stream(function () use ($path, $start, $length, $sessionCacheKey): void {
            $file = fopen($path, 'rb');
            if ($file === false) return;
            fseek($file, $start);
            $remaining = $length;
            while ($remaining > 0 && !feof($file)) {
                $activeSession = Cache::get($sessionCacheKey);
                if (!is_array($activeSession) || ($activeSession['expires_at'] ?? 0) <= now()->timestamp) break;
                $chunk = fread($file, min(1024 * 1024, $remaining));
                if ($chunk === false || $chunk === '') break;
                echo $chunk;
                $remaining -= strlen($chunk);
            }
            fclose($file);
        }, $status, $headers);
    }

    public function startPlayback(Request $request, Lesson $lesson)
    {
        abort_unless(StudentLessonAccess::allows($request->user()->id, $lesson->id), 404);
        abort_unless($lesson->video_path && Storage::disk('local')->exists($lesson->video_path), 404);

        $token = Str::random(64);
        $expiresAt = now()->addMinutes($this->playbackSessionMinutes());
        Cache::put($this->playbackCacheKey($token), $this->playbackSessionData($request, $lesson, $expiresAt), $expiresAt);

        return response()->json($this->playbackSessionResponse($lesson, $token, $expiresAt));
    }

    public function renewPlayback(Request $request, Lesson $lesson)
    {
        $data = $request->validate(['playback_token' => ['required', 'string', 'size:64', 'regex:/^[A-Za-z0-9]+$/']]);
        $token = $data['playback_token'];
        $this->validPlaybackSession($request, $lesson, $token);
        abort_unless(StudentLessonAccess::allows($request->user()->id, $lesson->id), 404);

        $expiresAt = now()->addMinutes($this->playbackSessionMinutes());
        Cache::put($this->playbackCacheKey($token), $this->playbackSessionData($request, $lesson, $expiresAt), $expiresAt);

        return response()->json($this->playbackSessionResponse($lesson, $token, $expiresAt));
    }

    public function revokePlayback(Request $request, Lesson $lesson)
    {
        $data = $request->validate(['playback_token' => ['required', 'string', 'size:64', 'regex:/^[A-Za-z0-9]+$/']]);
        $this->validPlaybackSession($request, $lesson, $data['playback_token']);
        Cache::forget($this->playbackCacheKey($data['playback_token']));

        return response()->json(['revoked' => true]);
    }

    private function validPlaybackSession(Request $request, Lesson $lesson, string $token): array
    {
        abort_unless(preg_match('/^[A-Za-z0-9]{64}$/', $token), 403);
        $session = Cache::get($this->playbackCacheKey($token));
        abort_unless(is_array($session) && ($session['expires_at'] ?? 0) > now()->timestamp, 403);
        abort_unless(($session['student_id'] ?? null) === $request->user()->id, 403);
        abort_unless(($session['lesson_id'] ?? null) === $lesson->id, 403);
        $sessionHash = hash_hmac('sha256', $request->session()->token(), config('app.key'));
        abort_unless(is_string($session['session_hash'] ?? null) && hash_equals($session['session_hash'], $sessionHash), 403);

        return $session;
    }

    private function assertOfficialPlayerRequest(Request $request): void
    {
        $requestOrigin = $request->getSchemeAndHttpHost();
        $referer = $request->headers->get('referer');
        abort_unless(is_string($referer) && parse_url($referer, PHP_URL_SCHEME) && parse_url($referer, PHP_URL_HOST), 403);
        abort_unless($this->originOf($referer) === $requestOrigin, 403);

        $origin = $request->headers->get('origin');
        if (is_string($origin) && $origin !== '') {
            abort_unless($this->originOf($origin) === $requestOrigin, 403);
        }

        $fetchSite = $request->headers->get('Sec-Fetch-Site');
        if (is_string($fetchSite) && $fetchSite !== '') {
            abort_unless($fetchSite === 'same-origin', 403);
        }
        abort_unless($request->headers->get('Sec-Fetch-Dest') !== 'document', 403);
    }

    private function originOf(string $url): ?string
    {
        $scheme = parse_url($url, PHP_URL_SCHEME);
        $host = parse_url($url, PHP_URL_HOST);
        if (!is_string($scheme) || !is_string($host)) return null;
        $port = parse_url($url, PHP_URL_PORT);
        return strtolower($scheme).'://'.strtolower($host).($port ? ':'.$port : '');
    }

    private function playbackSessionData(Request $request, Lesson $lesson, $expiresAt): array
    {
        return [
            'student_id' => $request->user()->id,
            'lesson_id' => $lesson->id,
            'session_hash' => hash_hmac('sha256', $request->session()->token(), config('app.key')),
            'expires_at' => $expiresAt->timestamp,
        ];
    }

    private function playbackSessionResponse(Lesson $lesson, string $token, $expiresAt): array
    {
        return [
            'video_url' => route('lessons.video', ['lesson' => $lesson->id, 'playback' => $token], false),
            'expires_at' => $expiresAt->timestamp * 1000,
            'expires_in_seconds' => $this->playbackSessionMinutes() * 60,
            'playback_token' => $token,
        ];
    }

    private function playbackCacheKey(string $token): string
    {
        return 'lesson-playback:'.hash('sha256', $token);
    }

    private function playbackSessionMinutes(): int
    {
        return max(120, (int) config('video.playback_session_minutes', 180));
    }

    public function saveProgress(Request $request, Lesson $lesson, StudentPaceGroupAssigner $paceGroups)
    {
        abort_unless(StudentLessonAccess::allows($request->user()->id, $lesson->id), 404);
        $data = $request->validate([
            'position_seconds' => ['required', 'integer', 'min:0'],
            'is_playing' => ['required', 'boolean'],
            'sync' => ['sometimes', 'required', 'array'],
            'sync.update_id' => ['required_with:sync', 'string', 'max:100'],
            'sync.playback_session_id' => ['required_with:sync', 'string', 'max:100', 'regex:/^[A-Za-z0-9-]+$/'],
            'sync.sequence' => ['required_with:sync', 'integer', 'min:1'],
            'sync.base_revision' => ['required_with:sync', 'integer', 'min:0'],
            'sync.watched_intervals' => ['sometimes', 'array', 'max:500'],
            'sync.watched_intervals.*' => ['array', 'size:2'],
            'sync.watched_intervals.*.0' => ['numeric', 'min:0'],
            'sync.watched_intervals.*.1' => ['numeric', 'gt:0'],
        ]);
        $duration = $lesson->duration_seconds;
        abort_if(!$duration || $duration < 1, 422, 'Set the lesson duration before recording progress.');
        $position = min($data['position_seconds'], $duration);
        $now = now();

        $newlyCompleted = false;
        $sync = $data['sync'] ?? null;
        $syncOutcome = 'saved';
        $progress = DB::transaction(function () use ($request, $lesson, $position, $duration, $data, $sync, $now, &$newlyCompleted, &$syncOutcome) {
            if ($sync) {
                $duplicate = DB::table('lesson_progress_sync_updates')->where('update_id', $sync['update_id'])->first();
                if ($duplicate) {
                    abort_unless((int) $duplicate->student_id === (int) $request->user()->id && (int) $duplicate->lesson_id === (int) $lesson->id, 409, 'This synchronization ID is already in use.');
                    $syncOutcome = $duplicate->outcome === 'accepted' ? 'duplicate' : ($duplicate->outcome === 'stale-sequence' ? 'stale' : 'conflict');
                    return StudentLessonProgress::where('student_id', $request->user()->id)->where('lesson_id', $lesson->id)->firstOrFail();
                }
            }

            $progress = StudentLessonProgress::where('student_id', $request->user()->id)
                ->where('lesson_id', $lesson->id)
                ->lockForUpdate()
                ->first();

            if (!$progress) {
                $progress = new StudentLessonProgress(['student_id' => $request->user()->id, 'lesson_id' => $lesson->id]);
            }

            if ($sync) {
                $sameSession = hash_equals((string) ($progress->last_sync_session_id ?? ''), (string) $sync['playback_session_id']);
                $sequenceIsStale = ($sameSession && (int) $sync['sequence'] <= (int) ($progress->last_sync_sequence ?? 0))
                    || DB::table('lesson_progress_sync_updates')->where('student_id', $request->user()->id)->where('lesson_id', $lesson->id)
                        ->where('playback_session_id', $sync['playback_session_id'])->where('sequence', $sync['sequence'])->exists();
                $revisionConflict = (int) ($progress->sync_revision ?? 0) !== (int) $sync['base_revision'] && !$sameSession;
                if ($sequenceIsStale || $revisionConflict) {
                    $this->mergeUnverifiedIntervals($progress, $sync['watched_intervals'] ?? [], $duration);
                    $progress->save();
                    DB::table('lesson_progress_sync_updates')->insert([
                        'update_id' => $sync['update_id'], 'student_id' => $request->user()->id, 'lesson_id' => $lesson->id,
                        'playback_session_id' => $sync['playback_session_id'], 'sequence' => $sync['sequence'],
                        'outcome' => $sequenceIsStale ? 'stale-sequence' : 'revision-conflict',
                        'ack_revision' => (int) ($progress->sync_revision ?? 0), 'created_at' => $now, 'updated_at' => $now,
                    ]);
                    $syncOutcome = $sequenceIsStale ? 'stale' : 'conflict';
                    return $progress->fresh();
                }
            }

            $previousPosition = (int) ($progress->last_position_seconds ?? 0);
            $elapsedSeconds = $progress->last_watched_at
                ? max(0, $now->getTimestamp() - $progress->last_watched_at->getTimestamp())
                : 0;
            $positionAdvance = $position - $previousPosition;

            // Credit only plausible, forward playback observed between server-timed heartbeats.
            // A seek can update the resume pointer, but cannot accrue watch time for the jump.
            if ($progress->is_playing && $positionAdvance > 0 && $positionAdvance <= ($elapsedSeconds * 2) + 2) {
                $creditedEnd = min($position, $previousPosition + min($elapsedSeconds, $positionAdvance, 15));
                $this->mergeVerifiedIntervals($progress, [[$previousPosition, $creditedEnd]], $duration);
            }

            $progress->last_position_seconds = $position;
            $progress->furthest_position_seconds = max((int) ($progress->furthest_position_seconds ?? 0), $previousPosition, $position);
            // Retain the legacy server-verified watched-time total for existing records; new intervals
            // use a union so replaying the same segment never adds coverage again.
            $coveredSeconds = max((int) ($progress->watched_seconds ?? 0), $this->verifiedCoverageSeconds($progress->verified_watched_intervals ?? []));
            $progress->watched_seconds = $coveredSeconds;
            $progress->progress_percentage = round(min(100, ($coveredSeconds / $duration) * 100), 2);
            $progress->started_at ??= $now;
            $progress->last_watched_at = $now;
            $progress->is_playing = $data['is_playing'];
            $progress->sync_revision = (int) ($progress->sync_revision ?? 0) + 1;
            if ($sync) {
                $progress->last_sync_session_id = $sync['playback_session_id'];
                $progress->last_sync_sequence = $sync['sequence'];
                $this->mergeUnverifiedIntervals($progress, $sync['watched_intervals'] ?? [], $duration);
            }

            $hasRealization = DB::table('student_realizations')->where('student_id', $request->user()->id)->where('lesson_id', $lesson->id)->exists();
            $complete = $coveredSeconds >= (int) ceil($duration * ((int) ($lesson->required_watch_percentage ?? 50) / 100)) && $hasRealization;
            if ($complete) {
                $newlyCompleted = !$progress->is_completed;
                $progress->is_completed = true;
                $progress->completed_at ??= $now;
            }
            $progress->save();

            if ($sync) {
                DB::table('lesson_progress_sync_updates')->insert([
                    'update_id' => $sync['update_id'], 'student_id' => $request->user()->id, 'lesson_id' => $lesson->id,
                    'playback_session_id' => $sync['playback_session_id'], 'sequence' => $sync['sequence'],
                    'outcome' => 'accepted', 'ack_revision' => (int) $progress->sync_revision,
                    'created_at' => $now, 'updated_at' => $now,
                ]);
                $syncOutcome = 'accepted';
            }

            StudentCategoryProgress::refreshForStudentCategory($request->user()->id, $lesson->category_id);

            return $progress->fresh();
        });

        if ($newlyCompleted) $paceGroups->recalculateStudent($request->user()->id);

        return response()->json(['progress' => $progress, 'sync' => $sync ? [
            'status' => $syncOutcome, 'acknowledged' => true, 'update_id' => $sync['update_id'],
            'revision' => (int) ($progress->sync_revision ?? 0), 'position_accepted' => in_array($syncOutcome, ['accepted', 'duplicate'], true),
            'watched_intervals_verified' => false,
        ] : null]);
    }

    private function mergeUnverifiedIntervals(StudentLessonProgress $progress, array $incoming, int $duration): void
    {
        $intervals = $progress->unverified_watched_intervals ?? [];
        foreach ($incoming as $interval) {
            if (!is_array($interval) || count($interval) !== 2 || !is_numeric($interval[0]) || !is_numeric($interval[1])) continue;
            $start = max(0, min($duration, (int) floor((float) $interval[0])));
            $end = max(0, min($duration, (int) ceil((float) $interval[1])));
            if ($end > $start) $intervals[] = [$start, $end];
        }
        usort($intervals, fn ($a, $b) => $a[0] <=> $b[0]);
        $merged = [];
        foreach ($intervals as $interval) {
            $last = count($merged) - 1;
            if ($last >= 0 && $interval[0] <= $merged[$last][1] + 1) $merged[$last][1] = max($merged[$last][1], $interval[1]);
            else $merged[] = $interval;
        }
        $progress->unverified_watched_intervals = array_slice($merged, 0, 1000);
    }

    private function mergeVerifiedIntervals(StudentLessonProgress $progress, array $incoming, int $duration): void
    {
        $intervals = $progress->verified_watched_intervals ?? [];
        foreach ($incoming as $interval) {
            $start = max(0, min($duration, (int) floor((float) $interval[0])));
            $end = max(0, min($duration, (int) ceil((float) $interval[1])));
            if ($end > $start) $intervals[] = [$start, $end];
        }
        usort($intervals, fn ($a, $b) => $a[0] <=> $b[0]);
        $merged = [];
        foreach ($intervals as $interval) {
            $last = count($merged) - 1;
            if ($last >= 0 && $interval[0] <= $merged[$last][1] + 1) $merged[$last][1] = max($merged[$last][1], $interval[1]);
            else $merged[] = $interval;
        }
        $progress->verified_watched_intervals = array_slice($merged, 0, 1000);
    }

    private function verifiedCoverageSeconds(array $intervals): int
    {
        return array_sum(array_map(fn ($interval) => max(0, (int) $interval[1] - (int) $interval[0]), $intervals));
    }

    public function students()
    {
        return response()->json(['students' => User::where('is_learner', true)->select('id', 'name', 'email', 'created_at')->withCount(['lessonProgress as completed_lessons_count' => fn ($q) => $q->where('is_completed', true)])->orderBy('name')->paginate(25)]);
    }


}
