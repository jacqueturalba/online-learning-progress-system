<?php

use App\Models\AiOperationUsage;
use App\Models\Category;
use App\Models\Lesson;
use App\Models\LessonSubtitleTrack;
use App\Models\User;
use App\Services\ApprovedSubtitleService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Http\UploadedFile;

uses(RefreshDatabase::class);

function studentSubtitlePlaybackCategory(): Category
{
    return Category::create([
        'name' => 'Student subtitle playback '.str()->uuid(),
        'sort_order' => 1,
        'is_active' => true,
        'unlock_all_lessons' => false,
    ]);
}

function studentSubtitlePlaybackLesson(Category $category, int $sortOrder = 1): Lesson
{
    return Lesson::create([
        'category_id' => $category->id,
        'title' => 'Subtitle playback lesson '.$sortOrder,
        'sort_order' => $sortOrder,
        'duration_seconds' => 90,
        'is_published' => true,
    ]);
}

function studentSubtitlePlaybackUser(string $role = 'student'): User
{
    return User::create([
        'name' => 'Subtitle playback '.$role,
        'email' => 'subtitle-playback-'.$role.'-'.str()->uuid().'@example.test',
        'password' => 'not-a-real-password',
        'role' => $role,
        'email_verified_at' => now(),
    ]);
}

function approveStudentEnglishTrack(Lesson $lesson, string $srt): array
{
    $path = 'whisperx-alignments/'.$lesson->id.'/student-track/aligned.srt';
    Storage::disk('local')->put($path, $srt);
    $operation = AiOperationUsage::query()->create([
        'service' => 'whisperx_alignment', 'model' => 'whisperx-3.8.6', 'lesson_id' => $lesson->id,
        'status' => 'succeeded', 'idempotency_key' => 'student-track-en-'.str()->uuid(),
        'request_fingerprint' => hash('sha256', $srt), 'result' => [
            'approval_status' => 'pending_admin_review', 'outputs' => ['srt' => $path],
        ],
    ]);
    $version = app(ApprovedSubtitleService::class)->approve($lesson, $operation, 'en', 1, null, $srt);
    LessonSubtitleTrack::create(['lesson_id' => $lesson->id, 'language' => 'en', 'label' => 'English', 'source_type' => 'ai_generated', 'filename' => 'english.srt', 'format' => 'srt', 'original_path' => $version['path'], 'final_path' => $version['path'], 'approval_status' => 'approved', 'approved_at' => now(), 'student_enabled' => true, 'is_default' => true]);

    return [$operation, $version, $path];
}

function approveStudentFilipinoTrack(Lesson $lesson, string $srt, string $text): array
{
    $path = 'subtitle-drafts/'.$lesson->id.'/student-track/fil.srt';
    Storage::disk('local')->put($path, $srt);
    $operation = AiOperationUsage::query()->create([
        'service' => 'translation', 'model' => 'gpt-4o-mini', 'lesson_id' => $lesson->id,
        'status' => 'succeeded', 'idempotency_key' => 'student-track-fil-'.str()->uuid(),
        'request_fingerprint' => hash('sha256', $text), 'result' => [
            'text' => $text,
            'target_language' => 'Filipino',
            'subtitle_draft' => ['text' => $text, 'srt_path' => $path, 'srt_sha256' => hash('sha256', $srt)],
        ],
    ]);
    $version = app(ApprovedSubtitleService::class)->approve($lesson, $operation, 'fil', 1);
    LessonSubtitleTrack::create(['lesson_id' => $lesson->id, 'language' => 'fil', 'label' => 'Filipino', 'source_type' => 'ai_generated', 'filename' => 'filipino.srt', 'format' => 'srt', 'original_path' => $version['path'], 'final_path' => $version['path'], 'approval_status' => 'approved', 'approved_at' => now(), 'student_enabled' => true]);

    return [$operation, $version, $path];
}

