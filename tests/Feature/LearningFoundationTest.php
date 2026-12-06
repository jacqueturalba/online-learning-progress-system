<?php

use App\Models\Category;
use App\Models\Lesson;
use App\Models\StudentCategoryProgress;
use App\Models\StudentLessonProgress;
use App\Models\StudentRealization;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Http\UploadedFile;

uses(RefreshDatabase::class);

function makeStudent(string $email = 'student@example.test'): User
{
    return User::create(['name' => 'Test Student', 'email' => $email, 'password' => Hash::make('StrongPass123!'), 'role' => 'student']);
}

function makeAdmin(string $email = 'admin@example.test'): User
{
    return User::create(['name' => 'Test Admin', 'email' => $email, 'password' => Hash::make('StrongPass123!'), 'role' => 'admin']);
}

function makeCategory(string $name = 'Basic'): Category
{
    return Category::create(['name' => $name, 'sort_order' => 1, 'is_active' => true]);
}

function makeLesson(Category $category, string $title = 'Lesson one', int $sortOrder = 1, ?int $duration = 100): Lesson
{
    return Lesson::create(['category_id' => $category->id, 'title' => $title, 'duration_seconds' => $duration, 'sort_order' => $sortOrder, 'is_published' => true]);
}

function fakeVideo(string $name = 'lesson.mp4'): UploadedFile
{
    return UploadedFile::fake()->createWithContent($name, str_repeat('v', 10240))->mimeType('video/mp4');
}

it('registers a student and ignores an attempted admin role', function () {
    $response = $this->postJson('/register', ['name' => 'New Student', 'email' => 'new@example.test', 'password' => 'StrongPass123!', 'password_confirmation' => 'StrongPass123!', 'country'=>'Philippines','address'=>'Manila','phone_country_code'=>'+63','phone_number'=>'9123456789','who_invited'=>'N/A','role' => 'admin', 'pseudocode' => 'STU-ATTACKER']);

    $response->assertCreated()->assertJsonPath('user.role', 'student');
    $this->assertAuthenticated();
    expect(User::where('email', 'new@example.test')->value('role'))->toBe('student');
    expect(User::where('email', 'new@example.test')->first()->only('country','address','phone_country_code','phone_number','who_invited'))->toBe(['country'=>'Philippines','address'=>'Manila','phone_country_code'=>'+63','phone_number'=>'9123456789','who_invited'=>'N/A']);
    expect(User::where('email', 'new@example.test')->value('pseudocode'))->not->toBe('STU-ATTACKER');
    $response->assertJsonMissingPath('user.pseudocode');
    $this->getJson('/api/me')->assertJsonMissingPath('user.pseudocode')->assertJsonMissingPath('user.pace_group');
});

it('allows login and logout', function () {
    $student = makeStudent();

    $this->postJson('/login', ['email' => $student->email, 'password' => 'StrongPass123!'])->assertOk();
    $this->assertAuthenticatedAs($student);
    $this->postJson('/logout')->assertOk();
    $this->assertGuest();
});

it('requires authentication to read learning data', function () {
    $this->getJson('/api/learning')->assertUnauthorized();
});

it('separates student and admin routes', function () {
    $student = makeStudent();
    $admin = makeAdmin();

    $this->actingAs($student)->getJson('/api/admin/students')->assertForbidden();
    $this->actingAs($student)->getJson('/api/admin/lessons')->assertForbidden();
    $this->actingAs($student)->getJson('/api/admin/dashboard')->assertForbidden();
    $this->actingAs($admin)->getJson('/api/learning')->assertForbidden();
    $this->actingAs($admin)->getJson('/api/admin/lessons')->assertOk();
});


it('protects every admin workspace page with the admin role', function () {
    $sections = ['dashboard', 'students', 'categories', 'lessons', 'zoom', 'progress', 'realizations', 'reports', 'settings'];
    $paths = ['/admin', ...array_map(fn ($section) => '/admin/'.$section, $sections)];
    $this->withoutVite();

    foreach ($paths as $path) {
        $this->get($path)->assertRedirect('/');
    }

    $student = makeStudent();
    foreach ($paths as $path) {
        $this->actingAs($student)->get($path)->assertForbidden();
    }

    $admin = makeAdmin();
    foreach ($paths as $path) {
        $this->actingAs($admin)->get($path)->assertOk();
    }
});

it('builds admin dashboard summaries from student learning records', function () {
    $admin = makeAdmin();
    $student = makeStudent();
    $inactiveStudent = makeStudent('inactive@example.test');
    $basic = makeCategory('Basic');
    $advanced = Category::create(['name' => 'Advanced', 'sort_order' => 2, 'is_active' => true]);
    $basicLesson = makeLesson($basic, 'Basic lesson');
    $advancedLesson = makeLesson($advanced, 'Advanced lesson');

    StudentLessonProgress::create([
        'student_id' => $student->id, 'lesson_id' => $basicLesson->id, 'last_position_seconds' => 100,
        'watched_seconds' => 100, 'progress_percentage' => 100, 'started_at' => now()->subHour(),
        'last_watched_at' => now()->subHour(), 'is_playing' => false, 'is_completed' => true, 'completed_at' => now()->subHour(),
    ]);
    StudentLessonProgress::create([
        'student_id' => $inactiveStudent->id, 'lesson_id' => $advancedLesson->id, 'last_position_seconds' => 20,
        'watched_seconds' => 20, 'progress_percentage' => 20, 'started_at' => now()->subDays(45),
        'last_watched_at' => now()->subDays(45), 'is_playing' => false, 'is_completed' => false,
    ]);
    StudentCategoryProgress::create(['student_id' => $student->id, 'category_id' => $basic->id, 'started_at' => now()->subHour(), 'completed_at' => now()->subHour()]);

    $this->actingAs($admin)->getJson('/api/admin/dashboard')->assertOk()
        ->assertJsonPath('total_students', 2)
        ->assertJsonPath('active_students', 1)
        ->assertJsonPath('total_lessons', 2)
        ->assertJsonPath('completed_lessons', 1)
        ->assertJsonPath('transfer_eligible_students', 1)
        ->assertJsonPath('students_by_category.data.0.students_count', 1)
        ->assertJsonPath('students_by_category.data.1.students_count', 1)
        ->assertJsonPath('recent_activity.0.student_name', $student->name)
        ->assertJsonPath('recent_activity.0.lesson_title', $basicLesson->title);
});

it('lists students with server-side search, category and pace filters, and pagination', function () {
    $admin = makeAdmin();
    $category = makeCategory();
    $student = makeStudent('searchable@example.test');
    $student->update(['name' => 'Sam Searchable']);
    StudentCategoryProgress::create(['student_id' => $student->id, 'category_id' => $category->id, 'started_at' => now()]);
    foreach (range(1, 4) as $number) {
        $lesson = makeLesson($category, "Completed lesson {$number}", $number);
        StudentLessonProgress::create(['student_id' => $student->id, 'lesson_id' => $lesson->id, 'is_completed' => true, 'completed_at' => now()]);
    }

    foreach (range(1, 25) as $number) {
        makeStudent("page-{$number}@example.test");
    }

    $this->actingAs($admin)->getJson('/api/admin/students?search='.$student->pseudocode.'&category_id='.$category->id.'&pace_group=A')
        ->assertOk()->assertJsonPath('students.total', 1)->assertJsonPath('students.data.0.name', 'Sam Searchable')
        ->assertJsonPath('students.data.0.pseudocode', $student->pseudocode)
        ->assertJsonPath('students.data.0.pace_group', 'A')
        ->assertJsonPath('students.data.0.weekly_target', 4)
        ->assertJsonPath('students.data.0.current_category.name', $category->name);

    $this->getJson('/api/admin/students?search=searchable@example.test')->assertJsonPath('students.total', 1);
    $this->getJson('/api/admin/students?search=Sam%20Searchable')->assertJsonPath('students.total', 1);
    $this->getJson('/api/admin/students')->assertJsonPath('students.per_page', 25)->assertJsonPath('students.total', 26)->assertJsonPath('students.last_page', 2);
});

