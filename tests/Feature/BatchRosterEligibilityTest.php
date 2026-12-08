<?php

use App\Models\User;
use App\Models\ZoomBatch;
use App\Models\ZoomBatchMembership;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function rosterEligibilityUser(string $role, string $email): User
{
    return User::create(['name' => ucfirst($role).' roster user', 'email' => $email, 'password' => 'StrongPass123!', 'role' => $role]);
}

it('lists only unassigned learners while retaining historical-only members as eligible', function () {
    $admin = rosterEligibilityUser('admin', 'roster-filter-admin@example.test');
    $selectedBatch = ZoomBatch::create(['name' => 'Selected roster batch', 'status' => 'active', 'capacity' => 30, 'created_by' => $admin->id]);
    $otherBatch = ZoomBatch::create(['name' => 'Other roster batch', 'status' => 'active', 'capacity' => 30, 'created_by' => $admin->id]);
    $inSelected = rosterEligibilityUser('student', 'roster-selected@example.test');
    $inOther = rosterEligibilityUser('student', 'roster-other@example.test');
    $historical = rosterEligibilityUser('student', 'roster-historical@example.test');
    $unassigned = rosterEligibilityUser('student', 'roster-unassigned@example.test');
    ZoomBatchMembership::create(['zoom_batch_id' => $selectedBatch->id, 'student_id' => $inSelected->id, 'status' => 'active', 'joined_at' => now(), 'created_by' => $admin->id]);
    ZoomBatchMembership::create(['zoom_batch_id' => $otherBatch->id, 'student_id' => $inOther->id, 'status' => 'active', 'joined_at' => now(), 'created_by' => $admin->id]);
    ZoomBatchMembership::create(['zoom_batch_id' => $otherBatch->id, 'student_id' => $historical->id, 'status' => 'transferred', 'joined_at' => now()->subDays(4), 'ended_at' => now()->subDays(2), 'created_by' => $admin->id]);

    $eligibleIds = $this->actingAs($admin)->getJson('/api/admin/zoom/batches/students')->assertOk()->json('students.*.id');
    expect($eligibleIds)->toContain($historical->id, $unassigned->id)
        ->and($eligibleIds)->not->toContain($inSelected->id, $inOther->id);

    $this->postJson("/api/admin/zoom/batches/{$selectedBatch->id}/students", ['student_id' => $inOther->id])->assertStatus(409);
    expect(ZoomBatchMembership::query()->where('student_id', $inOther->id)->where('status', 'active')->count())->toBe(1);
    $this->postJson("/api/admin/zoom/batches/{$selectedBatch->id}/students", ['student_id' => $unassigned->id])->assertCreated();
    $eligibleAfter = $this->getJson('/api/admin/zoom/batches/students')->assertOk()->json('students.*.id');
    expect($eligibleAfter)->not->toContain($unassigned->id);
});
