<?php

namespace App\Services;

use App\Models\PromotionalCampaign;
use App\Models\ReferralShortLink;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Str;
use RuntimeException;

class ReferralShortLinkService
{
    public function forUser(User $user): string
    {
        abort_unless(in_array($user->role, ['student', 'member', 'admin', 'super_admin'], true) && filled($user->referral_code), 404);

        return $this->url($this->getOrCreate('referrer_user_id', (int) $user->id));
    }

    public function forCampaign(PromotionalCampaign $campaign): string
    {
        return $this->url($this->getOrCreate('promotional_campaign_id', (int) $campaign->id));
    }

    private function getOrCreate(string $targetColumn, int $targetId): ReferralShortLink
    {
        $existing = ReferralShortLink::query()->where($targetColumn, $targetId)->first();
        if ($existing) return $existing;

        for ($attempt = 0; $attempt < 5; $attempt++) {
            $code = Str::lower(Str::random(12));
            try {
                return ReferralShortLink::query()->create([
                    'short_code' => $code,
                    $targetColumn => $targetId,
                ]);
            } catch (QueryException $exception) {
                $existing = ReferralShortLink::query()->where($targetColumn, $targetId)->first();
                if ($existing) return $existing;

                // A code collision is safe to retry; unrelated database errors should surface.
                $codeCollision = ReferralShortLink::query()->where('short_code', $code)->exists();
                if (! $codeCollision) throw $exception;
            }
        }

        throw new RuntimeException('A unique referral short link could not be generated.');
    }

    private function url(ReferralShortLink $link): string
    {
        return $this->origin().'/r/'.$link->short_code;
    }

    public function registrationUrl(string $parameter, string $value): string
    {
        abort_unless(in_array($parameter, ['ref', 'campaign'], true), 404);

        return $this->origin().'/register?'.http_build_query([$parameter => $value], '', '&', PHP_QUERY_RFC3986);
    }

    private function origin(): string
    {
        $configuredUrl = (string) config('referrals.short_link_base_url');
        $host = parse_url($configuredUrl, PHP_URL_HOST);
        abort_unless(is_string($host) && $host !== '', 500, 'APP_URL must include the application host.');
        $port = parse_url($configuredUrl, PHP_URL_PORT);
        $authority = str_contains($host, ':') ? '['.$host.']' : $host;
        if (is_int($port) && ! in_array($port, [80, 443], true)) $authority .= ':'.$port;

        return 'https://'.$authority;
    }
}