it('shows private student history and automatic pace group to admins without manual group editing', function () {
    $admin = makeAdmin();
    $student = makeStudent();
    $category = makeCategory();
    $lesson = makeLesson($category, 'Lesson with history');
    StudentLessonProgress::create([
        'student_id' => $student->id, 'lesson_id' => $lesson->id, 'last_position_seconds' => 90,
        'watched_seconds' => 90, 'progress_percentage' => 90, 'started_at' => now()->subDay(),
        'last_watched_at' => now()->subHour(), 'is_playing' => false, 'is_completed' => true, 'completed_at' => now()->subHour(),
    ]);
    StudentCategoryProgress::create(['student_id' => $student->id, 'category_id' => $category->id, 'started_at' => now()->subDay(), 'completed_at' => now()->subHour()]);
    $batch = \App\Models\ZoomBatch::create(['name' => 'Student batch']);
    \App\Models\ZoomBatchMembership::create(['zoom_batch_id' => $batch->id, 'student_id' => $student->id, 'joined_at' => now()]);
    $zoom = \App\Models\ZoomSession::create([
        'zoom_batch_id' => $batch->id, 'zoom_meeting_id' => '123456789', 'title' => 'Batch check-in', 'meeting_url' => 'https://zoom.example.test/meeting',
        'scheduled_at' => now()->addDay(), 'is_active' => true,
    ]);
    \App\Models\StudentZoomAssignment::create(['student_id' => $student->id, 'zoom_session_id' => $zoom->id, 'zoom_url' => 'https://zoom.example.test/unique-student-link', 'is_active' => true,
        'registrant_id' => 'student-registrant', 'pseudocode_snapshot' => $student->pseudocode, 'registration_status' => 'registered', 'registered_at' => now(), 'registration_source' => 'zoom_api']);

    $this->getJson("/api/admin/students/{$student->id}")->assertUnauthorized();
    $this->actingAs($student)->getJson("/api/admin/students/{$student->id}")->assertForbidden();
    $details = $this->actingAs($admin)->getJson("/api/admin/students/{$student->id}")->assertOk()
        ->assertJsonPath('student.real_name', $student->name)
        ->assertJsonPath('student.email', $student->email)
        ->assertJsonPath('student.personal_information.real_name', $student->name)
        ->assertJsonPath('student.pseudocode', $student->pseudocode)
        ->assertJsonPath('student.pace_group', null)
        ->assertJsonPath('student.pace_completed_count', 1)
        ->assertJsonPath('student.current_category.name', $category->name)
        ->assertJsonPath('student.current_category.completed_lessons', 1)
        ->assertJsonPath('student.learning_history.0.lessons.0.title', $lesson->title)
        ->assertJsonPath('student.learning_history.0.lessons.0.is_completed', true)
        ->assertJsonPath('student.zoom_batch.batch_name', $batch->name)
        ->assertJsonPath('student.zoom_batch.registration_status', 'registered')
        ->assertJsonPath('student.zoom_batch.join_url', 'https://zoom.example.test/unique-student-link');

    $details->assertJsonPath('student.is_active', true);
    $this->putJson("/api/admin/students/{$student->id}/pace-group", ['pace_group' => 'A', 'pseudocode' => 'STU-CHANGED'])
        ->assertNotFound();
    expect($student->fresh()->pseudocode)->toBe($details->json('student.pseudocode'));
    expect($student->fresh()->pace_group)->toBeNull();
    expect(fn () => $student->fresh()->forceFill(['pseudocode' => 'STU-CHANGED'])->save())->toThrow(LogicException::class);
    $this->actingAs($student)->getJson('/api/me')->assertJsonMissingPath('user.pseudocode')->assertJsonMissingPath('user.is_active');
});

it('saves playback only to the authenticated student and exposes only their progress', function () {
    $category = makeCategory();
    $lesson = makeLesson($category);
    $owner = makeStudent();
    $other = makeStudent('other@example.test');

    $this->actingAs($owner)->putJson("/api/lessons/{$lesson->id}/progress", [
        'student_id' => $other->id,
        'position_seconds' => 0,
        'is_playing' => false,
    ])->assertOk()->assertJsonPath('progress.student_id', $owner->id);

    expect(StudentLessonProgress::where('student_id', $owner->id)->count())->toBe(1);
    expect(StudentLessonProgress::where('student_id', $other->id)->count())->toBe(0);
    $this->actingAs($other)->getJson('/api/learning')->assertOk()->assertJsonPath('categories.0.lessons.0.progress', null);
});

it('saves, pauses, and returns the resume position without crediting paused time', function () {
    $category = makeCategory();
    $lesson = makeLesson($category);
    $student = makeStudent();

    $this->actingAs($student)->putJson("/api/lessons/{$lesson->id}/progress", ['position_seconds' => 0, 'is_playing' => true])->assertOk();
    $this->travel(10)->seconds();
    $this->putJson("/api/lessons/{$lesson->id}/progress", ['position_seconds' => 10, 'is_playing' => false])
        ->assertOk()->assertJsonPath('progress.watched_seconds', 10)->assertJsonPath('progress.last_position_seconds', 10);

    $this->travel(60)->seconds();
    $this->putJson("/api/lessons/{$lesson->id}/progress", ['position_seconds' => 10, 'is_playing' => false])->assertOk()->assertJsonPath('progress.watched_seconds', 10);
    $this->getJson('/api/learning')->assertJsonPath('categories.0.lessons.0.progress.last_position_seconds', 10);
});

it('does not grant watch time or completion for an arbitrary seek or duration claim', function () {
    $category = makeCategory();
    $lesson = makeLesson($category);
    $student = makeStudent();

    $this->actingAs($student)->putJson("/api/lessons/{$lesson->id}/progress", ['position_seconds' => 90, 'duration_seconds' => 1000, 'is_playing' => false])
        ->assertOk()->assertJsonPath('progress.watched_seconds', 0)->assertJsonPath('progress.is_completed', false);

    $this->putJson("/api/lessons/{$lesson->id}/progress", ['position_seconds' => 0, 'is_playing' => true])->assertOk();
    $this->travel(10)->seconds();
    $this->putJson("/api/lessons/{$lesson->id}/progress", ['position_seconds' => 100, 'is_playing' => true])
        ->assertOk()->assertJsonPath('progress.watched_seconds', 0)->assertJsonPath('progress.is_completed', false);
    $this->travel(10)->seconds();
    $this->putJson("/api/lessons/{$lesson->id}/progress", ['position_seconds' => 100, 'is_playing' => false])
        ->assertOk()->assertJsonPath('progress.is_completed', false);
});

