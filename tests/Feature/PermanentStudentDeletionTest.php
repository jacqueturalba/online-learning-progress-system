<?php

use App\Models\Category;
use App\Models\Lesson;
use App\Models\PersonalReferralAttribution;
use App\Models\PromotionalAttribution;
use App\Models\PromotionalCampaign;
use App\Models\StudentLessonProgress;
use App\Models\StudentRealization;
use App\Models\User;
use App\Models\ZoomAttendanceRecord;
use App\Models\ZoomBatch;
use App\Models\ZoomBatchMembership;
use App\Models\ZoomSession;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

function deletionTestUser(string $role, string $email): User
{
    return User::create(['name' => ucfirst($role).' Delete Test', 'email' => $email, 'password' => 'StrongPass123!', 'role' => $role]);
}

it('keeps ordinary deletion blocked by history and requires the exact server confirmation phrase', function () {
    $admin = deletionTestUser('admin', 'permanent-delete-validation-admin@example.test');
    $member = deletionTestUser('member', 'permanent-delete-validation-member@example.test');
    $student = deletionTestUser('student', 'permanent-delete-validation-student@example.test');
    $category = Category::create(['name' => 'Permanent deletion validation category', 'sort_order' => 1, 'is_active' => true]);
    $lesson = Lesson::create(['category_id' => $category->id, 'title' => 'Validation lesson', 'sort_order' => 1, 'is_published' => true]);
    StudentLessonProgress::create(['student_id' => $student->id, 'lesson_id' => $lesson->id]);

    $this->actingAs($admin)->deleteJson("/api/admin/students/{$student->id}")->assertUnprocessable()
        ->assertJsonPath('message', 'This student has learning or Zoom history. Archive the account to preserve its records.');
    $this->deleteJson("/api/admin/students/{$student->id}/permanent", ['confirmation_phrase' => 'Permanently Delete'])
        ->assertUnprocessable()->assertJsonValidationErrors('confirmation_phrase');
    $this->actingAs($member)->deleteJson("/api/admin/students/{$student->id}/permanent", ['confirmation_phrase' => 'permanently delete'])->assertForbidden();
    expect($student->fresh())->not->toBeNull()->and(StudentLessonProgress::query()->where('student_id', $student->id)->exists())->toBeTrue();
});

it('preserves the existing simple deletion flow for students without history', function () {
    $admin = deletionTestUser('admin', 'simple-delete-admin@example.test');
    $student = deletionTestUser('student', 'simple-delete-student@example.test');

    $this->actingAs($admin)->deleteJson("/api/admin/students/{$student->id}")->assertOk()->assertJsonPath('message', 'Student account deleted.');
    expect(User::query()->find($student->id))->toBeNull();
});