it('serves the current approved English SRT as timed WebVTT without changing the source file', function () {
    Storage::fake('local');
    $lesson = studentSubtitlePlaybackLesson(studentSubtitlePlaybackCategory());
    $student = studentSubtitlePlaybackUser();
    $srt = "1\n00:00:01,250 --> 00:00:03,750\nHello, world.\n";
    [, , $sourcePath] = approveStudentEnglishTrack($lesson, $srt);
    $sourceHash = hash('sha256', Storage::disk('local')->get($sourcePath));

    $tracks = $this->actingAs($student)->getJson('/api/lessons/'.$lesson->id.'/subtitles')
        ->assertOk()->assertJsonCount(1, 'tracks')->assertJsonPath('tracks.0.language', 'en')
        ->assertJsonPath('tracks.0.label', 'English')->assertJsonMissingPath('tracks.0.path')->json('tracks');
    $response = $this->get($tracks[0]['url']);

    $response->assertOk()->assertHeader('Content-Type', 'text/vtt; charset=UTF-8')
        ->assertHeader('Content-Disposition', 'inline; filename="lesson-'.$lesson->id.'-en.vtt"')
        ->assertSee('WEBVTT', false)->assertSee('00:00:01.250 --> 00:00:03.750', false)
        ->assertSee('Hello, world.', false)->assertDontSee('whisperx-alignments', false);
    expect(hash('sha256', Storage::disk('local')->get($sourcePath)))->toBe($sourceHash);
});

it('serves an approved Filipino track independently', function () {
    Storage::fake('local');
    $lesson = studentSubtitlePlaybackLesson(studentSubtitlePlaybackCategory());
    $student = studentSubtitlePlaybackUser();
    $srt = "1\n00:00:02,000 --> 00:00:04,000\nKumusta, mundo.\n";
    approveStudentFilipinoTrack($lesson, $srt, 'Kumusta, mundo.');

    $tracks = $this->actingAs($student)->getJson('/api/lessons/'.$lesson->id.'/subtitles')
        ->assertOk()->assertJsonCount(1, 'tracks')->assertJsonPath('tracks.0.language', 'fil')->json('tracks');
    $this->get($tracks[0]['url'])->assertOk()->assertSee('00:00:02.000 --> 00:00:04.000', false)
        ->assertSee('Kumusta, mundo.', false);
});

it('finalizes an approved Filipino download into one visible disabled playback track', function () {
    Storage::fake('local');
    $lesson = studentSubtitlePlaybackLesson(studentSubtitlePlaybackCategory());
    $admin = studentSubtitlePlaybackUser('admin');
    [$operation, $version] = approveStudentFilipinoTrack($lesson, "1\n00:00:02,000 --> 00:00:04,000\nKumusta, mundo.\n", 'Kumusta, mundo.');
    LessonSubtitleTrack::query()->where('lesson_id', $lesson->id)->delete();

    $url = '/api/admin/lessons/'.$lesson->id.'/subtitle-tracks/finalize/fil';
    $first = $this->actingAs($admin)->postJson($url)->assertOk()
        ->assertJsonPath('track.language', 'fil')->assertJsonPath('track.approval_status', 'approved')
        ->assertJsonPath('track.student_enabled', false)->json('track');
    $this->postJson($url)->assertOk()->assertJsonPath('track.id', $first['id']);
    $this->getJson('/api/admin/lessons/'.$lesson->id.'/subtitle-tracks')->assertOk()
        ->assertJsonCount(1, 'tracks')->assertJsonPath('tracks.0.language', 'fil');
    expect(LessonSubtitleTrack::query()->where('lesson_id', $lesson->id)->count())->toBe(1)
        ->and(Storage::disk('local')->get($version['path']))->toContain('Kumusta, mundo.')
        ->and($operation->fresh()->result['approval_statuses']['fil'])->toBe('approved');
});

