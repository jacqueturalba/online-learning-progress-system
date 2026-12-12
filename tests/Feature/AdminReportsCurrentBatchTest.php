<?php

use App\Models\Category;
use App\Models\Lesson;
use App\Models\StudentCategoryProgress;
use App\Models\StudentLessonProgress;
use App\Models\User;
use App\Models\ZoomBatch;
use App\Models\ZoomBatchMembership;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

uses(RefreshDatabase::class);

function currentBatchReportUser(string $role, string $email): User
{
    return User::create([
        'name' => ucfirst($role).' Batch Report User',
        'email' => $email,
        'password' => Hash::make('StrongPass123!'),
        'role' => $role,
        'pace_group' => 'B',
    ]);
}

function currentBatchReportMembership(ZoomBatch $batch, User $student, string $status = 'active'): ZoomBatchMembership
{
    return ZoomBatchMembership::create([
        'zoom_batch_id' => $batch->id,
        'student_id' => $student->id,
        'status' => $status,
        'joined_at' => now(),
        'ended_at' => $status === 'active' ? null : now(),
    ]);
}

it('filters learning activity by its historical batch and reports current assignment separately', function () {
    $admin = currentBatchReportUser('admin', 'current-batch-report-admin@example.test');
    $assigned = currentBatchReportUser('student', 'current-batch-report-assigned@example.test');
    $unassigned = currentBatchReportUser('student', 'current-batch-report-unassigned@example.test');
    $assigned->update(['name' => 'Assigned Historical Learner']);
    $unassigned->update(['name' => 'Unassigned Historical Learner']);
    $batch = ZoomBatch::create(['name' => 'Current activity batch', 'status' => 'active']);
    $membership = currentBatchReportMembership($batch, $assigned);

    $category = Category::create(['name' => 'Historical activity category', 'sort_order' => 1, 'is_active' => true]);
    $lesson = Lesson::create([
        'category_id' => $category->id,
        'title' => 'Completed before assignment',
        'sort_order' => 1,
        'duration_seconds' => 120,
        'is_published' => true,
    ]);
    $activityDate = now()->subDays(10);
    $membership->update(['joined_at' => $activityDate->copy()->subDay()]);

    foreach ([$assigned, $unassigned] as $student) {
        StudentLessonProgress::create([
            'student_id' => $student->id,
            'lesson_id' => $lesson->id,
            'is_completed' => true,
            'completed_at' => $activityDate,
            'last_watched_at' => $activityDate,
        ]);
        StudentCategoryProgress::create([
            'student_id' => $student->id,
            'category_id' => $category->id,
            'started_at' => $activityDate,
            'completed_at' => $activityDate,
        ]);
        DB::table('student_realizations')->insert([
            'student_id' => $student->id,
            'lesson_id' => $lesson->id,
            'realization' => 'Local test content',
            'submitted_at' => $activityDate,
            'created_at' => $activityDate,
            'updated_at' => $activityDate,
        ]);
    }

    $this->actingAs($admin);
    foreach (['lesson_completion', 'student_completion', 'category_progress', 'realizations'] as $report) {
        $response = $this->getJson('/api/admin/reports?'.http_build_query([
            'report' => $report,
            'batch_id' => $batch->id,
            'batch_basis' => 'activity',
            'category_id' => $category->id,
            'date_from' => $activityDate->toDateString(),
            'date_to' => $activityDate->toDateString(),
        ]))->assertOk();

        expect($response->json('rows.total'))->toBe(1)
            ->and($response->json('rows.data.0.activity_batch_id'))->toBe($batch->id)
            ->and($response->json('rows.data.0.activity_batch_name'))->toBe($batch->name)
            ->and($response->json('rows.data.0.current_batch_id'))->toBe($batch->id)
            ->and($response->json('rows.data.0.current_batch_name'))->toBe($batch->name);

        if ($report !== 'lesson_completion') {
            expect($response->json('rows.data.0.student_id'))->toBe($assigned->id);
        }
    }

    $noBatch = $this->getJson('/api/admin/reports?'.http_build_query([
        'report' => 'student_completion', 'batch_id' => 'none', 'category_id' => $category->id,
    ]))->assertOk();
    expect($noBatch->json('rows.total'))->toBe(1)
        ->and($noBatch->json('rows.data.0.student_id'))->toBe($unassigned->id)
        ->and($noBatch->json('rows.data.0.activity_batch_id'))->toBeNull();

    $noBatchRealizations = $this->getJson('/api/admin/reports?'.http_build_query([
        'report' => 'realizations', 'batch_id' => 'none', 'pace_group' => 'B', 'search' => 'unassigned',
    ]))->assertOk();
    expect($noBatchRealizations->json('rows.total'))->toBe(1)
        ->and($noBatchRealizations->json('rows.data.0.student_id'))->toBe($unassigned->id)
        ->and($noBatchRealizations->json('rows.data.0.activity_batch_name'))->toBe('Unavailable');

    $noBatchCsv = $this->get('/api/admin/reports?'.http_build_query([
        'report' => 'realizations', 'format' => 'csv', 'batch_id' => 'none', 'pace_group' => 'B', 'search' => 'unassigned',
    ]))->assertOk()->streamedContent();
    expect($noBatchCsv)->toContain($unassigned->name)->not->toContain($assigned->name);

    $allBatches = $this->getJson('/api/admin/reports?'.http_build_query([
        'report' => 'student_completion', 'category_id' => $category->id,
    ]))->assertOk();
    expect($allBatches->json('rows.total'))->toBe(2);

    $excel = $this->get('/api/admin/reports?'.http_build_query([
        'report' => 'student_completion', 'format' => 'xlsx', 'batch_id' => $batch->id, 'category_id' => $category->id,
    ]))->assertOk();
    expect($excel->getContent())->toStartWith("PK\x03\x04")
        ->and($excel->getContent())->toContain($assigned->name)
        ->and($excel->getContent())->not->toContain($unassigned->name);
    $csv = $this->get('/api/admin/reports?'.http_build_query([
        'report' => 'student_completion', 'format' => 'csv', 'batch_id' => $batch->id, 'category_id' => $category->id,
    ]))->assertOk();
    $csvContent = $csv->streamedContent();
    $this->assertStringContainsString('Current batch', $csvContent);
    $this->assertStringContainsString('Activity batch', $csvContent);
    $this->assertStringContainsString($batch->name, $csvContent);
    $this->assertStringContainsString($assigned->name, $csvContent);
});