it('permanently removes student-owned records while preserving shared materials, other students, and referral sources', function () {
    Storage::fake('local');
    $admin = deletionTestUser('super_admin', 'permanent-delete-admin@example.test');
    $student = deletionTestUser('student', 'permanent-delete-student@example.test');
    $otherStudent = deletionTestUser('student', 'permanent-delete-other@example.test');
    $category = Category::create(['name' => 'Permanent deletion shared category', 'sort_order' => 1, 'is_active' => true]);
    $nextCategory = Category::create(['name' => 'Permanent deletion next category', 'sort_order' => 2, 'is_active' => true]);
    $lesson = Lesson::create(['category_id' => $category->id, 'title' => 'Shared lesson', 'sort_order' => 1, 'is_published' => true]);
    StudentLessonProgress::create(['student_id' => $student->id, 'lesson_id' => $lesson->id, 'progress_percentage' => 45]);
    StudentLessonProgress::create(['student_id' => $otherStudent->id, 'lesson_id' => $lesson->id, 'progress_percentage' => 20]);
    StudentRealization::create(['student_id' => $student->id, 'lesson_id' => $lesson->id, 'realization' => 'Private learning response', 'submitted_at' => now()]);

    $batch = ZoomBatch::create(['name' => 'Shared batch', 'status' => 'active', 'capacity' => 15, 'created_by' => $admin->id]);
    ZoomBatchMembership::create(['zoom_batch_id' => $batch->id, 'student_id' => $student->id, 'status' => 'transferred', 'joined_at' => now()->subDay(), 'ended_at' => now(), 'created_by' => $admin->id]);
    $session = ZoomSession::create(['zoom_batch_id' => $batch->id, 'category_id' => $category->id, 'lesson_id' => $lesson->id, 'title' => 'Shared session', 'meeting_url' => 'https://zoom.us/j/123456789', 'scheduled_at' => now(), 'is_active' => true]);
    ZoomAttendanceRecord::create(['zoom_session_id' => $session->id, 'zoom_meeting_uuid' => 'delete-test-meeting', 'student_id' => $student->id, 'participant_name' => $student->pseudocode, 'duration_seconds' => 120, 'match_status' => 'matched']);
    ZoomAttendanceRecord::create(['zoom_session_id' => $session->id, 'zoom_meeting_uuid' => 'delete-test-meeting', 'student_id' => $otherStudent->id, 'participant_name' => $otherStudent->pseudocode, 'duration_seconds' => 90, 'match_status' => 'matched']);

    DB::table('student_category_transfers')->insert(['student_id' => $student->id, 'from_category_id' => $category->id, 'to_category_id' => $nextCategory->id, 'transferred_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
    DB::table('student_milestone_responses')->insert(['student_id' => $student->id, 'lesson_id' => $lesson->id, 'milestone_key' => 'delete-test', 'response' => 'Private response', 'submitted_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
    DB::table('student_enrollment_settings')->insert(['student_id' => $student->id, 'enabled' => true, 'lesson_number' => 0, 'created_at' => now(), 'updated_at' => now()]);
    DB::table('student_enrollment_forms')->insert(['student_id' => $student->id, 'revision' => 1, 'status' => 'submitted', 'id_document_path' => "enrollment/{$student->id}/id.png", 'picture_path' => "enrollment/{$student->id}/picture.png", 'created_at' => now(), 'updated_at' => now()]);
    Storage::disk('local')->put("enrollment/{$student->id}/id.png", 'private id');
    Storage::disk('local')->put("enrollment/{$student->id}/picture.png", 'private picture');

    $campaign = PromotionalCampaign::create(['owner_user_id' => $student->id, 'name' => 'Shared student source', 'category' => 'other', 'source' => 'events', 'referral_code' => 'DELETEKEEP001']);
    PromotionalAttribution::create(['campaign_id' => $campaign->id, 'promotion_user_id' => $student->id, 'student_id' => $otherStudent->id, 'campaign_category' => 'other', 'campaign_source' => 'events', 'referral_code' => $campaign->referral_code, 'registered_at' => now()]);
    PersonalReferralAttribution::create(['referrer_user_id' => $student->id, 'student_id' => $otherStudent->id, 'referral_code' => $student->referral_code, 'registered_at' => now()]);

    $this->actingAs($admin)->deleteJson("/api/admin/students/{$student->id}/permanent", ['confirmation_phrase' => '  permanently delete  '])->assertOk();

    expect(User::query()->find($student->id))->toBeNull()
        ->and(StudentLessonProgress::query()->where('student_id', $student->id)->exists())->toBeFalse()
        ->and(StudentRealization::query()->where('student_id', $student->id)->exists())->toBeFalse()
        ->and(DB::table('student_category_transfers')->where('student_id', $student->id)->exists())->toBeFalse()
        ->and(DB::table('student_milestone_responses')->where('student_id', $student->id)->exists())->toBeFalse()
        ->and(DB::table('student_enrollment_settings')->where('student_id', $student->id)->exists())->toBeFalse()
        ->and(DB::table('student_enrollment_forms')->where('student_id', $student->id)->exists())->toBeFalse()
        ->and(ZoomBatchMembership::query()->where('student_id', $student->id)->exists())->toBeFalse()
        ->and(ZoomAttendanceRecord::query()->where('student_id', $student->id)->exists())->toBeFalse()
        ->and(Storage::disk('local')->exists("enrollment/{$student->id}/id.png"))->toBeFalse()
        ->and(User::query()->find($otherStudent->id))->not->toBeNull()
        ->and(StudentLessonProgress::query()->where('student_id', $otherStudent->id)->exists())->toBeTrue()
        ->and(ZoomAttendanceRecord::query()->where('student_id', $otherStudent->id)->exists())->toBeTrue()
        ->and(Category::query()->find($category->id))->not->toBeNull()
        ->and(Lesson::query()->find($lesson->id))->not->toBeNull()
        ->and(PromotionalCampaign::query()->find($campaign->id)?->owner_user_id)->toBeNull()
        ->and(PromotionalAttribution::query()->where('student_id', $otherStudent->id)->value('promotion_user_id'))->toBeNull()
        ->and(PersonalReferralAttribution::query()->where('student_id', $otherStudent->id)->value('referrer_user_id'))->toBeNull();

    $audit = DB::table('administrative_audits')->where('action', 'student.permanently_deleted')->first();
    expect($audit)->not->toBeNull()->and($audit->actor_user_id)->toBe($admin->id)->and(json_decode($audit->metadata, true)['deleted_student_id'])->toBe($student->id);
});

it('rolls back all deletion work when a dependent delete fails', function () {
    $admin = deletionTestUser('admin', 'permanent-delete-rollback-admin@example.test');
    $student = deletionTestUser('student', 'permanent-delete-rollback-student@example.test');
    $category = Category::create(['name' => 'Permanent deletion rollback category', 'sort_order' => 1, 'is_active' => true]);
    $lesson = Lesson::create(['category_id' => $category->id, 'title' => 'Rollback lesson', 'sort_order' => 1, 'is_published' => true]);
    StudentLessonProgress::create(['student_id' => $student->id, 'lesson_id' => $lesson->id]);

    User::deleting(function (User $deleting) use ($student): void {
        if ($deleting->id === $student->id) throw new RuntimeException('Simulated dependent constraint failure.');
    });
    $this->actingAs($admin)->deleteJson("/api/admin/students/{$student->id}/permanent", ['confirmation_phrase' => 'permanently delete'])
        ->assertStatus(409)->assertJsonPath('message', 'Permanent deletion failed. No account or database records were removed. Resolve the related-record issue and try again.');

    expect(User::query()->find($student->id))->not->toBeNull()
        ->and(StudentLessonProgress::query()->where('student_id', $student->id)->exists())->toBeTrue()
        ->and(DB::table('administrative_audits')->where('action', 'student.permanently_deleted')->exists())->toBeFalse();
});