it('offers both approved languages as separate tracks', function () {
    Storage::fake('local');
    $lesson = studentSubtitlePlaybackLesson(studentSubtitlePlaybackCategory());
    $student = studentSubtitlePlaybackUser();
    approveStudentEnglishTrack($lesson, "1\n00:00:01,000 --> 00:00:02,000\nHello.\n");
    approveStudentFilipinoTrack($lesson, "1\n00:00:01,000 --> 00:00:02,000\nKumusta.\n", 'Kumusta.');

    $this->actingAs($student)->getJson('/api/lessons/'.$lesson->id.'/subtitles')
        ->assertOk()->assertJsonCount(2, 'tracks')->assertJsonPath('tracks.0.language', 'en')
        ->assertJsonPath('tracks.1.language', 'fil');
});

it('hides pending-review subtitle operations from students', function () {
    Storage::fake('local');
    $lesson = studentSubtitlePlaybackLesson(studentSubtitlePlaybackCategory());
    $student = studentSubtitlePlaybackUser();
    $pendingPath = 'whisperx-alignments/'.$lesson->id.'/pending/aligned.srt';
    Storage::disk('local')->put($pendingPath, "1\n00:00:01,000 --> 00:00:02,000\nPending.\n");
    AiOperationUsage::query()->create([
        'service' => 'whisperx_alignment', 'model' => 'whisperx-3.8.6', 'lesson_id' => $lesson->id,
        'status' => 'succeeded', 'idempotency_key' => 'student-track-pending-'.str()->uuid(),
        'request_fingerprint' => hash('sha256', 'pending'),
        'result' => ['approval_status' => 'pending_admin_review', 'outputs' => ['srt' => $pendingPath]],
    ]);

    $this->actingAs($student)->getJson('/api/lessons/'.$lesson->id.'/subtitles')
        ->assertOk()->assertJsonCount(0, 'tracks');
    $this->get('/api/lessons/'.$lesson->id.'/subtitles/en')->assertNotFound();
});

it('returns no tracks when no subtitle has been approved', function () {
    Storage::fake('local');
    $lesson = studentSubtitlePlaybackLesson(studentSubtitlePlaybackCategory());

    $this->actingAs(studentSubtitlePlaybackUser())->getJson('/api/lessons/'.$lesson->id.'/subtitles')
        ->assertOk()->assertJsonCount(0, 'tracks');
});

it('does not let a student retrieve a locked lesson track or download the private SRT', function () {
    Storage::fake('local');
    $category = studentSubtitlePlaybackCategory();
    $accessibleLesson = studentSubtitlePlaybackLesson($category, 1);
    $lockedLesson = studentSubtitlePlaybackLesson($category, 2);
    $student = studentSubtitlePlaybackUser();
    $admin = studentSubtitlePlaybackUser('admin');
    $srt = "1\n00:00:00,500 --> 00:00:01,500\nPrivate cue.\n";
    [$operation, $version] = approveStudentEnglishTrack($lockedLesson, $srt);

    $this->actingAs($student)->getJson('/api/lessons/'.$accessibleLesson->id.'/subtitles')
        ->assertOk()->assertJsonCount(0, 'tracks');
    $this->get('/api/lessons/'.$lockedLesson->id.'/subtitles/en')->assertNotFound();
    $downloadUrl = route('admin.subtitles.download', [$lockedLesson->id, 'en', $operation->id, $version['version_id']], false);
    $this->get($downloadUrl)->assertForbidden();
    $this->actingAs($admin)->get($downloadUrl)->assertOk()->assertSee('Private cue.');
});

it('requires student authentication for subtitle track discovery and delivery', function () {
    $lesson = studentSubtitlePlaybackLesson(studentSubtitlePlaybackCategory());

    $this->getJson('/api/lessons/'.$lesson->id.'/subtitles')->assertUnauthorized();
    $this->getJson('/api/lessons/'.$lesson->id.'/subtitles/en')->assertUnauthorized();
});

