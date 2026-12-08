<?php

use App\Models\Category;
use App\Models\PersonalReferralAttribution;
use App\Models\PromotionalAttribution;
use App\Models\PromotionalCampaign;
use App\Models\StudentCategoryProgress;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

uses(RefreshDatabase::class);

function referralAdminUser(string $role, string $email): User
{
    return User::create(['name' => ucfirst($role).' referral fixture', 'email' => $email, 'password' => 'StrongPass123!', 'role' => $role]);
}

it('lets administrators assign and remove valid referrers and audits each change', function () {
    $admin = referralAdminUser('admin', 'referral-manager@example.test');
    $member = referralAdminUser('member', 'referral-guide@example.test');
    $student = referralAdminUser('student', 'referral-student@example.test');

    $this->actingAs($admin)->putJson("/api/admin/students/{$student->id}/referrer", ['referrer_id' => $member->id])->assertOk();
    expect($student->fresh()->referred_by_member_id)->toBe($member->id);
    $this->putJson("/api/admin/students/{$student->id}/referrer", ['referrer_id' => null])->assertOk();
    expect($student->fresh()->referred_by_member_id)->toBeNull()
        ->and(DB::table('administrative_audits')->where('subject_user_id', $student->id)->count())->toBe(2)
        ->and(DB::table('administrative_audits')->where('subject_user_id', $student->id)->orderBy('id')->first()->previous_referrer_id)->toBeNull();
});

it('allows Admin and Super Admin to assign a separate campaign while preserving personal attribution', function () {
    $admin = referralAdminUser('admin', 'campaign-assignment-admin@example.test');
    $superAdmin = referralAdminUser('super_admin', 'campaign-assignment-super@example.test');
    $member = referralAdminUser('member', 'campaign-assignment-guide@example.test');
    $student = referralAdminUser('student', 'campaign-assignment-student@example.test');
    $campaignOwner = referralAdminUser('student', 'campaign-assignment-owner@example.test');
    $campaign = PromotionalCampaign::query()->create(['owner_user_id' => $campaignOwner->id, 'name' => 'Assigned campaign', 'category' => 'other', 'source' => 'events', 'referral_code' => 'ASSIGNCAMPAIGN123']);
    PersonalReferralAttribution::query()->create(['referrer_user_id' => $member->id, 'student_id' => $student->id, 'referral_code' => $member->referral_code, 'registered_at' => now()]);
    PromotionalAttribution::query()->create(['student_id' => $student->id, 'campaign_id' => $campaign->id, 'promotion_user_id' => $campaignOwner->id,
        'campaign_category' => $campaign->category, 'campaign_source' => $campaign->source, 'referral_code' => $campaign->referral_code, 'registered_at' => now()]);

    $this->actingAs($admin)->putJson("/api/admin/students/{$student->id}/referral-campaign", ['campaign_id' => $campaign->id])->assertOk();
    $this->putJson("/api/admin/students/{$student->id}/referrer", ['referrer_id' => $superAdmin->id])->assertOk();
    expect($student->fresh()->student_referral_campaign_id)->toBe($campaign->id)
        ->and($student->fresh()->referred_by_member_id)->toBe($superAdmin->id)
        ->and(PersonalReferralAttribution::query()->where('student_id', $student->id)->value('referrer_user_id'))->toBe($member->id)
        ->and(PromotionalAttribution::query()->where('student_id', $student->id)->value('campaign_id'))->toBe($campaign->id);

    $this->actingAs($admin)->getJson('/api/admin/referrers')->assertOk()->assertJsonFragment(['role' => 'super_admin', 'email' => $superAdmin->email]);
    $this->actingAs($member)->putJson("/api/admin/students/{$student->id}/referral-campaign", ['campaign_id' => null])->assertForbidden();
    $this->actingAs($member)->putJson("/api/admin/students/{$student->id}/referrer", ['referrer_id' => $superAdmin->id])->assertForbidden();
    $this->actingAs($superAdmin)->putJson("/api/admin/students/{$student->id}/referral-campaign", ['campaign_id' => null])->assertOk();
    expect($student->fresh()->student_referral_campaign_id)->toBeNull()
        ->and(PromotionalAttribution::query()->where('student_id', $student->id)->count())->toBe(1);
});

