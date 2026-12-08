<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PromotionalCampaign extends Model
{
    public const CATEGORIES = ['organic', 'paid', 'other'];
    public const SOURCES = ['facebook', 'youtube', 'tiktok', 'website', 'personal_sharing', 'events', 'printed_materials', 'other'];

    protected $fillable = ['owner_user_id', 'name', 'category', 'source', 'referral_code', 'description', 'is_active'];
    protected function casts(): array { return ['is_active' => 'boolean']; }
    public function owner() { return $this->belongsTo(User::class, 'owner_user_id'); }
    public function attributions() { return $this->hasMany(PromotionalAttribution::class, 'campaign_id'); }
}
