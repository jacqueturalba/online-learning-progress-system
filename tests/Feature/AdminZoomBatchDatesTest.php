<?php

use App\Models\User;
use App\Models\ZoomBatch;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;

uses(RefreshDatabase::class);

function batchDatesAdmin(): User
{
    return User::create(['name' => 'Batch dates admin', 'email' => 'batch-dates-admin@example.test', 'password' => Hash::make('StrongPass123!'), 'role' => 'admin']);
}

function batchDatePayload(array $overrides = []): array
{
    return $overrides + ['name' => 'Date cohort', 'status' => 'draft', 'capacity' => 30, 'start_date' => '2026-06-01', 'end_date' => null];
}

it('requires a start date and validates an optional end date on create and edit', function () {
    $admin = batchDatesAdmin();

    $ongoing = $this->actingAs($admin)->postJson('/api/admin/zoom/batches', batchDatePayload())->assertCreated()
        ->assertJsonPath('batch.start_date', '2026-06-01')->assertJsonPath('batch.end_date', null);
    $batchId = $ongoing->json('batch.id');

    $this->postJson('/api/admin/zoom/batches', batchDatePayload(['name' => 'Dated cohort', 'end_date' => '2026-07-01']))
        ->assertCreated()->assertJsonPath('batch.end_date', '2026-07-01');

    $this->postJson('/api/admin/zoom/batches', batchDatePayload(['start_date' => null]))
        ->assertUnprocessable()->assertJsonValidationErrors('start_date');
    $this->putJson("/api/admin/zoom/batches/{$batchId}", batchDatePayload(['end_date' => '2026-05-31']))
        ->assertUnprocessable()->assertJsonValidationErrors('end_date');

    $this->putJson("/api/admin/zoom/batches/{$batchId}", batchDatePayload(['start_date' => '2026-06-02', 'end_date' => '2026-06-03']))
        ->assertOk()->assertJsonPath('batch.start_date', '2026-06-02')->assertJsonPath('batch.end_date', '2026-06-03');
});

it('keeps historical batches without invented dates visible', function () {
    $admin = batchDatesAdmin();
    $batch = ZoomBatch::create(['name' => 'Legacy date-less batch']);

    $this->actingAs($admin)->getJson("/api/admin/zoom/batches/{$batch->id}")
        ->assertOk()->assertJsonPath('batch.start_date', null)->assertJsonPath('batch.end_date', null);
});
