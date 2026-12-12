<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ReferralShortLink extends Model
{
    protected $fillable = ['short_code', 'referrer_user_id', 'promotional_campaign_id', 'is_active'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'last_clicked_at' => 'datetime'];
    }
}