it('keeps resume position, furthest position, and unique verified coverage independent', function () {
    $category = makeCategory();
    $lesson = makeLesson($category, duration: 100);
    $student = makeStudent();
    $this->actingAs($student)->putJson("/api/lessons/{$lesson->id}/progress", ['position_seconds' => 0, 'is_playing' => true])->assertOk();
    $this->travel(10)->seconds();
    $this->putJson("/api/lessons/{$lesson->id}/progress", ['position_seconds' => 10, 'is_playing' => true])
        ->assertOk()->assertJsonPath('progress.watched_seconds', 10);
    $this->putJson("/api/lessons/{$lesson->id}/progress", ['position_seconds' => 80, 'is_playing' => false])
        ->assertOk()->assertJsonPath('progress.furthest_position_seconds', 80)
        ->assertJsonPath('progress.watched_seconds', 10);
    $this->putJson("/api/lessons/{$lesson->id}/progress", ['position_seconds' => 5, 'is_playing' => false])
        ->assertOk()->assertJsonPath('progress.last_position_seconds', 5)
        ->assertJsonPath('progress.furthest_position_seconds', 80);
    $this->putJson("/api/lessons/{$lesson->id}/progress", ['position_seconds' => 5, 'is_playing' => true])->assertOk();
    $this->travel(5)->seconds();
    $this->putJson("/api/lessons/{$lesson->id}/progress", ['position_seconds' => 10, 'is_playing' => true])
        ->assertOk()->assertJsonPath('progress.watched_seconds', 10)
        ->assertJsonPath('progress.furthest_position_seconds', 80);
});

it('synchronizes progress idempotently and stores offline intervals as unverified metadata only', function () {
    $category = makeCategory();
    $lesson = makeLesson($category, duration: 100);
    $student = makeStudent();
    $payload = ['position_seconds' => 90, 'is_playing' => false, 'sync' => [
        'update_id' => 'update-a-1', 'playback_session_id' => 'tab-a', 'sequence' => 1, 'base_revision' => 0,
        'watched_intervals' => [[0, 70], [50, 100]],
    ]];

    $first = $this->actingAs($student)->putJson("/api/lessons/{$lesson->id}/progress", $payload)
        ->assertOk()->assertJsonPath('sync.status', 'accepted')->assertJsonPath('sync.watched_intervals_verified', false)
        ->assertJsonPath('progress.last_position_seconds', 90)->assertJsonPath('progress.watched_seconds', 0)
        ->assertJsonPath('progress.is_completed', false);
    expect($first->json('progress.unverified_watched_intervals'))->toBe([[0, 100]]);

    $this->putJson("/api/lessons/{$lesson->id}/progress", $payload)
        ->assertOk()->assertJsonPath('sync.status', 'duplicate')->assertJsonPath('progress.watched_seconds', 0);
    expect(DB::table('lesson_progress_sync_updates')->where('update_id', 'update-a-1')->count())->toBe(1);
    expect(StudentLessonProgress::firstOrFail()->unverified_watched_intervals)->toBe([[0, 100]]);
});

it('rejects stale and cross-session updates based on server revisions without changing the resume position', function () {
    $category = makeCategory();
    $lesson = makeLesson($category);
    $student = makeStudent();
    $this->actingAs($student)->putJson("/api/lessons/{$lesson->id}/progress", ['position_seconds' => 30, 'is_playing' => false, 'sync' => [
        'update_id' => 'tab-a-2', 'playback_session_id' => 'tab-a', 'sequence' => 2, 'base_revision' => 0, 'watched_intervals' => [],
    ]])->assertOk()->assertJsonPath('sync.status', 'accepted')->assertJsonPath('progress.sync_revision', 1);

    $this->putJson("/api/lessons/{$lesson->id}/progress", ['position_seconds' => 10, 'is_playing' => false, 'sync' => [
        'update_id' => 'tab-a-1', 'playback_session_id' => 'tab-a', 'sequence' => 1, 'base_revision' => 0, 'watched_intervals' => [],
    ]])->assertOk()->assertJsonPath('sync.status', 'stale')->assertJsonPath('sync.position_accepted', false)
        ->assertJsonPath('progress.last_position_seconds', 30);

    $this->putJson("/api/lessons/{$lesson->id}/progress", ['position_seconds' => 90, 'is_playing' => false, 'sync' => [
        'update_id' => 'tab-b-1', 'playback_session_id' => 'tab-b', 'sequence' => 1, 'base_revision' => 0, 'watched_intervals' => [],
    ]])->assertOk()->assertJsonPath('sync.status', 'conflict')->assertJsonPath('sync.position_accepted', false)
        ->assertJsonPath('progress.last_position_seconds', 30)->assertJsonPath('progress.watched_seconds', 0)
        ->assertJsonPath('progress.is_completed', false);
});

it('completes after server-timed playback and keeps one progress record on repeated completion', function () {
    $category = makeCategory();
    $lesson = makeLesson($category);
    $student = makeStudent();
    StudentRealization::create(['student_id' => $student->id, 'lesson_id' => $lesson->id, 'realization' => 'I practiced this lesson.', 'submitted_at' => now()]);

    $this->actingAs($student)->putJson("/api/lessons/{$lesson->id}/progress", ['position_seconds' => 0, 'is_playing' => true])->assertOk();
    for ($second = 10; $second <= 90; $second += 10) {
        $this->travel(10)->seconds();
        $response = $this->putJson("/api/lessons/{$lesson->id}/progress", ['position_seconds' => $second, 'is_playing' => true]);
        $response->assertOk()->assertJsonPath('progress.watched_seconds', $second);
        $response->assertJsonPath('progress.is_completed', $second >= 50);
    }

    $completedAt = StudentLessonProgress::firstOrFail()->completed_at;
    $this->putJson("/api/lessons/{$lesson->id}/progress", ['position_seconds' => 90, 'is_playing' => false])
        ->assertOk()->assertJsonPath('progress.is_completed', true);

    expect(StudentLessonProgress::count())->toBe(1);
    expect(StudentLessonProgress::firstOrFail()->completed_at->equalTo($completedAt))->toBeTrue();
});

it('marks categories complete from their published lessons and clears stale completion when a lesson is added', function () {
    Storage::fake('local');
    $category = makeCategory();
    $first = makeLesson($category, 'Lesson one', 1);
    $student = makeStudent();
    $completeLesson = function (Lesson $lesson) use ($student) {
        StudentRealization::create(['student_id' => $student->id, 'lesson_id' => $lesson->id, 'realization' => 'I practiced this lesson.', 'submitted_at' => now()]);
        $this->actingAs($student)->putJson("/api/lessons/{$lesson->id}/progress", ['position_seconds' => 0, 'is_playing' => true])->assertOk();
        for ($second = 10; $second <= 90; $second += 10) {
            $this->travel(10)->seconds();
            $this->putJson("/api/lessons/{$lesson->id}/progress", ['position_seconds' => $second, 'is_playing' => true])->assertOk();
        }
    };

    $completeLesson($first);
    expect(StudentCategoryProgress::where('student_id', $student->id)->where('category_id', $category->id)->value('completed_at'))->not->toBeNull();

    $this->actingAs(makeAdmin())->post('/api/admin/lessons', [
        'category_id' => $category->id, 'title' => 'Lesson two', 'sort_order' => 2, 'duration_seconds' => 100, 'is_published' => true,
        'video' => fakeVideo(),
    ])->assertCreated();

    expect(StudentCategoryProgress::where('student_id', $student->id)->where('category_id', $category->id)->value('completed_at'))->toBeNull();
});