it('attributes activity to the latest active membership and does not duplicate rows', function () {
    $admin = currentBatchReportUser('admin', 'latest-current-batch-admin@example.test');
    $student = currentBatchReportUser('student', 'latest-current-batch-student@example.test');
    $oldBatch = ZoomBatch::create(['name' => 'Earlier current batch', 'status' => 'active']);
    $newBatch = ZoomBatch::create(['name' => 'Latest current batch', 'status' => 'active']);
    $oldMembership = currentBatchReportMembership($oldBatch, $student, 'transferred');
    $oldMembership->update(['joined_at' => now()->subDays(10), 'ended_at' => now()->subDays(2)]);
    $newMembership = currentBatchReportMembership($newBatch, $student);
    $newMembership->update(['joined_at' => now()->subDays(2)]);

    $category = Category::create(['name' => 'Transfer activity category', 'sort_order' => 1, 'is_active' => true]);
    $lesson = Lesson::create(['category_id' => $category->id, 'title' => 'One completion', 'sort_order' => 1, 'duration_seconds' => 90, 'is_published' => true]);
    StudentLessonProgress::create(['student_id' => $student->id, 'lesson_id' => $lesson->id, 'is_completed' => true, 'completed_at' => now()->subDays(5)]);

    $this->actingAs($admin)->getJson('/api/admin/reports?'.http_build_query([
        'report' => 'student_completion', 'batch_basis' => 'activity', 'batch_id' => $oldBatch->id,
    ]))->assertOk()->assertJsonPath('rows.total', 1)
        ->assertJsonPath('rows.data.0.activity_batch_id', $oldBatch->id)
        ->assertJsonPath('rows.data.0.activity_batch_name', $oldBatch->name)
        ->assertJsonPath('rows.data.0.current_batch_id', $newBatch->id)
        ->assertJsonPath('rows.data.0.current_batch_name', $newBatch->name);

    $this->getJson('/api/admin/reports?'.http_build_query([
        'report' => 'student_completion', 'batch_basis' => 'activity', 'batch_id' => $newBatch->id,
    ]))->assertOk()->assertJsonPath('rows.total', 0);
});

