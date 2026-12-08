<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PersonalReferralAttribution extends Model
{
    protected $fillable = ['referrer_user_id', 'student_id', 'referral_code', 'registered_at'];

    protected function casts(): array { return ['registered_at' => 'datetime']; }

    public function referrer() { return $this->belongsTo(User::class, 'referrer_user_id'); }
    public function student() { return $this->belongsTo(User::class, 'student_id'); }
}
