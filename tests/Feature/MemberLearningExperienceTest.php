<?php

use App\Models\Category;
use App\Models\Lesson;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

function memberExperienceAccount(string $email = 'member-learning@example.test'): User
{
    return User::create(['name' => 'Learning Member', 'email' => $email, 'password' => 'StrongPass123!', 'role' => 'member']);
}

function memberExperienceLesson(Category $category, string $title = 'Experience lesson', int $order = 1): Lesson
{
    return Lesson::create(['category_id' => $category->id, 'title' => $title, 'duration_seconds' => 100, 'sort_order' => $order, 'is_published' => true]);
}

it('serves the shared learner data shape to a member from isolated experience records', function () {
    $member = memberExperienceAccount();
    $category = Category::create(['name' => 'Member course', 'sort_order' => 1, 'is_active' => true]);
    $lesson = memberExperienceLesson($category);

    $this->actingAs($member)->getJson('/api/member/learning')->assertOk()
        ->assertJsonPath('categories.0.lessons.0.id', $lesson->id)
        ->assertJsonPath('categories.0.lessons.0.is_unlocked', true)
        ->assertJsonPath('categories.0.lessons.0.progress', null);
});

it('redirects the former Student View entry to the full Member workspace and serves authorized video playback', function () {
    $this->withoutVite();
    Storage::fake('local');
    $member = memberExperienceAccount('member-video@example.test');
    $category = Category::create(['name' => 'Member video course', 'sort_order' => 1, 'is_active' => true]);
    $lesson = memberExperienceLesson($category);
    $lesson->update(['video_path' => 'lessons/member-experience.mp4']);
    Storage::disk('local')->put('lessons/member-experience.mp4', str_repeat('v', 2048));

    $this->actingAs($member)->get('/member/student-view')->assertRedirect('/member/learning');
    $this->get('/member/learning')->assertOk();
    $this->getJson('/api/member/student-view')->assertNotFound();
    $this->postJson("/api/member/lessons/{$lesson->id}/preview-session")->assertNotFound();

    $session = $this->postJson("/api/member/lessons/{$lesson->id}/experience-session")->assertOk();
    $videoUrl = $session->json('video_url');
    expect($videoUrl)->toContain('/experience-video?experience=');
    $videoPath = parse_url($videoUrl, PHP_URL_PATH).'?'.parse_url($videoUrl, PHP_URL_QUERY);
    $this->withHeaders(['Referer' => 'http://localhost:8000/member/learning', 'Sec-Fetch-Site' => 'same-origin', 'Sec-Fetch-Dest' => 'video'])
        ->get($videoPath)->assertOk();

    $this->getJson("/api/member/lessons/{$lesson->id}/experience-subtitles")->assertOk()->assertJsonPath('tracks', []);
});

it('stores member watch progress and realizations separately and unlocks the next lesson', function () {
    $member = memberExperienceAccount();
    $category = Category::create(['name' => 'Member sequence', 'sort_order' => 1, 'is_active' => true]);
    $first = memberExperienceLesson($category, 'First', 1);
    $second = memberExperienceLesson($category, 'Second', 2);

    $this->actingAs($member)->postJson("/api/member/lessons/{$first->id}/realizations", ['realization' => 'I completed my reflection.'])->assertOk();
    $syncUpdate = ['position_seconds' => 0, 'is_playing' => true, 'sync' => ['update_id' => 'member-sync-first', 'playback_session_id' => 'member-session-first', 'sequence' => 1, 'base_revision' => 0, 'watched_intervals' => []]];
    $this->putJson("/api/member/lessons/{$first->id}/progress", $syncUpdate)->assertOk()->assertJsonPath('sync.status', 'accepted');
    $this->putJson("/api/member/lessons/{$first->id}/progress", $syncUpdate)->assertOk()->assertJsonPath('sync.status', 'duplicate');
    foreach ([15, 30, 45, 50] as $position) {
        $this->travel(15)->seconds();
        $result = $this->putJson("/api/member/lessons/{$first->id}/progress", ['position_seconds' => $position, 'is_playing' => $position !== 50])->assertOk();
    }
    expect((bool) $result->json('progress.is_completed'))->toBeTrue();

    $this->getJson('/api/member/learning')->assertOk()->assertJsonPath('categories.0.lessons.1.is_unlocked', true);
    expect(DB::table('member_lesson_progress')->where('member_id', $member->id)->where('lesson_id', $first->id)->exists())->toBeTrue();
    expect(DB::table('member_realizations')->where('member_id', $member->id)->where('lesson_id', $first->id)->exists())->toBeTrue();
    expect(DB::table('student_lesson_progress')->where('student_id', $member->id)->exists())->toBeFalse();
    expect(DB::table('student_realizations')->where('student_id', $member->id)->exists())->toBeFalse();
    $otherMember = memberExperienceAccount('other-member-learning@example.test');
    $this->actingAs($otherMember)->getJson('/api/member/learning')->assertOk()
        ->assertJsonPath('categories.0.lessons.0.progress', null)
        ->assertJsonPath('categories.0.lessons.0.realization_submitted', false);
    expect($second->exists)->toBeTrue();
});

it('allows all members into their isolated learning workspace while keeping student endpoints role-restricted', function () {
    $this->withoutVite();
    $student = User::create(['name' => 'Student', 'email' => 'real-student@example.test', 'password' => 'StrongPass123!', 'role' => 'student']);
    $member = memberExperienceAccount('second-member@example.test');
    $regularMember = User::create(['name' => 'Member without learner access', 'email' => 'regular-member@example.test', 'password' => 'StrongPass123!', 'role' => 'member']);
    $category = Category::create(['name' => 'Authorization course', 'sort_order' => 1, 'is_active' => true]);
    $lesson = memberExperienceLesson($category);

    $this->actingAs($student)->getJson('/api/member/learning')->assertForbidden();
    $this->actingAs($regularMember)->getJson('/api/member/learning')->assertOk()
        ->assertJsonPath('categories.0.lessons.0.id', $lesson->id)
        ->assertJsonPath('categories.0.lessons.0.is_unlocked', true);
    $this->get('/member/learning')->assertOk();
    $this->get('/member/student-view')->assertRedirect('/member/learning');
    $this->actingAs($member)->getJson('/api/learning')->assertForbidden();
    $this->actingAs($member)->postJson("/api/lessons/{$lesson->id}/realizations", ['realization' => 'This must be denied.'])->assertForbidden();
    $this->actingAs($regularMember)->putJson("/api/member/lessons/{$lesson->id}/progress", ['position_seconds' => 10, 'is_playing' => true])->assertOk();
    $this->postJson("/api/member/lessons/{$lesson->id}/realizations", ['realization' => 'My own learning reflection.'])->assertOk();
    expect(DB::table('member_lesson_progress')->where('member_id', $regularMember->id)->where('lesson_id', $lesson->id)->exists())->toBeTrue();
    expect(DB::table('member_realizations')->where('member_id', $regularMember->id)->where('lesson_id', $lesson->id)->exists())->toBeTrue();
    expect(DB::table('student_lesson_progress')->where('student_id', $student->id)->exists())->toBeFalse();
    expect(DB::table('student_realizations')->where('student_id', $student->id)->exists())->toBeFalse();
});
