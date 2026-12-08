<?php

use App\Models\Category;
use App\Models\Lesson;
use App\Models\StudentLessonProgress;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;

uses(RefreshDatabase::class);

function bulkImportUser(string $role, string $email): User
{
    return User::create(['name' => ucfirst($role).' Import User', 'email' => $email, 'password' => Hash::make('OriginalPass123!'), 'role' => $role]);
}

function csvUpload(string $contents): UploadedFile
{
    return UploadedFile::fake()->createWithContent('accounts.csv', $contents);
}

it('imports ready rows while resolving a safe duplicate by updating only its name and skipping invalid rows', function () {
    config(['bulk_users.default_password' => 'TemporaryPass123!']);
    Cache::flush();
    $admin = bulkImportUser('admin', 'partial-import-admin@example.test');
    $guide = bulkImportUser('member', 'partial-import-guide@example.test');
    $existing = bulkImportUser('student', 'partial-import-existing@example.test');
    $existing->forceFill(['referred_by_member_id' => $guide->id])->save();
    $category = Category::create(['name' => 'Bulk preservation category', 'sort_order' => 1, 'is_active' => true]);
    $lesson = Lesson::create(['category_id' => $category->id, 'title' => 'Existing learning history', 'sort_order' => 1, 'is_published' => true]);
    StudentLessonProgress::create(['student_id' => $existing->id, 'lesson_id' => $lesson->id, 'is_completed' => true, 'completed_at' => now()]);
    $originalPassword = $existing->password;
    $originalRole = $existing->role;

    $csv = "name,email,role,serial_no,referred_by_serial_no\nUpdated Learner,partial-import-existing@example.test,member,,,\nNew Learner,new-partial-learner@example.test,student,,,\nMissing Email,,student,,,\n";
    $preview = $this->actingAs($admin)->postJson('/api/admin/users/bulk/preview', ['file' => csvUpload($csv)])
        ->assertOk()->assertJsonPath('total_rows', 3)->assertJsonPath('ready_count', 1)->assertJsonPath('attention_count', 1)->assertJsonPath('invalid_count', 1);
    $token = $preview->json('preview_token');
    $preview->assertJsonPath('rows.0.status', 'attention')->assertJsonPath('rows.0.can_update', true)
        ->assertJsonPath('rows.1.status', 'ready')->assertJsonPath('rows.2.status', 'invalid');

    $this->postJson('/api/admin/users/bulk/resolve', ['preview_token' => $token, 'row' => 2, 'action' => 'update_existing'])
        ->assertOk()->assertJsonPath('row.decision', 'update_existing');
    $this->postJson('/api/admin/users/bulk/resolve', ['preview_token' => $token, 'row' => 4, 'action' => 'skip'])
        ->assertOk()->assertJsonPath('row.decision', 'skip');

    $result = $this->postJson('/api/admin/users/bulk/confirm', ['preview_token' => $token])->assertOk()
        ->assertJsonPath('imported_count', 1)->assertJsonPath('updated_count', 1)->assertJsonPath('skipped_count', 1)
        ->assertJsonPath('failed_count', 0);
    expect($existing->fresh()->name)->toBe('Updated Learner')
        ->and($existing->fresh()->role)->toBe($originalRole)
        ->and($existing->fresh()->is_learner)->toBeTrue()
        ->and($existing->fresh()->password)->toBe($originalPassword)
        ->and($existing->fresh()->referred_by_member_id)->toBe($guide->id)
        ->and(StudentLessonProgress::query()->where('student_id', $existing->id)->where('lesson_id', $lesson->id)->exists())->toBeTrue()
        ->and(User::query()->where('email', 'new-partial-learner@example.test')->count())->toBe(1);

    $retry = $this->postJson('/api/admin/users/bulk/confirm', ['preview_token' => $token])->assertOk();
    expect($retry->json('imported_count'))->toBe(1)->and(User::query()->where('email', 'new-partial-learner@example.test')->count())->toBe(1);
    $this->get('/api/admin/users/bulk/results/'.$token)->assertOk()->assertHeader('Content-Type', 'text/csv; charset=UTF-8');
});

it('marks split email and serial matches as ambiguous and permits only a skip', function () {
    config(['bulk_users.default_password' => 'TemporaryPass123!']);
    Cache::flush();
    $admin = bulkImportUser('super_admin', 'ambiguous-import-admin@example.test');
    $emailOwner = bulkImportUser('member', 'email-owner@example.test');
    $serialOwner = bulkImportUser('member', 'serial-owner@example.test');
    $serialOwner->forceFill(['serial_no' => 'SERIAL-OWNER-01'])->save();

    $csv = "name,email,role,serial_no,referred_by_serial_no\nAmbiguous, email-owner@example.test,member,SERIAL-OWNER-01,\n";
    $preview = $this->actingAs($admin)->postJson('/api/admin/users/bulk/preview', ['file' => csvUpload($csv)])->assertOk()
        ->assertJsonPath('attention_count', 1)->assertJsonPath('rows.0.status', 'attention')->assertJsonPath('rows.0.can_update', false);
    $token = $preview->json('preview_token');
    $this->postJson('/api/admin/users/bulk/resolve', ['preview_token' => $token, 'row' => 2, 'action' => 'update_existing'])->assertUnprocessable();
    $this->postJson('/api/admin/users/bulk/resolve', ['preview_token' => $token, 'row' => 2, 'action' => 'skip'])->assertOk();
    $this->postJson('/api/admin/users/bulk/confirm', ['preview_token' => $token])->assertOk()->assertJsonPath('skipped_count', 1);
    expect($emailOwner->fresh()->name)->not->toBe('Ambiguous')->and($serialOwner->fresh()->name)->not->toBe('Ambiguous');
});

it('marks duplicate emails within the uploaded file and still imports one valid row', function () {
    config(['bulk_users.default_password' => 'TemporaryPass123!']);
    Cache::flush();
    $admin = bulkImportUser('admin', 'duplicate-import-admin@example.test');
    $csv = "name,email,role,serial_no,referred_by_serial_no\nFirst,new-duplicate@example.test,student,,,\nSecond,new-duplicate@example.test,student,,,\n";
    $preview = $this->actingAs($admin)->postJson('/api/admin/users/bulk/preview', ['file' => csvUpload($csv)])->assertOk()
        ->assertJsonPath('ready_count', 1)->assertJsonPath('invalid_count', 1);
    $this->postJson('/api/admin/users/bulk/confirm', ['preview_token' => $preview->json('preview_token')])->assertOk()->assertJsonPath('imported_count', 1);
    expect(User::query()->where('email', 'new-duplicate@example.test')->count())->toBe(1);
});

