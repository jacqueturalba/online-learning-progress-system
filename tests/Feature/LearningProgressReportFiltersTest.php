<?php

use App\Models\Category;
use App\Models\Lesson;
use App\Models\StudentCategoryProgress;
use App\Models\StudentLessonProgress;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

function progressFilterUser(string $role, string $name, string $email, ?string $paceGroup = null): User
{
    return User::create(['name' => $name, 'email' => $email, 'password' => 'StrongPass123!', 'role' => $role, 'pace_group' => $paceGroup]);
}

it('filters progress by pace group and search before pagination and applies the same filters to exports', function () {
    $admin = progressFilterUser('admin', 'Report Admin', 'progress-filter-admin@example.test');
    $groupA1 = progressFilterUser('student', 'Target Learner One', 'needle-one@example.test', 'A');
    $groupA2 = progressFilterUser('student', 'Target Learner Two', 'needle-two@example.test', 'A');
    $groupB = progressFilterUser('student', 'Target Learner B', 'needle-b@example.test', 'B');
    $groupC = progressFilterUser('student', 'Target Learner C', 'needle-c@example.test', 'C');
    $groupD = progressFilterUser('student', 'Target Learner D', 'needle-d@example.test', 'D');
    $unassigned = progressFilterUser('student', 'Target Learner None', 'needle-none@example.test');
    DB::table('users')->where('id', $groupA1->id)->update(['pseudocode' => 'NEEDLE-PSEUDOCODE']);
    $groupAs = [$groupA1, $groupA2];
    foreach (range(3, 26) as $number) $groupAs[] = progressFilterUser('student', "Target Learner {$number}", "needle-{$number}@example.test", 'A');
    $category = Category::create(['name' => 'Searchable progress category', 'sort_order' => 1, 'is_active' => true]);
    $lesson = Lesson::create(['category_id' => $category->id, 'title' => 'Searchable lesson', 'sort_order' => 1, 'is_published' => true]);
    foreach ([...$groupAs, $groupB, $groupC, $groupD, $unassigned] as $student) {
        StudentLessonProgress::create(['student_id' => $student->id, 'lesson_id' => $lesson->id, 'is_completed' => true, 'completed_at' => now()]);
        StudentCategoryProgress::create(['student_id' => $student->id, 'category_id' => $category->id, 'started_at' => now()]);
    }
    DB::table('student_realizations')->insert(['student_id' => $groupA1->id, 'lesson_id' => $lesson->id, 'realization' => 'Searchable realization', 'submitted_at' => now(), 'created_at' => now(), 'updated_at' => now()]);

    $page = $this->actingAs($admin)->getJson('/api/admin/reports?'.http_build_query([
        'report' => 'student_completion', 'pace_group' => 'A', 'search' => 'NEEDLE', 'page' => 2, 'per_page' => 25,
    ]))->assertOk();
    expect($page->json('rows.total'))->toBe(26)
        ->and($page->json('rows.data'))->toHaveCount(1)
        ->and($page->json('rows.data.0.pace_group'))->toBe('A');

    foreach (['B', 'C', 'D'] as $pace) {
        $this->getJson('/api/admin/reports?report=student_completion&pace_group='.$pace.'&search=needle')->assertOk()->assertJsonPath('rows.total', 1);
    }
    $pseudocodeSearch = $this->getJson('/api/admin/reports?report=student_completion&pace_group=A&search=needle-pseudocode')->assertOk();
    expect($pseudocodeSearch->json('rows.total'))->toBe(1)
        ->and($pseudocodeSearch->json('rows.data.0.pseudocode'))->toBe('NEEDLE-PSEUDOCODE');

    $lessonSearch = $this->getJson('/api/admin/reports?report=lesson_completion&pace_group=A&search=searchable')->assertOk();
    expect($lessonSearch->json('rows.total'))->toBe(1)->and($lessonSearch->json('rows.data.0.completed_students'))->toBe(26);
    $lessonSearch = $this->getJson('/api/admin/reports?report=lesson_completion&pace_group=A&search=searchable')->assertOk();
    expect($lessonSearch->json('rows.total'))->toBe(1)->and($lessonSearch->json('rows.data.0.completed_students'))->toBe(26);
    $realizationSearch = $this->getJson('/api/admin/reports?report=realizations&pace_group=A&search=needle-pseudocode')->assertOk();
    expect($realizationSearch->json('rows.total'))->toBe(1)->and($realizationSearch->json('rows.data.0.student_id'))->toBe($groupA1->id);

    $unassignedRows = $this->getJson('/api/admin/reports?report=category_progress&pace_group=none&search=needle')->assertOk();
    expect($unassignedRows->json('rows.total'))->toBe(1)->and($unassignedRows->json('rows.data.0.student_id'))->toBe($unassigned->id);

    $csv = $this->get('/api/admin/reports?'.http_build_query([
        'report' => 'student_completion', 'format' => 'csv', 'pace_group' => 'A', 'search' => 'needle', 'columns' => 'student_name,pseudocode',
    ]))->assertOk()->streamedContent();
    expect($csv)->toContain('Student,');
    expect(substr_count($csv, 'Target Learner'))->toBe(26)
        ->and($csv)->toContain('NEEDLE-PSEUDOCODE')
        ->and($csv)->not->toContain('Target Learner B')
        ->and($csv)->not->toContain('Target Learner None');

    $defaultCsv = $this->get('/api/admin/reports?report=category_progress&format=csv')->assertOk()->streamedContent();
    $header = str_getcsv(explode("\n", preg_replace('/^\xEF\xBB\xBF/', '', $defaultCsv))[0]);
    expect($header[0])->toBe('Pseudocode header');
});
