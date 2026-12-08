<?php

use App\Models\User;
use App\Models\PersonalReferralAttribution;
use App\Models\PromotionalAttribution;
use App\Models\PromotionalCampaign;
use App\Models\Category;
use App\Models\Lesson;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

function referralFlowUser(string $role, string $email): User
{
    return User::create(['name' => ucfirst($role).' account', 'email' => $email, 'password' => 'StrongPass123!', 'role' => $role]);
}

function referralFlowPayload(string $email): array
{
    return ['name' => 'New Bible student', 'email' => $email, 'password' => 'StrongPass123!', 'password_confirmation' => 'StrongPass123!',
        'country' => 'Philippines', 'address' => 'Manila', 'phone_country_code' => '+63', 'phone_number' => '9123456789', 'who_invited' => 'A friend'];
}

it('attributes registration from Admin and Member invitation links and signs in the new Student', function () {
    foreach (['admin', 'member'] as $role) {
        $referrer = referralFlowUser($role, "{$role}-referrer@example.test");
        $email = "student-from-{$role}@example.test";

        $this->get('/register?ref='.rawurlencode($referrer->referral_code))->assertOk();
        $response = $this->postJson('/register', referralFlowPayload($email));

        $response->assertCreated()->assertJsonPath('user.role', 'student')->assertJsonPath('redirect', '/');
        $student = User::query()->where('email', $email)->firstOrFail();
        expect($student->referred_by_member_id)->toBe($referrer->id);
        $this->assertAuthenticatedAs($student);
        $this->postJson('/logout')->assertOk();
    }
});

it('attributes student link registrations and scopes referral records to the authenticated owner', function () {
    $referrer = referralFlowUser('student', 'student-referrer@example.test');
    $other = referralFlowUser('student', 'other-student-referrer@example.test');
    $this->get('/register?ref='.rawurlencode($referrer->referral_code))->assertOk();
    $this->postJson('/register', referralFlowPayload('student-referred-account@example.test'))->assertCreated();
    $invitee = User::query()->where('email', 'student-referred-account@example.test')->firstOrFail();
    expect($invitee->referred_by_member_id)->toBe($referrer->id)
        ->and(PersonalReferralAttribution::query()->where('student_id', $invitee->id)->value('referrer_user_id'))->toBe($referrer->id);

    $this->actingAs($referrer)->getJson('/api/referrals/mine')->assertOk()
        ->assertJsonPath('referral_url', url('/register?ref='.rawurlencode($referrer->referral_code)))
        ->assertJsonFragment(['name' => $invitee->name])->assertJsonMissing(['name' => $other->name]);
    $this->actingAs($other)->getJson('/api/referrals/mine')->assertOk()->assertJsonMissing(['name' => $invitee->name]);
    $this->actingAs($invitee)->getJson('/api/admin/dashboard')->assertForbidden();
    $this->getJson('/api/member/dashboard')->assertForbidden();
});

it('keeps personal referrals and campaign attribution independent in one registration session', function () {
    $studentReferrer = referralFlowUser('student', 'dual-attribution-referrer@example.test');
    $campaignOwner = referralFlowUser('student', 'dual-attribution-owner@example.test');
    $campaign = PromotionalCampaign::query()->create(['owner_user_id' => $campaignOwner->id, 'name' => 'Independent source', 'category' => 'other', 'source' => 'website', 'referral_code' => 'DUALATTRIBUTION123']);
    $this->get('/register?ref='.rawurlencode($studentReferrer->referral_code))->assertOk();
    $this->get('/register?campaign='.rawurlencode($campaign->referral_code))->assertOk();
    $this->postJson('/register', referralFlowPayload('dual-attribution-student@example.test'))->assertCreated();
    $student = User::query()->where('email', 'dual-attribution-student@example.test')->firstOrFail();

    expect($student->referred_by_member_id)->toBe($studentReferrer->id)
        ->and(PersonalReferralAttribution::query()->where('student_id', $student->id)->value('referrer_user_id'))->toBe($studentReferrer->id)
        ->and(PromotionalAttribution::query()->where('student_id', $student->id)->value('campaign_id'))->toBe($campaign->id);
});

