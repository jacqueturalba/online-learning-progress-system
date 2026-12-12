<?php

use App\Models\PromotionalCampaign;
use App\Models\PromotionalAttribution;
use App\Models\ReferralShortLink;
use App\Models\User;
use App\Services\ReferralShortLinkService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;

uses(RefreshDatabase::class);

function shortLinkFeatureUser(string $role, string $email, array $extra = []): User
{
    return User::create(['name' => ucfirst($role).' Referral Owner', 'email' => $email,
        'password' => Hash::make('StrongPass123!'), 'role' => $role] + $extra);
}

function shortLinkFeatureCode(string $url): string
{
    return (string) basename(parse_url($url, PHP_URL_PATH));
}

function shortLinkRegistrationPayload(string $email): array
{
    return ['name' => 'Short Link Invitee', 'email' => $email, 'password' => 'StrongPass123!', 'password_confirmation' => 'StrongPass123!',
        'country' => 'Philippines', 'address' => 'Manila', 'phone_country_code' => '+63', 'phone_number' => '9123456789', 'who_invited' => 'A friend'];
}

it('generates URL-safe unique codes and reuses the same persisted link for each owner', function () {
    $first = shortLinkFeatureUser('member', 'short-link-first@example.test');
    $second = shortLinkFeatureUser('admin', 'short-link-second@example.test');
    $service = app(ReferralShortLinkService::class);

    $firstUrl = $service->forUser($first);
    $reusedUrl = $service->forUser($first->fresh());
    $secondUrl = $service->forUser($second);

    expect($firstUrl)->toBe($reusedUrl)
        ->and(shortLinkFeatureCode($firstUrl))->toMatch('/^[a-z0-9]{12}$/')
        ->and($secondUrl)->not->toBe($firstUrl)
        ->and(ReferralShortLink::query()->whereNotNull('referrer_user_id')->count())->toBe(2);
});

it('retries a generated code collision without replacing the existing short link', function () {
    $first = shortLinkFeatureUser('member', 'short-link-collision-first@example.test');
    $second = shortLinkFeatureUser('member', 'short-link-collision-second@example.test');
    $service = app(ReferralShortLinkService::class);
    $existingUrl = $service->forUser($first);
    $existingCode = shortLinkFeatureCode($existingUrl);
    $calls = 0;
    Illuminate\Support\Str::createRandomStringsUsing(function (int $length) use (&$calls, $existingCode): string {
        return $calls++ === 0 ? $existingCode : str_repeat('z', $length);
    });

    try {
        $newUrl = $service->forUser($second);
    } finally {
        Illuminate\Support\Str::createRandomStringsNormally();
    }

    expect($newUrl)->not->toBe($existingUrl)
        ->and(shortLinkFeatureCode($newUrl))->toBe(str_repeat('z', 12))
        ->and(ReferralShortLink::query()->where('short_code', $existingCode)->where('referrer_user_id', $first->id)->exists())->toBeTrue();
});

it('redirects publicly to the existing personal registration flow and preserves referral attribution', function () {
    $owner = shortLinkFeatureUser('member', 'short-link-attribution-owner@example.test');
    $other = shortLinkFeatureUser('member', 'short-link-tamper-owner@example.test');
    $url = app(ReferralShortLinkService::class)->forUser($owner);
    $code = shortLinkFeatureCode($url);

    $this->get('/r/'.$code.'?ref='.$other->referral_code.'&url=https%3A%2F%2Fevil.example')
        ->assertRedirect(app(ReferralShortLinkService::class)->registrationUrl('ref', $owner->referral_code));
    $this->get('/register?ref='.$owner->referral_code)->assertOk();
    $this->postJson('/register', shortLinkRegistrationPayload('short-link-attributed-student@example.test'))->assertCreated();

    $invitee = User::query()->where('email', 'short-link-attributed-student@example.test')->firstOrFail();
    expect($invitee->referred_by_member_id)->toBe($owner->id)
        ->and(ReferralShortLink::query()->where('short_code', $code)->value('click_count'))->toBe(1)
        ->and(ReferralShortLink::query()->where('short_code', $code)->value('last_clicked_at'))->not->toBeNull();
});

it('redirects campaign short links through existing campaign attribution and rejects inactive links', function () {
    $owner = shortLinkFeatureUser('admin', 'short-link-campaign-owner@example.test');
    $campaign = PromotionalCampaign::query()->create(['owner_user_id' => $owner->id, 'name' => 'Short link campaign', 'category' => 'organic',
        'source' => 'facebook', 'referral_code' => 'SHORTLINKCAMPAIGN1']);
    $url = app(ReferralShortLinkService::class)->forCampaign($campaign);
    $code = shortLinkFeatureCode($url);

    $this->get('/r/'.$code.'?campaign=ATTACKER')
        ->assertRedirect(app(ReferralShortLinkService::class)->registrationUrl('campaign', $campaign->referral_code));
    $this->get('/register?campaign='.$campaign->referral_code)->assertOk();
    $this->postJson('/register', shortLinkRegistrationPayload('short-link-campaign-student@example.test'))->assertCreated();
    $invitee = User::query()->where('email', 'short-link-campaign-student@example.test')->firstOrFail();
    expect(PromotionalAttribution::query()->where('student_id', $invitee->id)->value('campaign_id'))->toBe($campaign->id);

    $campaign->forceFill(['is_active' => false])->save();
    $this->get('/r/'.$code)->assertNotFound();
});

it('rejects unknown and deactivated short codes and scopes personal link generation to the signed-in owner', function () {
    $owner = shortLinkFeatureUser('student', 'short-link-private-owner@example.test');
    $other = shortLinkFeatureUser('student', 'short-link-private-other@example.test');
    $ownerUrl = app(ReferralShortLinkService::class)->forUser($owner);
    $link = ReferralShortLink::query()->where('referrer_user_id', $owner->id)->firstOrFail();

    $this->get('/r/unknowncode12')->assertNotFound();
    $link->forceFill(['is_active' => false])->save();
    $this->get('/r/'.$link->short_code)->assertNotFound();
    $this->getJson('/api/referrals/mine')->assertUnauthorized();

    $this->actingAs($other)->getJson('/api/referrals/mine')->assertOk()
        ->assertJsonPath('short_url', app(ReferralShortLinkService::class)->forUser($other))
        ->assertJsonMissing(['short_url' => $ownerUrl]);
});

it('provides a persistent short link with campaign records returned by the authorized promotion workspace', function () {
    $owner = shortLinkFeatureUser('member', 'short-link-promotion-owner@example.test', ['promotion_access' => true]);
    $campaign = PromotionalCampaign::query()->create(['owner_user_id' => $owner->id, 'name' => 'Owned short campaign', 'category' => 'other',
        'source' => 'website', 'referral_code' => 'SHORTLINKPROMO0001']);

    $response = $this->actingAs($owner)->getJson('/api/promotion/campaigns')->assertOk();
    $shortUrl = $response->json('campaigns.data.0.short_url');
    expect($shortUrl)->toStartWith(rtrim(config('referrals.short_link_base_url'), '/').'/r/')
        ->and($response->json('campaigns.data.0.referral_url'))->toBe(url('/register?campaign='.$campaign->referral_code));
    $this->get('/r/'.shortLinkFeatureCode($shortUrl))->assertRedirect(app(ReferralShortLinkService::class)->registrationUrl('campaign', $campaign->referral_code));
});