it('hides a disabled approved track and refuses direct delivery', function () {
    Storage::fake('local');
    $lesson = studentSubtitlePlaybackLesson(studentSubtitlePlaybackCategory());
    $student = studentSubtitlePlaybackUser();
    [$operation, $version] = approveStudentEnglishTrack($lesson, "1\n00:00:01,000 --> 00:00:02,000\nHidden.\n");
    $track = LessonSubtitleTrack::where('lesson_id', $lesson->id)->firstOrFail();
    $track->update(['student_enabled' => false]);
    $this->actingAs($student)->getJson('/api/lessons/'.$lesson->id.'/subtitles')->assertOk()->assertJsonCount(0, 'tracks');
    $this->get('/api/lessons/'.$lesson->id.'/subtitle-tracks/'.$track->id)->assertNotFound();
});

it('uploads an independent subtitle source, approves it, enables it, and serves the track securely', function () {
    Storage::fake('local');
    $lesson = studentSubtitlePlaybackLesson(studentSubtitlePlaybackCategory());
    $admin = studentSubtitlePlaybackUser('admin');
    $student = studentSubtitlePlaybackUser();
    $this->actingAs($admin);
    $source = "1\n00:00:01,125 --> 00:00:03,875\nKeep  punctuation!\n";
    $response = $this->actingAs($admin)->post('/api/admin/lessons/'.$lesson->id.'/subtitle-tracks', [
        'language' => 'en', 'label' => 'English', 'subtitle_file' => UploadedFile::fake()->createWithContent('lesson.srt', $source),
    ])->assertCreated();
    $this->post('/api/admin/lessons/'.$lesson->id.'/subtitle-tracks', [
        'language' => 'es', 'label' => 'Spanish', 'subtitle_file' => UploadedFile::fake()->createWithContent('lesson.vtt', "WEBVTT\n\n00:00:01.000 --> 00:00:02.000\nHola.\n"),
    ])->assertCreated()->assertJsonPath('track.format', 'VTT');
    $id = $response->json('track.id');
    expect(Storage::disk('local')->get('uploaded-subtitles/'.$lesson->id.'/'.basename(dirname((string) LessonSubtitleTrack::findOrFail($id)->original_path)).'/original.srt'))->toBe($source);
    $this->postJson('/api/admin/lessons/'.$lesson->id.'/subtitle-tracks/'.$id.'/approve')->assertOk();
    $this->putJson('/api/admin/lessons/'.$lesson->id.'/subtitle-tracks/'.$id.'/settings', ['enabled' => true, 'default' => true])->assertOk();
    $listed = $this->actingAs($student)->getJson('/api/lessons/'.$lesson->id.'/subtitles')->assertOk()
        ->assertJsonCount(1, 'tracks')->assertJsonPath('tracks.0.default', true)->json('tracks.0');
    $this->get($listed['url'])->assertOk()->assertSee('00:00:01.125 --> 00:00:03.875', false)->assertSee('Keep  punctuation!', false);
    $this->actingAs($admin)->putJson('/api/admin/lessons/'.$lesson->id.'/subtitle-tracks/'.$id.'/settings', ['enabled' => false, 'default' => false])->assertOk();
    $this->actingAs($student)->get('/api/lessons/'.$lesson->id.'/subtitle-tracks/'.$id)->assertNotFound();
});