it('applies per-lesson watch thresholds, recognizes a lowered threshold, and preserves completed status', function () {
    $admin = makeAdmin();
    $category = makeCategory();
    $first = makeLesson($category, 'Higher threshold', 1);
    $second = makeLesson($category, 'Default threshold', 2);
    $student = makeStudent();
    $first->update(['is_published' => false, 'required_watch_percentage' => 70]);
    StudentRealization::create(['student_id' => $student->id, 'lesson_id' => $first->id, 'realization' => 'I practiced this lesson.', 'submitted_at' => now()]);
    $progress = StudentLessonProgress::create([
        'student_id' => $student->id, 'lesson_id' => $first->id, 'last_position_seconds' => 60,
        'furthest_position_seconds' => 70, 'watched_seconds' => 60, 'progress_percentage' => 60,
        'verified_watched_intervals' => [[0, 60]], 'is_completed' => false,
    ]);

    $this->actingAs($admin)->putJson("/api/admin/lessons/{$first->id}", ['required_watch_percentage' => 50])->assertOk();
    expect($progress->fresh()->is_completed)->toBeTrue();
    expect($progress->fresh()->last_position_seconds)->toBe(60);
    expect($progress->fresh()->furthest_position_seconds)->toBe(70);
    $this->actingAs($student)->getJson('/api/learning')->assertJsonPath('categories.0.lessons.0.required_watch_percentage', 50);
    expect($second->fresh()->required_watch_percentage)->toBe(50);

    $this->actingAs($admin)->putJson("/api/admin/lessons/{$first->id}", ['required_watch_percentage' => 100])->assertOk();
    expect($progress->fresh()->is_completed)->toBeTrue();
    expect($progress->fresh()->completed_at)->not->toBeNull();
});

it('defaults new lessons to 50 percent and validates per-lesson threshold bounds', function () {
    $admin = makeAdmin();
    $category = makeCategory();
    $this->actingAs($admin)->postJson('/api/admin/lessons', [
        'category_id' => $category->id, 'title' => 'Default threshold lesson',
    ])->assertCreated()->assertJsonPath('lesson.required_watch_percentage', 50);
    $this->postJson('/api/admin/lessons', [
        'category_id' => $category->id, 'title' => 'Custom threshold lesson', 'required_watch_percentage' => 70,
    ])->assertCreated()->assertJsonPath('lesson.required_watch_percentage', 70);
    $this->postJson('/api/admin/lessons', [
        'category_id' => $category->id, 'title' => 'Invalid threshold lesson', 'required_watch_percentage' => 101,
    ])->assertUnprocessable()->assertJsonValidationErrors('required_watch_percentage');
});

it('requires a realization before actual watch coverage completes a lesson', function () {
    $category = makeCategory();
    $lesson = makeLesson($category);
    $student = makeStudent();
    $this->actingAs($student)->putJson("/api/lessons/{$lesson->id}/progress", ['position_seconds' => 0, 'is_playing' => true])->assertOk();
    for ($second = 10; $second <= 60; $second += 10) {
        $this->travel(10)->seconds();
        $response = $this->putJson("/api/lessons/{$lesson->id}/progress", ['position_seconds' => $second, 'is_playing' => true])->assertOk();
    }
    expect((float) $response->json('progress.progress_percentage'))->toBe(60.0);
    $response->assertJsonPath('progress.is_completed', false);
    $this->postJson("/api/lessons/{$lesson->id}/realizations", ['realization' => 'I practiced this lesson.'])->assertCreated();
    expect(StudentLessonProgress::firstOrFail()->is_completed)->toBeTrue();
});

it('rejects publishing a lesson without a positive duration', function () {
    $admin = makeAdmin();
    $category = makeCategory();

    $this->actingAs($admin)->postJson('/api/admin/lessons', [
        'category_id' => $category->id, 'title' => 'Missing duration', 'is_published' => true,
    ])->assertUnprocessable()->assertJsonValidationErrors(['video', 'duration_seconds']);
});

it('manages lesson search, status, ordering, and video publication validation', function () {
    $admin = makeAdmin();
    $category = makeCategory();
    $first = makeLesson($category, 'First lesson', 1);
    $second = makeLesson($category, 'Second lesson', 2);

    $this->actingAs($admin)->getJson('/api/admin/lessons?search=Second&category_id='.$category->id.'&status=published')
        ->assertOk()->assertJsonCount(1, 'lessons.data')->assertJsonPath('lessons.data.0.id', $second->id);

    $this->postJson('/api/admin/lessons', ['category_id' => $category->id, 'title' => 'Bad video', 'video' => UploadedFile::fake()->create('bad.txt', 2, 'text/plain'), 'is_published' => true, 'duration_seconds' => 100])
        ->assertUnprocessable()->assertJsonValidationErrors('video');
    $this->withHeader('Accept', 'application/json')->post('/api/admin/lessons', ['category_id' => $category->id, 'title' => 'Oversized video', 'video' => UploadedFile::fake()->create('too-large.mp4', 1024001, 'video/mp4')])
        ->assertUnprocessable()->assertJsonValidationErrors('video');
    $this->postJson('/api/admin/lessons', ['category_id' => $category->id, 'title' => 'Duplicate order', 'sort_order' => 1])
        ->assertUnprocessable()->assertJsonValidationErrors('sort_order');

    $this->patchJson("/api/admin/lessons/{$second->id}/move", ['direction' => 'up'])->assertOk();
    expect($second->fresh()->sort_order)->toBe(1);
    expect($first->fresh()->sort_order)->toBe(2);
});

it('accepts the reported 785.188 MB lesson video within the 1000 MB limit', function () {
    $category = makeCategory();
    $video = UploadedFile::fake()->create('large-lesson.mp4', 0, 'video/mp4');
    $video->sizeToReport = 785_188_000;

    $this->actingAs(makeAdmin())->post('/api/admin/lessons', [
        'category_id' => $category->id,
        'title' => 'Large lesson upload',
        'video' => $video,
    ])->assertCreated()->assertJsonPath('lesson.title', 'Large lesson upload');
});

it('accepts a video exactly at the 1000 MiB application limit and rejects one byte over', function () {
    $category = makeCategory();
    $atLimit = UploadedFile::fake()->create('at-limit.mp4', 0, 'video/mp4');
    $atLimit->sizeToReport = 1000 * 1024 * 1024;
    $this->actingAs(makeAdmin())->post('/api/admin/lessons', [
        'category_id' => $category->id, 'title' => 'At size limit', 'video' => $atLimit,
    ])->assertCreated();

    $overLimit = UploadedFile::fake()->create('over-limit.mp4', 0, 'video/mp4');
    $overLimit->sizeToReport = 1000 * 1024 * 1024 + 1;
    $this->withHeader('Accept', 'application/json')->post('/api/admin/lessons', [
        'category_id' => $category->id, 'title' => 'Over size limit', 'video' => $overLimit,
    ])->assertUnprocessable()->assertJsonPath('errors.video.0', 'The video is too large. Choose a file no larger than 1000 MB.');
});

