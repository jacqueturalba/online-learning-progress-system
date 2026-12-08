<?php

use App\Models\Category;
use App\Models\Lesson;
use App\Models\StudentLessonProgress;
use App\Models\StudentRealization;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;

uses(RefreshDatabase::class);

it('keeps learning access and reporting after a student becomes a member without granting admin access', function () {
    $admin = User::create(['name' => 'Role Admin', 'email' => 'role-admin@example.test', 'password' => Hash::make('StrongPass123!'), 'role' => 'admin']);
    $learner = User::create(['name' => 'Promoted Learner', 'email' => 'promoted-learner@example.test', 'password' => Hash::make('StrongPass123!'), 'role' => 'student']);
    $category = Category::create(['name' => 'Role transition course', 'sort_order' => 1, 'is_active' => true]);
    $lesson = Lesson::create(['category_id' => $category->id, 'title' => 'Saved before promotion', 'sort_order' => 1, 'is_published' => true]);
    StudentLessonProgress::create(['student_id' => $learner->id, 'lesson_id' => $lesson->id, 'is_completed' => true, 'completed_at' => now(), 'last_watched_at' => now()]);
    StudentRealization::create(['student_id' => $learner->id, 'lesson_id' => $lesson->id, 'realization' => 'I learned before promotion.', 'submitted_at' => now()]);

    $this->actingAs($admin)->patchJson("/api/admin/accounts/{$learner->id}/role", ['role' => 'member'])->assertOk();

    $learner->refresh();
    expect($learner->role)->toBe('member')->and($learner->is_learner)->toBeTrue();
    expect(StudentLessonProgress::query()->where('student_id', $learner->id)->where('is_completed', true)->exists())->toBeTrue();
    expect(StudentRealization::query()->where('student_id', $learner->id)->exists())->toBeTrue();

    $this->actingAs($learner)->getJson('/api/learning')->assertOk()->assertJsonFragment(['title' => 'Saved before promotion']);
    $this->actingAs($admin)->getJson('/api/admin/progress?student=Promoted')->assertOk()->assertJsonFragment(['name' => 'Promoted Learner']);
    $this->actingAs($learner)->getJson('/api/admin/dashboard')->assertForbidden();
});
