<?php

use App\Models\Category;
use App\Models\Lesson;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

function memberExperienceAccount(string $email = 'member-learning@example.test'): User
{
    $member = User::create(['name' => 'Learning Member', 'email' => $email, 'password' => 'StrongPass123!', 'role' => 'member']);
    $member->forceFill(['is_learner' => true])->save();
    return $member;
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
    expect($second->exists)->toBeTrue();
});

it('keeps member learning endpoints private to members and denies student-only learning writes', function () {
    $student = User::create(['name' => 'Student', 'email' => 'real-student@example.test', 'password' => 'StrongPass123!', 'role' => 'student']);
    $member = memberExperienceAccount('second-member@example.test');
    $regularMember = User::create(['name' => 'Member without learner access', 'email' => 'regular-member@example.test', 'password' => 'StrongPass123!', 'role' => 'member']);
    $category = Category::create(['name' => 'Authorization course', 'sort_order' => 1, 'is_active' => true]);
    $lesson = memberExperienceLesson($category);

    $this->actingAs($student)->getJson('/api/member/learning')->assertForbidden();
    $this->actingAs($regularMember)->getJson('/api/member/learning')->assertForbidden();
    $this->actingAs($member)->getJson('/api/learning')->assertForbidden();
    $this->actingAs($member)->postJson("/api/lessons/{$lesson->id}/realizations", ['realization' => 'This must be denied.'])->assertForbidden();
    $this->actingAs($member)->putJson("/api/member/lessons/{$lesson->id}/progress", ['position_seconds' => 10, 'is_playing' => true])->assertOk();
    expect(DB::table('member_lesson_progress')->where('member_id', $member->id)->exists())->toBeTrue();
    expect(DB::table('student_lesson_progress')->where('student_id', $student->id)->exists())->toBeFalse();
});
