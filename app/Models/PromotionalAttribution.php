<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PromotionalAttribution extends Model
{
    protected $fillable = ['campaign_id', 'promotion_user_id', 'student_id', 'campaign_category', 'campaign_source', 'referral_code', 'registered_at'];
    protected function casts(): array { return ['registered_at' => 'datetime']; }
    public function campaign() { return $this->belongsTo(PromotionalCampaign::class, 'campaign_id'); }
    public function promotionUser() { return $this->belongsTo(User::class, 'promotion_user_id'); }
    public function student() { return $this->belongsTo(User::class, 'student_id'); }
}
