<?php

namespace App\Http\Controllers;

use App\Models\PromotionalCampaign;
use App\Models\ReferralShortLink;
use App\Models\User;
use App\Services\ReferralShortLinkService;
use Illuminate\Http\RedirectResponse;

class ReferralShortLinkController extends Controller
{
    public function redirect(string $shortCode, ReferralShortLinkService $shortLinks): RedirectResponse
    {
        $link = ReferralShortLink::query()->where('short_code', $shortCode)->where('is_active', true)->firstOrFail();

        if ($link->referrer_user_id) {
            $owner = User::query()->whereKey($link->referrer_user_id)->whereIn('role', ['student', 'member', 'admin', 'super_admin'])
                ->whereNotNull('referral_code')->firstOrFail();
            $destination = $shortLinks->registrationUrl('ref', $owner->referral_code);
        } elseif ($link->promotional_campaign_id) {
            $campaign = PromotionalCampaign::query()->whereKey($link->promotional_campaign_id)->where('is_active', true)->firstOrFail();
            $destination = $shortLinks->registrationUrl('campaign', $campaign->referral_code);
        } else {
            abort(404);
        }

        $link->increment('click_count', 1, ['last_clicked_at' => now()]);

        return redirect()->to($destination);
    }
}