it('reports the active PHP file upload limit when PHP rejects the video before Laravel validation', function () {
    $category = makeCategory();
    $temporaryPath = tempnam(sys_get_temp_dir(), 'upload-error-');
    file_put_contents($temporaryPath, 'x');
    $upload = new \Illuminate\Http\UploadedFile($temporaryPath, 'php-limit.mp4', 'video/mp4', UPLOAD_ERR_INI_SIZE, true);

    $this->actingAs(makeAdmin())->postJson('/api/admin/lessons', [
        'category_id' => $category->id, 'title' => 'PHP limited upload', 'video' => $upload,
    ])->assertUnprocessable()->assertJsonPath('errors.video.0', 'The video exceeds the active PHP upload_max_filesize setting ('.(ini_get('upload_max_filesize') ?: 'unknown').').');
});

it('stores lesson videos privately and serves authorized byte ranges without changing progress on replacement', function () {
    expect(config('filesystems.disks.local.root'))->toBe(storage_path('app/private'));
    Storage::fake('local');
    $admin = makeAdmin();
    $student = makeStudent();
    $otherStudent = makeStudent('other@example.test');
    $category = makeCategory();
    $upload = fakeVideo();
    $created = $this->actingAs($admin)->post('/api/admin/lessons', [
        'category_id' => $category->id, 'title' => 'Uploaded lesson', 'duration_seconds' => 100, 'is_published' => '1', 'video' => $upload,
    ])->assertCreated();
    $lessonId = $created->json('lesson.id');
    $lesson = Lesson::findOrFail($lessonId);
    expect($lesson->video_path)->toStartWith('lesson-videos/');
    expect($created->json('lesson.video_path'))->toBeNull();
    Storage::disk('local')->assertExists($lesson->video_path);
    $privatePath = Storage::disk('local')->path($lesson->video_path);
    expect(str_starts_with($privatePath, public_path()))->toBeFalse();
    expect(is_file(public_path('storage/'.$lesson->video_path)))->toBeFalse();
    $this->get('/storage/'.$lesson->video_path)->assertNotFound();

    $this->actingAs($student)->putJson("/api/lessons/{$lessonId}/progress", ['position_seconds' => 0, 'is_playing' => false])->assertOk();
    $payload = $this->actingAs($student)->getJson('/api/learning')->assertOk();
    expect($payload->json('categories.0.lessons.0.video_stream_url'))->toBeNull();
    expect($payload->json('categories.0.lessons.0.video_path'))->toBeNull();
    $playback = $this->actingAs($student)->postJson("/api/lessons/{$lessonId}/playback-session")->assertOk()->json();
    $videoUrl = $playback['video_url'];
    $playbackToken = $playback['playback_token'];
    expect($playback['expires_at'])->toBeGreaterThan(now()->addMinutes(119)->getTimestamp() * 1000);

    $this->actingAs($student)->get($videoUrl)->assertForbidden();
    $this->actingAs($student)->withHeader('Referer', 'https://attacker.example/embed')->get($videoUrl)->assertForbidden();
    $this->actingAs($student)->withHeaders(['Origin' => 'https://attacker.example', 'Referer' => url('/')])->get($videoUrl)->assertForbidden();
    $rangeResponse = $this->actingAs($student)->withHeaders(['Range' => 'bytes=0-3', 'Origin' => url('/'), 'Referer' => url('/')])->get($videoUrl);
    $rangeResponse->assertStatus(206);
    expect($rangeResponse->headers->get('Content-Range'))->toBe('bytes 0-3/10240');
    $rangeResponse->assertStatus(206)->assertHeader('Accept-Ranges', 'bytes');
    $this->actingAs($otherStudent)->withHeader('Referer', url('/'))->get($videoUrl)->assertForbidden();
    $this->actingAs($student)->withHeaders(['Range' => 'bytes=bad', 'Origin' => url('/'), 'Referer' => url('/')])->get($videoUrl)->assertStatus(416);
    $this->travel(60)->minutes();
    $this->actingAs($student)->withHeaders(['Range' => 'bytes=4-7', 'Origin' => url('/'), 'Referer' => url('/')])->get($videoUrl)->assertStatus(206)->assertHeader('Content-Range', 'bytes 4-7/10240');
    $this->travelBack();
    $this->travel(1)->minutes();
    $renewed = $this->actingAs($student)->postJson("/api/lessons/{$lessonId}/playback-session/renew", ['playback_token' => $playbackToken])->assertOk()->json();
    $this->travelBack();
    expect($renewed['video_url'])->toBe($videoUrl)->and($renewed['expires_at'])->toBeGreaterThan($playback['expires_at']);
    $this->actingAs($student)->withHeaders(['Range' => 'bytes=4-7', 'Origin' => url('/'), 'Referer' => url('/')])->get($videoUrl)->assertStatus(206)->assertHeader('Content-Range', 'bytes 4-7/10240');
    $this->actingAs($student)->postJson("/api/lessons/{$lessonId}/playback-session/revoke", ['playback_token' => $playbackToken])->assertOk();
    $this->actingAs($student)->get($videoUrl)->assertForbidden();
    $this->actingAs($student)->postJson("/api/lessons/{$lessonId}/playback-session/renew", ['playback_token' => $playbackToken])->assertForbidden();
    $expiredPlayback = $this->actingAs($student)->postJson("/api/lessons/{$lessonId}/playback-session")->assertOk()->json();
    $this->travel(config('video.playback_session_minutes') + 1)->minutes();
    $this->actingAs($student)->get($expiredPlayback['video_url'])->assertForbidden();
    $this->actingAs($student)->postJson("/api/lessons/{$lessonId}/playback-session/renew", ['playback_token' => $expiredPlayback['playback_token']])->assertForbidden();
    $this->travelBack();
    $this->actingAs($student)->get(route('lessons.video', $lesson))->assertForbidden();
    $this->actingAs($admin)->get($videoUrl)->assertForbidden();
    $unpublishedPath = fakeVideo('unpublished.mp4')->store('lesson-videos', 'local');
    $unpublishedLesson = Lesson::create(['category_id' => $category->id, 'title' => 'Not available', 'video_path' => $unpublishedPath, 'duration_seconds' => 100, 'sort_order' => 2, 'is_published' => false]);
    $this->actingAs($otherStudent)->get(route('lessons.video', $unpublishedLesson))->assertForbidden();
    $this->app['auth']->guard()->logout();
    $this->get(route('lessons.video', $lesson))->assertRedirect('/');

    $oldPath = $lesson->video_path;
    $this->actingAs($admin)->withHeader('Accept', 'application/json')->post("/api/admin/lessons/{$lessonId}", [
        '_method' => 'PUT', 'video' => UploadedFile::fake()->create('invalid.txt', 2, 'text/plain'),
    ])->assertUnprocessable();
    expect($lesson->fresh()->video_path)->toBe($oldPath);
    Storage::disk('local')->assertExists($oldPath);

    $newUpload = UploadedFile::fake()->createWithContent('replacement.webm', str_repeat('v', 12288))->mimeType('video/webm');
    $this->actingAs($admin)->post("/api/admin/lessons/{$lessonId}", [
        '_method' => 'PUT', 'duration_seconds' => '100', 'video' => $newUpload,
    ])->assertOk();
    $lesson->refresh();
    expect($lesson->video_path)->not->toBe($oldPath);
    Storage::disk('local')->assertMissing($oldPath);
    Storage::disk('local')->assertExists($lesson->video_path);
    expect(StudentLessonProgress::where('student_id', $student->id)->where('lesson_id', $lessonId)->exists())->toBeTrue();
});