it('keeps student and category progress under the current batch while exposing recorded activity batch history', function () {
    $admin = currentBatchReportUser('admin', 'batch-basis-admin@example.test');
    $student = currentBatchReportUser('student', 'batch-basis-student@example.test');
    $oldBatch = ZoomBatch::create(['name' => 'Historical activity batch', 'status' => 'active']);
    $currentBatch = ZoomBatch::create(['name' => 'Current assignment batch', 'status' => 'active']);
    $oldMembership = currentBatchReportMembership($oldBatch, $student, 'transferred');
    $activityDate = now()->subDays(15);
    $oldMembership->update(['joined_at' => $activityDate->copy()->subDay(), 'ended_at' => $activityDate->copy()->addDay()]);
    currentBatchReportMembership($currentBatch, $student)->update(['joined_at' => $activityDate->copy()->addDays(2)]);
    $category = Category::create(['name' => 'Batch basis category', 'sort_order' => 1, 'is_active' => true]);
    $lesson = Lesson::create(['category_id' => $category->id, 'title' => 'Retained completion', 'sort_order' => 1, 'duration_seconds' => 90, 'is_published' => true]);
    StudentLessonProgress::create(['student_id' => $student->id, 'lesson_id' => $lesson->id, 'is_completed' => true, 'completed_at' => $activityDate, 'last_watched_at' => $activityDate]);
    StudentCategoryProgress::create(['student_id' => $student->id, 'category_id' => $category->id, 'started_at' => $activityDate, 'completed_at' => $activityDate]);

    $this->actingAs($admin);
    $currentDefault = $this->getJson('/api/admin/reports?'.http_build_query(['report' => 'student_completion', 'batch_id' => $currentBatch->id]))
        ->assertOk()->assertJsonPath('rows.total', 1)->assertJsonPath('rows.data.0.current_batch_id', $currentBatch->id)
        ->assertJsonPath('rows.data.0.activity_batch_id', $oldBatch->id);
    expect($currentDefault->json('filters.batches'))->not->toBeEmpty();

    $this->getJson('/api/admin/reports?'.http_build_query(['report' => 'student_completion', 'batch_id' => $oldBatch->id]))
        ->assertOk()->assertJsonPath('rows.total', 0);
    $this->getJson('/api/admin/reports?'.http_build_query(['report' => 'student_completion', 'batch_basis' => 'activity', 'batch_id' => $oldBatch->id]))
        ->assertOk()->assertJsonPath('rows.total', 1);
    $this->getJson('/api/admin/reports?'.http_build_query(['report' => 'student_completion', 'batch_basis' => 'activity', 'batch_id' => $currentBatch->id]))
        ->assertOk()->assertJsonPath('rows.total', 0);

    $this->getJson('/api/admin/reports?'.http_build_query(['report' => 'category_progress', 'batch_id' => $currentBatch->id]))
        ->assertOk()->assertJsonPath('rows.total', 1)->assertJsonPath('rows.data.0.activity_batch_id', $oldBatch->id);
    $this->getJson('/api/admin/reports?'.http_build_query(['report' => 'category_progress', 'batch_basis' => 'activity', 'batch_id' => $oldBatch->id]))
        ->assertOk()->assertJsonPath('rows.total', 1);
    $this->getJson('/api/admin/reports?'.http_build_query(['report' => 'category_progress', 'batch_basis' => 'activity', 'batch_id' => $currentBatch->id]))
        ->assertOk()->assertJsonPath('rows.total', 0);

    $csv = $this->get('/api/admin/reports?'.http_build_query([
        'report' => 'category_progress', 'format' => 'csv', 'batch_basis' => 'current', 'batch_id' => $currentBatch->id,
    ]))->assertOk()->streamedContent();
    expect($csv)->toContain($student->name)->toContain($oldBatch->name);
    $xlsx = $this->get('/api/admin/reports?'.http_build_query([
        'report' => 'student_completion', 'format' => 'xlsx', 'batch_basis' => 'activity', 'batch_id' => $oldBatch->id,
    ]))->assertOk();
    expect($xlsx->getContent())->toContain($student->name);
});

it('returns category progress for students with no category history and incomplete lesson activity', function () {
    $admin = currentBatchReportUser('admin', 'category-progress-empty-admin@example.test');
    $noActivity = currentBatchReportUser('student', 'category-progress-no-activity@example.test');
    $incomplete = currentBatchReportUser('student', 'category-progress-incomplete@example.test');
    $category = Category::create(['name' => 'Incomplete records category', 'sort_order' => 1, 'is_active' => true]);
    $first = Lesson::create(['category_id' => $category->id, 'title' => 'Started lesson', 'sort_order' => 1, 'duration_seconds' => 90, 'is_published' => true]);
    Lesson::create(['category_id' => $category->id, 'title' => 'Unstarted lesson', 'sort_order' => 2, 'duration_seconds' => 90, 'is_published' => true]);
    StudentLessonProgress::create(['student_id' => $incomplete->id, 'lesson_id' => $first->id, 'is_completed' => false, 'last_position_seconds' => 20, 'last_watched_at' => now()]);

    $response = $this->actingAs($admin)->getJson('/api/admin/reports?report=category_progress&page=1&per_page=25')->assertOk();
    expect($response->json('rows.total'))->toBe(2)
        ->and($response->json('rows.data'))->toHaveCount(2);
    $noActivityRow = collect($response->json('rows.data'))->firstWhere('student_id', $noActivity->id);
    $incompleteRow = collect($response->json('rows.data'))->firstWhere('student_id', $incomplete->id);
    expect($noActivityRow)->not->toBeNull()
        ->and($noActivityRow['id'])->toBeLessThan(0)
        ->and($noActivityRow['completed_lessons'])->toBe(0)
        ->and($noActivityRow['progress_percentage'])->toBe(0)
        ->and($incompleteRow['completed_lessons'])->toBe(0)
        ->and($incompleteRow['total_lessons'])->toBe(2);
});

