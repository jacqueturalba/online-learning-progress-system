<?php

use App\Models\PromotionalAttribution;
use App\Models\PromotionalCampaign;
use App\Models\StudentLessonProgress;
use App\Models\User;
use App\Models\Category;
use App\Models\Lesson;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;

uses(RefreshDatabase::class);

function promotionalTestUser(string $name, string $email, string $role = 'student', bool $promotionAccess = false): User
{
    return User::create(['name' => $name, 'email' => $email, 'password' => Hash::make('StrongPass123!'), 'role' => $role, 'promotion_access' => $promotionAccess]);
}

it('lets authorized accounts create multiple private campaign links', function () {
    $admin = promotionalTestUser('Campaign Admin', 'campaign-admin@example.test', 'admin');
    $promoter = promotionalTestUser('Campaign Owner', 'campaign-owner@example.test');
    $other = promotionalTestUser('Other Owner', 'campaign-other@example.test', 'student', true);

    $this->actingAs($admin)->patchJson("/api/admin/accounts/{$promoter->id}/promotion-access", ['promotion_access' => true])
        ->assertOk()->assertJsonPath('promotion_access', true);
    $promoter->refresh();

    $this->actingAs($promoter)->postJson('/api/promotion/campaigns', ['name' => 'Organic Facebook', 'category' => 'organic', 'source' => 'facebook'])
        ->assertCreated()->assertJsonPath('campaign.category', 'organic')->assertJsonPath('campaign.source', 'facebook');
    $first = PromotionalCampaign::query()->where('owner_user_id', $promoter->id)->firstOrFail();
    $this->postJson('/api/promotion/campaigns', ['name' => 'Paid YouTube', 'category' => 'paid', 'source' => 'youtube'])->assertCreated();
    $second = PromotionalCampaign::query()->where('owner_user_id', $promoter->id)->orderBy('id')->skip(1)->firstOrFail();
    expect($first->referral_code)->not->toBe($second->referral_code);

    $this->actingAs($other)->getJson('/api/promotion/campaigns')->assertOk()->assertJsonPath('campaigns.total', 0);
    $this->getJson("/api/promotion/campaigns/{$first->id}/registrations")->assertNotFound();
    $this->actingAs($admin)->getJson('/api/promotion/campaigns')->assertOk()->assertJsonPath('campaigns.total', 2);
});

it('attributes registrations to the first active campaign and retains attribution after deactivation', function () {
    $promoter = promotionalTestUser('Attribution Owner', 'attribution-owner@example.test', 'student', true);
    $campaign = PromotionalCampaign::query()->create(['owner_user_id' => $promoter->id, 'name' => 'Event Campaign', 'category' => 'other', 'source' => 'events', 'referral_code' => 'CAMPAIGNCODE123456']);
    $otherCampaign = PromotionalCampaign::query()->create(['owner_user_id' => $promoter->id, 'name' => 'Later Campaign', 'category' => 'paid', 'source' => 'facebook', 'referral_code' => 'LATER_CAMPAIGN12345']);

    $this->get('/register?campaign='.$campaign->referral_code)->assertOk();
    $this->get('/register?campaign='.$otherCampaign->referral_code)->assertOk();
    auth()->logout();
    $this->postJson('/register', [
        'name' => 'Attributed Student', 'email' => 'attributed-student@example.test', 'password' => 'StrongPass123!', 'password_confirmation' => 'StrongPass123!',
        'country' => 'Philippines', 'address' => 'Test address', 'phone_country_code' => '+63', 'phone_number' => '9123456789', 'who_invited' => 'A friend',
    ])->assertCreated();

    $student = User::query()->where('email', 'attributed-student@example.test')->firstOrFail();
    expect(PromotionalAttribution::query()->where('student_id', $student->id)->value('campaign_id'))->toBe($campaign->id);
    $this->actingAs($promoter)->patchJson("/api/promotion/campaigns/{$campaign->id}/status", ['is_active' => false])->assertOk();
    expect(PromotionalAttribution::query()->where('student_id', $student->id)->count())->toBe(1);
    auth()->logout();
    $this->get('/register?campaign='.$campaign->referral_code)->assertOk();
    $this->postJson('/register', [
        'name' => 'Unattributed Student', 'email' => 'unattributed-student@example.test', 'password' => 'StrongPass123!', 'password_confirmation' => 'StrongPass123!',
        'country' => 'Philippines', 'address' => 'Test address', 'phone_country_code' => '+63', 'phone_number' => '9123456789', 'who_invited' => 'A friend',
    ])->assertCreated();
    $unattributed = User::query()->where('email', 'unattributed-student@example.test')->firstOrFail();
    expect(PromotionalAttribution::query()->where('student_id', $unattributed->id)->exists())->toBeFalse()
        ->and(PromotionalAttribution::query()->where('campaign_id', $campaign->id)->count())->toBe(1);
});

it('keeps learning and existing referrer records when changing an account role', function () {
    $admin = promotionalTestUser('Role Admin', 'role-admin@example.test', 'admin');
    $member = promotionalTestUser('Existing Guide', 'role-member@example.test', 'member');
    $student = promotionalTestUser('Promoted Student', 'role-student@example.test');
    $student->forceFill(['referred_by_member_id' => $member->id])->save();
    $category = Category::create(['name' => 'Role preservation category', 'sort_order' => 1, 'is_active' => true]);
    $lesson = Lesson::create(['category_id' => $category->id, 'title' => 'Earlier lesson', 'sort_order' => 1, 'is_published' => true]);
    StudentLessonProgress::create(['student_id' => $student->id, 'lesson_id' => $lesson->id, 'is_completed' => true, 'completed_at' => now()]);

    $this->actingAs($admin)->patchJson("/api/admin/accounts/{$student->id}/role", ['role' => 'member'])->assertOk();
    expect($student->fresh()->role)->toBe('member')
        ->and($student->fresh()->referred_by_member_id)->toBe($member->id)
        ->and(StudentLessonProgress::query()->where('student_id', $student->id)->where('lesson_id', $lesson->id)->value('is_completed'))->toBeTrue();
});