it('unlocks lessons in curriculum order only after verified completion and a saved realization', function () {
    Storage::fake('local');
    $student = makeStudent();
    $basic = makeCategory('Basic');
    $introductory = Category::create(['name' => 'Introductory', 'sort_order' => 2, 'is_active' => true]);
    $basicLesson = Lesson::create(['category_id' => $basic->id, 'title' => 'Basic lesson', 'video_path' => fakeVideo()->store('lesson-videos', 'local'), 'duration_seconds' => 100, 'sort_order' => 1, 'is_published' => true]);
    $introLesson = Lesson::create(['category_id' => $introductory->id, 'title' => 'Introductory lesson', 'video_path' => fakeVideo()->store('lesson-videos', 'local'), 'duration_seconds' => 100, 'sort_order' => 1, 'is_published' => true]);

    $this->actingAs($student)->getJson('/api/learning')->assertOk()
        ->assertJsonPath('categories.0.lessons.0.is_unlocked', true)
        ->assertJsonPath('categories.1.lessons.0.is_unlocked', false)
        ->assertJsonPath('categories.1.lessons.0.video_stream_url', null);
    $this->get(route('lessons.video', $introLesson, false))->assertForbidden();
    $this->putJson("/api/lessons/{$introLesson->id}/progress", ['position_seconds' => 10, 'is_playing' => false])->assertNotFound();
    $this->postJson("/api/lessons/{$introLesson->id}/realizations", ['realization' => 'Too early'])->assertNotFound();

    StudentLessonProgress::create(['student_id' => $student->id, 'lesson_id' => $basicLesson->id, 'watched_seconds' => 90, 'progress_percentage' => 90, 'is_completed' => true, 'completed_at' => now()]);
    $this->getJson('/api/learning')->assertJsonPath('categories.1.lessons.0.is_unlocked', false);

    StudentRealization::create(['student_id' => $student->id, 'lesson_id' => $basicLesson->id, 'realization' => 'I learned the fundamentals.', 'submitted_at' => now()]);
    StudentCategoryProgress::create(['student_id' => $student->id, 'category_id' => $basic->id, 'started_at' => now(), 'completed_at' => now()]);
    $learning = $this->getJson('/api/learning')->assertOk();
    expect($learning->json('categories.1.lessons.0.is_unlocked'))->toBeTrue();
    $introPlayback = $this->postJson("/api/lessons/{$introLesson->id}/playback-session")->assertOk()->json();
    $this->withHeader('Referer', url('/'))->get($introPlayback['video_url'])->assertOk();
});

it('keeps a completed lesson playable and preserves its progress and realization when replayed', function () {
    Storage::fake('local');
    $student = makeStudent();
    $category = makeCategory();
    $lesson = makeLesson($category, 'Completed replay');
    $lesson->update(['video_path' => fakeVideo('completed-replay.mp4')->store('lesson-videos', 'local')]);
    $completedAt = now()->subMinutes(5);
    StudentLessonProgress::create([
        'student_id' => $student->id,
        'lesson_id' => $lesson->id,
        'last_position_seconds' => 100,
        'watched_seconds' => 100,
        'progress_percentage' => 100,
        'started_at' => $completedAt->copy()->subHour(),
        'last_watched_at' => $completedAt,
        'is_playing' => false,
        'is_completed' => true,
        'completed_at' => $completedAt,
    ]);
    StudentRealization::create(['student_id' => $student->id, 'lesson_id' => $lesson->id, 'realization' => 'I completed this lesson.', 'submitted_at' => $completedAt]);

    $this->actingAs($student)->getJson('/api/learning')->assertOk()
        ->assertJsonPath('categories.0.lessons.0.is_unlocked', true)
        ->assertJsonPath('categories.0.lessons.0.has_video', true)
        ->assertJsonPath('categories.0.lessons.0.progress.is_completed', true);
    $playback = $this->postJson("/api/lessons/{$lesson->id}/playback-session")->assertOk()->json();
    $this->withHeaders(['Referer' => url('/'), 'Range' => 'bytes=0-3'])->get($playback['video_url'])
        ->assertStatus(206)->assertHeader('Content-Range', 'bytes 0-3/10240');

    $this->putJson("/api/lessons/{$lesson->id}/progress", ['position_seconds' => 0, 'is_playing' => false])->assertOk()
        ->assertJsonPath('progress.is_completed', true)
        ->assertJsonPath('progress.watched_seconds', 100);
    expect(StudentLessonProgress::where('student_id', $student->id)->where('lesson_id', $lesson->id)->count())->toBe(1)
        ->and(StudentRealization::where('student_id', $student->id)->where('lesson_id', $lesson->id)->count())->toBe(1)
        ->and(StudentLessonProgress::where('student_id', $student->id)->where('lesson_id', $lesson->id)->first()->completed_at->toDateTimeString())->toBe($completedAt->toDateTimeString());
});