it('does not infer an activity batch when category progress predates recorded membership history', function () {
    $admin = currentBatchReportUser('admin', 'category-progress-no-history-admin@example.test');
    $student = currentBatchReportUser('student', 'category-progress-no-history-student@example.test');
    $currentBatch = ZoomBatch::create(['name' => 'Later current batch', 'status' => 'active']);
    $category = Category::create(['name' => 'No historical membership category', 'sort_order' => 1, 'is_active' => true]);
    $lesson = Lesson::create(['category_id' => $category->id, 'title' => 'Old category activity', 'sort_order' => 1, 'duration_seconds' => 60, 'is_published' => true]);
    $activityDate = now()->subDays(20);
    currentBatchReportMembership($currentBatch, $student)->update(['joined_at' => $activityDate->copy()->addDays(5)]);
    StudentCategoryProgress::create(['student_id' => $student->id, 'category_id' => $category->id, 'started_at' => $activityDate]);
    StudentLessonProgress::create(['student_id' => $student->id, 'lesson_id' => $lesson->id, 'is_completed' => true, 'completed_at' => $activityDate]);

    $this->actingAs($admin)->getJson('/api/admin/reports?'.http_build_query([
        'report' => 'category_progress', 'batch_basis' => 'activity', 'batch_id' => 'none',
    ]))->assertOk()->assertJsonPath('rows.total', 1)
        ->assertJsonPath('rows.data.0.student_id', $student->id)
        ->assertJsonPath('rows.data.0.activity_batch_id', null)
        ->assertJsonPath('rows.data.0.activity_batch_name', 'Unavailable');

    $this->getJson('/api/admin/reports?'.http_build_query([
        'report' => 'category_progress', 'batch_basis' => 'activity', 'batch_id' => $currentBatch->id,
    ]))->assertOk()->assertJsonPath('rows.total', 0);
});

it('aggregates category lesson completion by activity and current batch without strict SQL grouping errors', function () {
    $admin = currentBatchReportUser('admin', 'grouped-completion-admin@example.test');
    $first = currentBatchReportUser('student', 'grouped-completion-first@example.test');
    $second = currentBatchReportUser('student', 'grouped-completion-second@example.test');
    $firstBatch = ZoomBatch::create(['name' => 'First current assignment', 'status' => 'active']);
    $secondBatch = ZoomBatch::create(['name' => 'Second current assignment', 'status' => 'active']);
    currentBatchReportMembership($firstBatch, $first);
    currentBatchReportMembership($secondBatch, $second);
    $category = Category::create(['name' => 'Grouped completion category', 'sort_order' => 1, 'is_active' => true]);
    $lesson = Lesson::create(['category_id' => $category->id, 'title' => 'Grouped completed lesson', 'sort_order' => 1, 'is_published' => true]);
    foreach ([$first, $second] as $student) {
        StudentLessonProgress::create(['student_id' => $student->id, 'lesson_id' => $lesson->id, 'is_completed' => true, 'completed_at' => now()]);
    }

    $response = $this->actingAs($admin)->getJson('/api/admin/reports?report=lesson_completion&page=1&per_page=25')->assertOk();
    expect($response->json('rows.total'))->toBe(2)
        ->and(collect($response->json('rows.data'))->pluck('activity_batch_name')->all())->toContain($firstBatch->name, $secondBatch->name)
        ->and(collect($response->json('rows.data'))->pluck('current_batch_name')->all())->toContain($firstBatch->name, $secondBatch->name);

    $empty = $this->getJson('/api/admin/reports?report=lesson_completion&category_id='.$category->id.'&date_from=2020-01-01&date_to=2020-01-02')->assertOk();
    expect($empty->json('rows.total'))->toBe(0);
});