it('updates bulk student referrals atomically and preserves student history', function () {
    $admin = referralAdminUser('super_admin', 'referral-bulk-admin@example.test');
    $member = referralAdminUser('member', 'referral-bulk-member@example.test');
    $students = collect([1, 2])->map(fn ($n) => referralAdminUser('student', "referral-bulk-{$n}@example.test"));
    $category = Category::create(['name' => 'Referral history category', 'sort_order' => 1, 'is_active' => true]);
    foreach ($students as $student) StudentCategoryProgress::create(['student_id' => $student->id, 'category_id' => $category->id, 'started_at' => now()]);

    $this->actingAs($admin)->putJson('/api/admin/students/referrers/bulk', ['student_ids' => $students->pluck('id')->all(), 'referrer_id' => $member->id])->assertOk()->assertJsonPath('changed_count', 2);
    expect($students->every(fn ($student) => $student->fresh()->referred_by_member_id === $member->id))->toBeTrue()
        ->and(DB::table('student_category_progress')->whereIn('student_id', $students->pluck('id'))->count())->toBe(2)
        ->and(DB::table('administrative_audits')->where('action', 'student.referrer.changed')->count())->toBe(2);
});

it('limits member referral reports to their current invitees and rejects other guide filters', function () {
    $own = referralAdminUser('member', 'own-guide@example.test');
    $other = referralAdminUser('admin', 'other-guide@example.test');
    $mine = referralAdminUser('student', 'own-student@example.test');
    $theirs = referralAdminUser('student', 'other-student@example.test');
    $mine->forceFill(['referred_by_member_id' => $own->id])->save();
    $theirs->forceFill(['referred_by_member_id' => $other->id])->save();

    $this->actingAs($own)->getJson('/api/member/referral-report')->assertOk()->assertJsonPath('summary.total_students', 1)->assertJsonFragment(['email' => $mine->email])->assertJsonMissing(['email' => $theirs->email]);
    $this->getJson('/api/member/referral-report?referrer_id='.$other->id)->assertForbidden();
    $this->putJson('/api/admin/students/'.$mine->id.'/referrer', ['referrer_id' => $other->id])->assertForbidden();
});

it('resets eligible account passwords from configuration and requires a change before any portal API', function () {
    config(['bulk_users.default_password' => 'ConfiguredTempPass123!']);
    $admin = referralAdminUser('super_admin', 'reset-actor@example.test');
    $account = referralAdminUser('member', 'reset-member@example.test');
    $this->actingAs($admin)->postJson("/api/admin/accounts/{$account->id}/password/reset")->assertOk();
    expect(Hash::check('ConfiguredTempPass123!', $account->fresh()->password))->toBeTrue()
        ->and($account->fresh()->must_change_password)->toBeTrue()
        ->and(DB::table('administrative_audits')->where('action', 'account.password.reset')->count())->toBe(1);
    $this->actingAs($account->fresh())->getJson('/api/member/dashboard')->assertStatus(423);
});

it('does not accept a posted referral field without a link bound to the registration session', function () {
    $admin = referralAdminUser('admin', 'referral-spoof-admin@example.test');
    $response = $this->postJson('/register', ['name' => 'New student', 'email' => 'referral-spoof-student@example.test', 'password' => 'StrongPass123!', 'password_confirmation' => 'StrongPass123!', 'country' => 'Philippines', 'address' => 'Test Address', 'phone_country_code' => '+63', 'phone_number' => '9123456789', 'who_invited' => 'N/A', 'referral_code' => $admin->referral_code]);
    $response->assertCreated();
    expect(User::query()->where('email', 'referral-spoof-student@example.test')->value('referred_by_member_id'))->toBeNull();
});