it('enforces category access settings for first lesson, sequential lessons, and unlock all through protected endpoints', function () {
    $student = makeStudent();
    $admin = makeAdmin();
    $category = makeCategory('Access rules');
    $first = makeLesson($category, 'First', 1);
    $second = makeLesson($category, 'Second', 2);
    $third = makeLesson($category, 'Third', 3);
    $nextCategory = Category::create(['name' => 'Next category', 'sort_order' => 2, 'is_active' => true]);
    $nextLesson = makeLesson($nextCategory, 'Next category first lesson');

    $this->actingAs($student)->getJson('/api/learning')->assertOk()
        ->assertJsonPath('categories.0.lessons.0.is_unlocked', true)
        ->assertJsonPath('categories.0.lessons.1.is_unlocked', false)
        ->assertJsonPath('categories.1.lessons.0.is_unlocked', false);
    $this->putJson("/api/lessons/{$second->id}/progress", ['position_seconds' => 0, 'is_playing' => false])->assertNotFound();
    $this->actingAs($admin)->putJson("/api/admin/categories/{$nextCategory->id}", ['unlock_all_lessons' => true])->assertOk();
    $this->actingAs($student)->getJson('/api/learning')->assertJsonPath('categories.1.lessons.0.is_unlocked', false);
    $this->actingAs($admin)->putJson("/api/admin/categories/{$nextCategory->id}", ['unlock_all_lessons' => false, 'enable_first_lesson_access' => true])->assertOk();
    $this->actingAs($student)->getJson('/api/learning')->assertJsonPath('categories.1.lessons.0.is_unlocked', true);
    $this->actingAs($admin)->putJson("/api/admin/categories/{$nextCategory->id}", ['enable_first_lesson_access' => false])->assertOk();
    $this->actingAs($student)->getJson('/api/learning')->assertJsonPath('categories.1.lessons.0.is_unlocked', false);

    StudentLessonProgress::create(['student_id' => $student->id, 'lesson_id' => $first->id, 'watched_seconds' => 50, 'progress_percentage' => 50, 'is_completed' => true, 'completed_at' => now()]);
    $this->getJson('/api/learning')->assertJsonPath('categories.0.lessons.1.is_unlocked', false);
    StudentRealization::create(['student_id' => $student->id, 'lesson_id' => $first->id, 'realization' => 'Completed the first lesson.', 'submitted_at' => now()]);
    $this->getJson('/api/learning')->assertJsonPath('categories.0.lessons.1.is_unlocked', true);

    StudentLessonProgress::create(['student_id' => $student->id, 'lesson_id' => $second->id, 'watched_seconds' => 50, 'progress_percentage' => 50, 'is_completed' => true, 'completed_at' => now()]);
    StudentRealization::create(['student_id' => $student->id, 'lesson_id' => $second->id, 'realization' => 'Completed the second lesson.', 'submitted_at' => now()]);
    StudentLessonProgress::create(['student_id' => $student->id, 'lesson_id' => $third->id, 'watched_seconds' => 50, 'progress_percentage' => 50, 'is_completed' => true, 'completed_at' => now()]);
    StudentCategoryProgress::create(['student_id' => $student->id, 'category_id' => $category->id, 'started_at' => now(), 'completed_at' => now()]);
    $this->getJson('/api/learning')->assertJsonPath('categories.1.lessons.0.is_unlocked', true);

    $this->actingAs($admin)->putJson("/api/admin/categories/{$category->id}", ['unlock_all_lessons' => true])->assertOk();
    $this->actingAs($student)->getJson('/api/learning')->assertJsonPath('categories.0.lessons.2.is_unlocked', true);
    $this->putJson("/api/lessons/{$third->id}/progress", ['position_seconds' => 10, 'is_playing' => false])->assertOk();

    $this->actingAs($admin)->putJson("/api/admin/categories/{$category->id}", ['is_active' => false])->assertOk();
    $this->actingAs($student)->putJson("/api/lessons/{$third->id}/progress", ['position_seconds' => 20, 'is_playing' => false])->assertNotFound();
});
it('archives lessons and categories that have progress instead of deleting history', function () {
    $admin = makeAdmin();
    $student = makeStudent();
    $category = makeCategory();
    $lesson = makeLesson($category);

    $this->actingAs($student)->putJson("/api/lessons/{$lesson->id}/progress", ['position_seconds' => 0, 'is_playing' => false])->assertOk();
    $this->actingAs($admin)->deleteJson("/api/admin/lessons/{$lesson->id}")->assertOk()->assertJsonPath('archived', true);
    expect(Lesson::find($lesson->id))->toBeNull();
    expect(Lesson::withTrashed()->findOrFail($lesson->id)->trashed())->toBeTrue();
    expect(StudentLessonProgress::where('lesson_id', $lesson->id)->exists())->toBeTrue();
    $this->actingAs($student)->getJson('/api/learning')->assertJsonCount(0, 'categories.0.lessons');
    $this->putJson("/api/lessons/{$lesson->id}/progress", ['position_seconds' => 10, 'is_playing' => false])->assertNotFound();
    $this->actingAs($admin)->postJson("/api/admin/lessons/{$lesson->id}/restore")->assertOk();
    expect(Lesson::find($lesson->id))->not->toBeNull();
    expect(StudentLessonProgress::where('lesson_id', $lesson->id)->exists())->toBeTrue();

    $this->deleteJson("/api/admin/categories/{$category->id}")->assertOk()->assertJsonPath('archived', true);
    expect(Category::withTrashed()->findOrFail($category->id)->trashed())->toBeTrue();
    expect(StudentLessonProgress::where('lesson_id', $lesson->id)->exists())->toBeTrue();
});

it('creates, orders, edits, archives, and restores database-driven categories without deleting history', function () {
    $admin = makeAdmin();
    $student = makeStudent();
    $this->actingAs($admin)->postJson('/api/admin/categories', [
        'name' => 'Applied Robotics', 'description' => 'Custom category', 'sort_order' => 4, 'is_active' => true,
    ])->assertCreated()->assertJsonPath('category.name', 'Applied Robotics');
    $category = Category::where('name', 'Applied Robotics')->firstOrFail();
    Category::create(['name' => 'Learning practice', 'sort_order' => 5, 'is_active' => true]);
    $lesson = makeLesson($category, 'Robot foundations');
    $this->actingAs($student)->putJson("/api/lessons/{$lesson->id}/progress", ['position_seconds' => 0, 'is_playing' => false])->assertOk();

    $this->actingAs($admin)->putJson("/api/admin/categories/{$category->id}", [
        'name' => 'Applied Robotics', 'sort_order' => 2, 'is_active' => false,
    ])->assertOk()->assertJsonPath('category.sort_order', 2)->assertJsonPath('category.is_active', false);

    $list = $this->getJson('/api/admin/categories')->assertOk()->assertJsonPath('categories.data.0.name', 'Applied Robotics')
        ->assertJsonPath('categories.data.0.lessons_count', 1)->assertJsonPath('categories.data.1.name', 'Learning practice');
    expect($list->json('categories.data.0.deleted_at'))->toBeNull();

    $this->deleteJson("/api/admin/categories/{$category->id}")->assertOk()->assertJsonPath('archived', true);
    $archived = Category::withTrashed()->findOrFail($category->id);
    expect($archived->trashed())->toBeTrue();
    expect($archived->is_active)->toBeFalse();
    expect(Lesson::find($lesson->id))->not->toBeNull();
    expect(StudentLessonProgress::where('student_id', $student->id)->where('lesson_id', $lesson->id)->exists())->toBeTrue();
    $this->getJson('/api/admin/categories')->assertJsonPath('categories.data.0.id', $category->id)
        ->assertJsonPath('categories.data.0.lessons_count', 1);
    $learning = $this->actingAs($student)->getJson('/api/learning')->assertOk();
    expect(collect($learning->json('categories'))->pluck('id'))->not->toContain($category->id);

    $this->actingAs($student)->postJson("/api/admin/categories/{$category->id}/restore")->assertForbidden();
    $this->actingAs($admin)->postJson("/api/admin/categories/{$category->id}/restore")->assertOk()
        ->assertJsonPath('category.is_active', false)->assertJsonPath('category.lessons_count', 1);
    expect(Category::findOrFail($category->id)->trashed())->toBeFalse();
    expect(StudentLessonProgress::where('lesson_id', $lesson->id)->exists())->toBeTrue();
    $learning = $this->actingAs($student)->getJson('/api/learning')->assertOk();
    expect(collect($learning->json('categories'))->pluck('id'))->not->toContain($category->id);
    $this->actingAs($admin)->putJson("/api/admin/categories/{$category->id}", ['is_active' => true])->assertOk();
    $learning = $this->actingAs($student)->getJson('/api/learning')->assertOk();
    expect(collect($learning->json('categories'))->pluck('id'))->toContain($category->id);
    $this->actingAs($admin)->postJson("/api/admin/categories/{$category->id}/restore")->assertStatus(409);
});

