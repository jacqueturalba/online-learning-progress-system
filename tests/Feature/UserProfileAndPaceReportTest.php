<?php

use App\Models\Category;
use App\Models\Lesson;
use App\Models\User;
use App\Models\ZoomBatch;
use App\Models\ZoomBatchMembership;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

function profileAndPaceUser(string $role, string $email, array $extra = []): User
{
    return User::create(array_merge(['name' => ucfirst($role).' Fixture', 'email' => $email, 'password' => 'StrongPass123!', 'role' => $role], $extra));
}

it('saves optional group and region only for member and administrator profiles', function () {
    $admin = profileAndPaceUser('super_admin', 'profile-fields-admin@example.test');
    $member = profileAndPaceUser('member', 'profile-fields-member@example.test');
    $manager = profileAndPaceUser('admin', 'profile-fields-manager@example.test');
    $student = profileAndPaceUser('student', 'profile-fields-student@example.test');

    foreach ([$member, $manager, $admin] as $account) {
        $this->actingAs($admin)->putJson("/api/admin/accounts/{$account->id}/profile-fields", ['user_group' => 'MDM', 'region' => 'North'])->assertOk();
        expect($account->fresh()->user_group)->toBe('MDM')->and($account->fresh()->region)->toBe('North');
    }
    $this->putJson("/api/admin/accounts/{$member->id}/profile-fields", ['user_group' => null, 'region' => null])->assertOk();
    expect($member->fresh()->user_group)->toBeNull()->and($member->fresh()->region)->toBeNull();
    $this->putJson("/api/admin/accounts/{$student->id}/profile-fields", ['user_group' => 'Children'])->assertNotFound();
    expect($student->fresh()->user_group)->toBeNull()->and($student->fresh()->region)->toBeNull();
});

it('includes eligible students without activity in the pace report and filters and exports server-side', function () {
    $admin = profileAndPaceUser('admin', 'pace-report-admin@example.test');
    $category = Category::create(['name' => 'Pace category', 'sort_order' => 1, 'is_active' => true]);
    $lesson = Lesson::create(['category_id' => $category->id, 'title' => 'Pace lesson', 'sort_order' => 1, 'is_published' => true]);
    $started = profileAndPaceUser('student', 'pace-report-started@example.test', ['name' => 'Pace Started']);
    $notStarted = profileAndPaceUser('student', 'pace-report-idle@example.test', ['name' => 'Pace Idle']);
    DB::table('student_lesson_progress')->insert(['student_id' => $started->id, 'lesson_id' => $lesson->id, 'is_completed' => false, 'progress_percentage' => 10, 'created_at' => now(), 'updated_at' => now()]);

    $all = $this->actingAs($admin)->getJson('/api/admin/reports?report=pace_report&search=pace&per_page=25&page=1')->assertOk();
    expect($all->json('rows.total'))->toBe(2)->and($all->json('rows.data'))->toHaveCount(2);
    $idle = $this->getJson('/api/admin/reports?report=pace_report&search=idle&pace_filter=not_started')->assertOk();
    expect($idle->json('rows.total'))->toBe(1)->and($idle->json('rows.data.0.pace_status'))->toBe('not_started')
        ->and($idle->json('rows.data.0.completed_lessons'))->toBe(0)->and($idle->json('summary.total_students'))->toBe(1);
    $csv = $this->get('/api/admin/reports?report=pace_report&format=csv&search=idle&pace_filter=not_started')->assertOk()->streamedContent();
    expect($csv)->toContain('Pace Idle')->not->toContain('Pace Started');
});

it('combines the admin student batch filter with search and preserves unassigned roster counts', function () {
    $admin = profileAndPaceUser('admin', 'student-batch-admin@example.test');
    $batch = ZoomBatch::create(['name' => 'Roster filter batch', 'status' => 'active', 'capacity' => 20, 'created_by' => $admin->id]);
    $assigned = profileAndPaceUser('student', 'student-batch-assigned@example.test', ['name' => 'Batch Search Match']);
    $unassigned = profileAndPaceUser('student', 'student-batch-unassigned@example.test', ['name' => 'Unassigned Search Match']);
    ZoomBatchMembership::create(['zoom_batch_id' => $batch->id, 'student_id' => $assigned->id, 'status' => 'active', 'joined_at' => now(), 'created_by' => $admin->id]);

    $selected = $this->actingAs($admin)->getJson('/api/admin/students?'.http_build_query(['batch_id' => $batch->id, 'search' => 'Search Match']))->assertOk();
    expect($selected->json('students.total'))->toBe(1)->and($selected->json('students.data.0.id'))->toBe($assigned->id);
    $none = $this->getJson('/api/admin/students?batch_id=none&search=Search+Match')->assertOk();
    expect($none->json('students.total'))->toBe(1)->and($none->json('students.data.0.id'))->toBe($unassigned->id);
});