it('edits uploaded cues in the shared cue editor with source isolation, revisions, conflict handling, and approval gating', function () {
    Storage::fake('local');
    $lesson = studentSubtitlePlaybackLesson(studentSubtitlePlaybackCategory());
    $admin = studentSubtitlePlaybackUser('admin');
    $student = studentSubtitlePlaybackUser();
    $this->actingAs($admin);
    $originalEn = "1\n00:00:01,000 --> 00:00:03,000\nHello there.\n";
    $originalFil = "1\n00:00:01,000 --> 00:00:03,000\nKumusta rito.\n";
    $upload = fn (string $language, string $label, string $filename, string $contents) => $this->postJson(
        '/api/admin/lessons/'.$lesson->id.'/subtitle-tracks', [
            'language' => $language, 'label' => $label,
            'subtitle_file' => UploadedFile::fake()->createWithContent($filename, $contents),
        ])->assertCreated()->json('track');
    $en = $upload('en', 'English', 'english.srt', $originalEn);
    $fil = $upload('fil', 'Filipino', 'filipino.srt', $originalFil);
    $sameLanguage = $upload('en', 'English alternate', 'english-alt.srt', $originalEn);
    expect($en['id'])->not->toBe($sameLanguage['id']);

    $this->postJson('/api/admin/lessons/'.$lesson->id.'/subtitle-tracks/'.$en['id'].'/cues/initialize')
        ->assertCreated()->assertJsonPath('track_id', $en['id'])->assertJsonPath('track.language', 'en');
    $enCue = $this->getJson('/api/admin/lessons/'.$lesson->id.'/subtitle-tracks/'.$en['id'].'/cues')
        ->assertOk()->json('cues.0');
    $filCue = $this->postJson('/api/admin/lessons/'.$lesson->id.'/subtitle-tracks/'.$fil['id'].'/cues/initialize')
        ->assertCreated()->json('cues.0');
    $alternateCue = $this->postJson('/api/admin/lessons/'.$lesson->id.'/subtitle-tracks/'.$sameLanguage['id'].'/cues/initialize')
        ->assertCreated()->json('cues.0');
    expect($enCue['text'])->toBe('Hello there.')->and($filCue['text'])->toBe('Kumusta rito.')
        ->and($alternateCue['id'])->not->toBe($enCue['id']);

    $cueUrl = '/api/admin/lessons/'.$lesson->id.'/subtitle-tracks/'.$en['id'].'/cues/'.$enCue['id'].'/timing';
    $this->patchJson($cueUrl, ['text' => 'Hello, friend!', 'start_ms' => 1250, 'end_ms' => 3750, 'expected_revision' => 0])
        ->assertOk()->assertJsonPath('revision', 1)->assertJsonPath('text', 'Hello, friend!');
    $this->patchJson($cueUrl, ['text' => 'Stale text.', 'start_ms' => 1250, 'end_ms' => 3750, 'expected_revision' => 0])
        ->assertStatus(409)->assertJsonPath('current_revision', 1);
    $this->getJson('/api/admin/lessons/'.$lesson->id.'/subtitle-tracks/'.$en['id'].'/cues/'.$enCue['id'].'/history')
        ->assertOk()->assertJsonCount(1, 'history')->assertJsonPath('history.0.text', 'Hello, friend!')
        ->assertJsonPath('history.0.previous_text', 'Hello there.');
    $this->postJson('/api/admin/lessons/'.$lesson->id.'/subtitle-tracks/'.$en['id'].'/approve')
        ->assertUnprocessable();
    $this->postJson('/api/admin/lessons/'.$lesson->id.'/subtitle-tracks/'.$en['id'].'/cues/aggregate')
        ->assertOk()->assertJsonPath('status', 'pending_approval');
    $this->postJson('/api/admin/lessons/'.$lesson->id.'/subtitle-tracks/'.$en['id'].'/approve')->assertOk();
    expect(Storage::disk('local')->get(LessonSubtitleTrack::findOrFail($en['id'])->original_path))->toBe($originalEn);
    expect(LessonSubtitleTrack::findOrFail($fil['id'])->approval_status)->toBe('pending')
        ->and(LessonSubtitleTrack::findOrFail($sameLanguage['id'])->approval_status)->toBe('pending');
    $this->actingAs($student)->getJson('/api/lessons/'.$lesson->id.'/subtitles')->assertOk()->assertJsonCount(0, 'tracks');
});