it('accepts normalized category access toggles on create and update and rejects boolean strings', function () {
    $admin = makeAdmin();
    $this->actingAs($admin)->postJson('/api/admin/categories', [
        'name' => 'Boolean payload rejected', 'is_active' => 'true',
        'enable_first_lesson_access' => 'false', 'unlock_all_lessons' => 'true',
    ])->assertUnprocessable()->assertJsonValidationErrors(['is_active', 'enable_first_lesson_access', 'unlock_all_lessons']);

    $created = $this->postJson('/api/admin/categories', [
        'name' => 'Mixed access settings', 'sort_order' => 1,
        'is_active' => '1', 'enable_first_lesson_access' => '0', 'unlock_all_lessons' => '1',
    ])->assertCreated()
        ->assertJsonPath('category.is_active', true)
        ->assertJsonPath('category.enable_first_lesson_access', false)
        ->assertJsonPath('category.unlock_all_lessons', true);
    $categoryId = $created->json('category.id');

    $this->putJson("/api/admin/categories/{$categoryId}", [
        'is_active' => '0', 'enable_first_lesson_access' => '1', 'unlock_all_lessons' => '0',
    ])->assertOk()
        ->assertJsonPath('category.is_active', false)
        ->assertJsonPath('category.enable_first_lesson_access', true)
        ->assertJsonPath('category.unlock_all_lessons', false);

    $this->postJson('/api/admin/categories', [
        'name' => 'All enabled', 'sort_order' => 2,
        'is_active' => true, 'enable_first_lesson_access' => true, 'unlock_all_lessons' => true,
    ])->assertCreated()
        ->assertJsonPath('category.is_active', true)
        ->assertJsonPath('category.enable_first_lesson_access', true)
        ->assertJsonPath('category.unlock_all_lessons', true);

    $disabled = $this->postJson('/api/admin/categories', [
        'name' => 'All disabled', 'sort_order' => 3,
        'is_active' => false, 'enable_first_lesson_access' => false, 'unlock_all_lessons' => false,
    ])->assertCreated();
    $this->putJson('/api/admin/categories/'.$disabled->json('category.id'), [
        'is_active' => true, 'enable_first_lesson_access' => true, 'unlock_all_lessons' => true,
    ])->assertOk()
        ->assertJsonPath('category.is_active', true)
        ->assertJsonPath('category.enable_first_lesson_access', true)
        ->assertJsonPath('category.unlock_all_lessons', true);
});

it('soft deletes a category with no history and rejects lesson assignment to archived categories', function () {
    $admin = makeAdmin();
    $category = makeCategory('Unused category');

    $this->actingAs($admin)->deleteJson("/api/admin/categories/{$category->id}")->assertOk();
    expect(Category::withTrashed()->findOrFail($category->id)->trashed())->toBeTrue();
    $this->postJson('/api/admin/lessons', [
        'category_id' => $category->id, 'title' => 'Should be rejected', 'duration_seconds' => 100, 'is_published' => true,
    ])->assertUnprocessable()->assertJsonValidationErrors('category_id');
    $this->postJson("/api/admin/categories/{$category->id}/restore")->assertOk();
});

it('reports filtered progress from saved student learning records', function () {
    $admin = makeAdmin();
    $student = makeStudent();
    $student->update(['pace_group' => 'A']);
    $category = makeCategory('Progress category');
    $first = makeLesson($category, 'Started lesson', 1);
    $current = makeLesson($category, 'Current lesson', 2);
    $now = now();
    StudentLessonProgress::create(['student_id' => $student->id, 'lesson_id' => $first->id, 'started_at' => $now->copy()->subMinutes(10), 'last_watched_at' => $now->copy()->subMinutes(10), 'is_completed' => true, 'progress_percentage' => 100]);
    StudentLessonProgress::create(['student_id' => $student->id, 'lesson_id' => $current->id, 'started_at' => $now, 'last_watched_at' => $now, 'is_completed' => false, 'progress_percentage' => 35]);
    StudentCategoryProgress::create(['student_id' => $student->id, 'category_id' => $category->id, 'started_at' => $now->copy()->subHour(), 'completed_at' => $now]);

    $response = $this->actingAs($admin)->getJson('/api/admin/progress?student='.$student->pseudocode.'&category_id='.$category->id.'&pace_group=A&date_from='.$now->format('Y-m-d').'&date_to='.$now->format('Y-m-d'))
        ->assertOk()->assertJsonCount(1, 'students.data')->assertJsonPath('students.data.0.pseudocode', $student->pseudocode)
        ->assertJsonPath('students.data.0.lessons_started', 2)->assertJsonPath('students.data.0.lessons_completed', 1)
        ->assertJsonPath('students.data.0.weekly_target', 4)
        ->assertJsonPath('students.data.0.completion_percentage', 50)->assertJsonPath('students.data.0.current_lesson', $current->title)
        ->assertJsonPath('students.data.0.current_category', $category->name)->assertJsonPath('students.data.0.transfer_eligible', false);
    expect($response->json('filters.lessons'))->toHaveCount(2);

    $this->getJson('/api/admin/progress?lesson_id='.$current->id)->assertOk()
        ->assertJsonCount(1, 'students.data')->assertJsonPath('students.data.0.lessons_started', 1)
        ->assertJsonPath('students.data.0.lessons_completed', 0)->assertJsonPath('students.data.0.completion_percentage', 0);
    StudentLessonProgress::where('student_id', $student->id)->where('lesson_id', $current->id)->update(['is_completed' => true]);
    $this->getJson('/api/admin/progress?student='.$student->pseudocode)
        ->assertOk()->assertJsonPath('students.data.0.lessons_completed', 2)
        ->assertJsonPath('students.data.0.completion_percentage', 100)->assertJsonPath('students.data.0.transfer_eligible', true);
});
it('encrypts Zoom integration credentials and manages student-specific links', function () {
    $admin = makeAdmin();
    $admin->update(['role' => 'super_admin']);
    $student = makeStudent();
    $pseudocode = $student->pseudocode;

    $this->actingAs($admin)->postJson('/api/admin/zoom/credentials', [
        'account_id' => 'account-private-123', 'client_id' => 'client-private-456', 'client_secret' => 'secret-private-789',
    ])->assertOk()->assertJsonPath('credentials.configured', true)->assertJsonMissingPath('credentials.client_secret');
    $storedCredentials = \Illuminate\Support\Facades\DB::table('zoom_integration_settings')->where('id', 1)->first();
    expect($storedCredentials->account_id)->not->toBe('account-private-123')
        ->and($storedCredentials->client_id)->not->toBe('client-private-456')
        ->and($storedCredentials->client_secret)->not->toBe('secret-private-789');
    $decryptedCredentials = \App\Models\ZoomIntegrationSetting::query()->first();
    expect($decryptedCredentials->account_id)->toBe('account-private-123')
        ->and($decryptedCredentials->client_id)->toBe('client-private-456')
        ->and($decryptedCredentials->client_secret)->toBe('secret-private-789');
    $this->getJson('/api/admin/zoom')->assertOk()->assertJsonMissingPath('credentials.client_secret');

    $this->putJson("/api/admin/zoom/assignments/{$student->id}", [
        'zoom_url' => 'https://zoom.us/j/123456789', 'is_active' => true,
    ])->assertOk()->assertJsonPath('assignment.is_active', true);
    $this->getJson('/api/admin/zoom?search='.$pseudocode.'&status=all')->assertOk()
        ->assertJsonPath('students.data.0.name', $student->name)
        ->assertJsonPath('students.data.0.pseudocode', $pseudocode)
        ->assertJsonPath('students.data.0.zoom_assignment.zoom_url', 'https://zoom.us/j/123456789');
    expect($student->fresh()->pseudocode)->toBe($pseudocode);
    $this->putJson("/api/admin/zoom/assignments/{$student->id}", ['zoom_url' => 'invalid', 'is_active' => true])
        ->assertUnprocessable()->assertJsonValidationErrors('zoom_url');
});
it('restores soft-deleted development categories when the local seeder is rerun', function () {
    $category = makeCategory();
    $category->delete();

    (new DatabaseSeeder())->run();

    expect(Category::where('name', 'Basic')->exists())->toBeTrue();
    expect(Category::withTrashed()->where('name', 'Basic')->firstOrFail()->trashed())->toBeFalse();
});

it('blocks development seed credentials outside local and testing environments', function () {
    $this->app->detectEnvironment(fn () => 'production');

    expect(fn () => (new DatabaseSeeder())->run())->toThrow(RuntimeException::class);
});
