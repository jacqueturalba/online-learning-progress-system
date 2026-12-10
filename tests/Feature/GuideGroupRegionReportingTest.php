<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function groupRegionUser(string $role, string $email, array $attributes = []): User
{
    $user = User::create(array_merge(['name' => ucfirst($role).' Group Region', 'email' => $email, 'password' => 'StrongPass123!', 'role' => $role], array_diff_key($attributes, ['referred_by_member_id' => true])));
    if (array_key_exists('referred_by_member_id', $attributes)) $user->forceFill(['referred_by_member_id' => $attributes['referred_by_member_id']])->save();
    return $user;
}

it('filters Members by their own group and region and exports the filtered profile fields', function () {
    $admin = groupRegionUser('admin', 'member-profile-filter-admin@example.test');
    $north = groupRegionUser('member', 'member-profile-north@example.test', ['name' => 'North Guide', 'user_group' => 'MDM', 'region' => 'North']);
    $south = groupRegionUser('member', 'member-profile-south@example.test', ['name' => 'South Guide', 'user_group' => 'MDM', 'region' => 'South']);
    $empty = groupRegionUser('member', 'member-profile-empty@example.test', ['name' => 'Unassigned Guide']);

    $this->actingAs($admin)->getJson('/api/admin/reports?report=members&member_group=MDM&member_region=North&search=Guide')->assertOk()
        ->assertJsonPath('rows.total', 1)->assertJsonPath('rows.data.0.user_group', 'MDM')->assertJsonPath('rows.data.0.region', 'North');
    $this->getJson('/api/admin/reports?report=members&member_group=none')->assertOk()->assertJsonPath('rows.total', 1)->assertJsonPath('rows.data.0.id', $empty->id);
    $csv = $this->get('/api/admin/reports?report=members&member_region=South&format=csv')->assertOk()->streamedContent();
    expect($csv)->toContain('Group')->toContain('Region')->toContain('South Guide')->not->toContain('North Guide');
});

it('shows and filters the currently assigned Guide profile in referral reports and the Students list', function () {
    $admin = groupRegionUser('admin', 'guide-profile-filter-admin@example.test');
    $guideNorth = groupRegionUser('member', 'guide-profile-north@example.test', ['name' => 'North Guide', 'user_group' => 'MDM', 'region' => 'North']);
    $guideSouth = groupRegionUser('member', 'guide-profile-south@example.test', ['name' => 'South Guide', 'user_group' => 'MDM', 'region' => 'South']);
    $unassignedGuide = groupRegionUser('member', 'guide-profile-empty@example.test', ['name' => 'Empty Guide']);
    $northStudent = groupRegionUser('student', 'guide-student-north@example.test', ['name' => 'North Student', 'referred_by_member_id' => $guideNorth->id]);
    $southStudent = groupRegionUser('student', 'guide-student-south@example.test', ['name' => 'South Student', 'referred_by_member_id' => $guideSouth->id]);
    $emptyGuideStudent = groupRegionUser('student', 'guide-student-empty-guide@example.test', ['name' => 'Empty Guide Student', 'referred_by_member_id' => $unassignedGuide->id]);
    $noGuideStudent = groupRegionUser('student', 'guide-student-no-guide@example.test', ['name' => 'No Guide Student']);

    $referral = $this->actingAs($admin)->getJson('/api/admin/referral-report?guide_group=MDM&guide_region=North')->assertOk();
    expect($referral->json('pagination.total'))->toBe(1)->and($referral->json('rows.0.id'))->toBe($northStudent->id)
        ->and($referral->json('rows.0.guide_group'))->toBe('MDM')->and($referral->json('rows.0.guide_region'))->toBe('North');
    $referralCsv = $this->get('/api/admin/referral-report?format=csv&guide_group=MDM&guide_region=North')->assertOk()->streamedContent();
    expect($referralCsv)->toContain('Guide Group')->toContain('North Student')->toContain('North')->not->toContain('South Student');
    $unassigned = $this->getJson('/api/admin/referral-report?guide_group=unassigned')->assertOk();
    expect($unassigned->json('pagination.total'))->toBe(2)
        ->and(collect($unassigned->json('rows'))->pluck('id')->all())->toContain($emptyGuideStudent->id, $noGuideStudent->id);

    $students = $this->getJson('/api/admin/students?guide_group=MDM&guide_region=South')->assertOk();
    expect($students->json('students.total'))->toBe(1)->and($students->json('students.data.0.id'))->toBe($southStudent->id)
        ->and($students->json('students.data.0.referrer.user_group'))->toBe('MDM')->and($students->json('students.data.0.referrer.region'))->toBe('South');
    expect($southStudent->fresh()->user_group)->toBeNull()->and($southStudent->fresh()->region)->toBeNull();
    $all = $this->getJson('/api/admin/students?search=No+Guide+Student')->assertOk();
    expect($all->json('students.total'))->toBe(1)->and($all->json('students.data.0.referrer'))->toBeNull();
});