it('recovers a repeated registration retry from the existing session without creating another account', function () {
    $member = referralFlowUser('member', 'retry-referrer@example.test');
    $this->get('/register?ref='.rawurlencode($member->referral_code))->assertOk();

    $first = $this->postJson('/register', referralFlowPayload('retry-student@example.test'))->assertCreated();
    $studentId = $first->json('user.id');
    $this->postJson('/register', referralFlowPayload('retry-student@example.test'))
        ->assertOk()->assertJsonPath('already_authenticated', true)->assertJsonPath('user.id', $studentId);

    expect(User::query()->where('email', 'retry-student@example.test')->count())->toBe(1)
        ->and(User::query()->where('email', 'retry-student@example.test')->value('referred_by_member_id'))->toBe($member->id);
});

it('does not authenticate a pre-existing account after an unauthenticated duplicate registration attempt', function () {
    $existing = referralFlowUser('student', 'already-registered@example.test');

    $this->postJson('/register', referralFlowPayload($existing->email))
        ->assertStatus(409)->assertJsonPath('recovery_url', '/login')->assertJsonPath('message', fn ($message) => str_contains($message, 'Sign in'));

    $this->assertGuest();
    expect(User::query()->where('email', $existing->email)->count())->toBe(1);
});

it('returns the correct dashboard destination for each account role on login', function () {
    $destinations = ['student' => '/', 'member' => '/member/dashboard', 'admin' => '/admin/dashboard', 'super_admin' => '/admin/dashboard'];
    foreach ($destinations as $role => $destination) {
        $account = referralFlowUser($role, "login-{$role}@example.test");
        $identifier = in_array($role, ['admin', 'member'], true) ? $account->serial_no : $account->email;

        $this->postJson('/login', ['email' => $identifier, 'password' => 'StrongPass123!'])
            ->assertOk()->assertJsonPath('user.role', $role)->assertJsonPath('redirect', $destination);
        $this->assertAuthenticatedAs($account);
        $this->postJson('/logout')->assertOk();
    }
});

it('continues to reject inactive Students during login', function () {
    $student = referralFlowUser('student', 'inactive-login@example.test');
    $student->forceFill(['is_active' => false])->save();

    $this->postJson('/login', ['email' => $student->email, 'password' => 'StrongPass123!'])
        ->assertUnprocessable()->assertJsonPath('message', 'The provided credentials are incorrect.');
    $this->assertGuest();
});

it('returns only the authenticated Admin or Member invitation link to each dashboard', function () {
    $admin = referralFlowUser('admin', 'dashboard-admin@example.test');
    $otherAdmin = referralFlowUser('admin', 'dashboard-other-admin@example.test');
    $member = referralFlowUser('member', 'dashboard-member@example.test');

    $this->actingAs($admin)->getJson('/api/admin/dashboard')->assertOk()
        ->assertJsonPath('referral.referral_url', url('/register?ref='.rawurlencode($admin->referral_code)))
        ->assertJsonMissing(['referral_url' => url('/register?ref='.rawurlencode($otherAdmin->referral_code))]);

    $superAdmin = referralFlowUser('super_admin', 'dashboard-super-admin@example.test');
    $this->actingAs($superAdmin)->getJson('/api/admin/dashboard')->assertOk()
        ->assertJsonPath('referral.referral_url', url('/register?ref='.rawurlencode($superAdmin->referral_code)));

    $this->actingAs($member)->getJson('/api/member/dashboard')->assertOk()
        ->assertJsonPath('member.referral_url', url('/register?ref='.rawurlencode($member->referral_code)));
});

it('loads student lesson access in batches instead of running one access query for each lesson', function () {
    $student = referralFlowUser('student', 'batch-access-student@example.test');
    $category = Category::create(['name' => 'Many lessons', 'sort_order' => 1, 'is_active' => true]);
    foreach (range(1, 30) as $number) Lesson::create(['category_id' => $category->id, 'title' => "Lesson {$number}", 'duration_seconds' => 100, 'sort_order' => $number, 'is_published' => true]);

    $individualAccessQueries = 0;
    DB::listen(function ($query) use (&$individualAccessQueries): void {
        if (str_contains(strtolower($query->sql), 'lessons as l') && str_contains(strtolower($query->sql), 'where "l"."id" =')) $individualAccessQueries++;
    });

    $response = $this->actingAs($student)->getJson('/api/learning')->assertOk();
    expect($response->json('categories.0.lessons.0.is_unlocked'))->toBeTrue()
        ->and($response->json('categories.0.lessons.1.is_unlocked'))->toBeFalse()
        ->and($individualAccessQueries)->toBe(0);
});
