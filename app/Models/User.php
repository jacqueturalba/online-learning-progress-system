<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Str;
use LogicException;

class User extends Authenticatable
{
    use HasFactory, Notifiable;
    protected $fillable = ['name', 'email', 'password', 'role', 'pace_group', 'is_active', 'country', 'address', 'phone_country_code', 'phone_number', 'who_invited'];
    protected $hidden = ['password', 'remember_token', 'pseudocode', 'pace_group', 'is_active'];
    protected function casts(): array { return ['email_verified_at' => 'datetime', 'password' => 'hashed', 'is_active' => 'boolean', 'must_change_password' => 'boolean']; }
    public function lessonProgress() { return $this->hasMany(StudentLessonProgress::class, 'student_id'); }
    public function categoryProgress() { return $this->hasMany(StudentCategoryProgress::class, 'student_id'); }
    public function zoomAssignment() { return $this->hasOne(StudentZoomAssignment::class, 'student_id')->whereNull('zoom_session_id'); }
    public function zoomAssignments() { return $this->hasMany(StudentZoomAssignment::class, 'student_id'); }
    public function zoomBatchMemberships() { return $this->hasMany(ZoomBatchMembership::class, 'student_id'); }
    public function zoomAttendanceRecords() { return $this->hasMany(ZoomAttendanceRecord::class, 'student_id'); }
    public function realizations() { return $this->hasMany(StudentRealization::class, 'student_id'); }
    public function paceGroup() { return $this->belongsTo(PaceGroup::class, 'pace_group', 'code'); }
    public function enrollmentForms() { return $this->hasMany(StudentEnrollmentForm::class, 'student_id'); }
    public function invitedStudents() { return $this->hasMany(self::class, 'referred_by_member_id')->where('role', 'student'); }
    public function referredByMember() { return $this->belongsTo(self::class, 'referred_by_member_id'); }

    protected static function booted(): void
    {
        static::creating(function (User $user): void {
            $user->applyRoleIdentifiers();
            if ($user->role === 'student') {
                do {
                    $user->pseudocode = 'STU-'.Str::upper(Str::random(10));
                } while (static::where('pseudocode', $user->pseudocode)->exists());
            }
        });

        static::updating(function (User $user): void {
            if ($user->isDirty('pseudocode')) {
                throw new LogicException('A student pseudocode is permanent and cannot be changed.');
            }
            if ($user->isDirty('role')) $user->applyRoleIdentifiers();
            if ($user->isDirty('password') || $user->isDirty('role')
                || ($user->isDirty('is_active') && ! $user->is_active)) {
                $user->setRememberToken(Str::random(60));
            }
        });
    }

    private function applyRoleIdentifiers(): void
    {
        if (in_array($this->role, ['admin', 'member'], true)) {
            $prefix = $this->role === 'member' ? 'MEM' : 'ADM';
            if (blank($this->serial_no)) {
                do { $serial = $prefix.'-'.Str::upper(Str::random(10)); }
                while (static::query()->where('serial_no', $serial)->exists());
                $this->serial_no = $serial;
            }
        } else {
            $this->serial_no = null;
        }

        if (in_array($this->role, ['admin', 'member'], true)) {
            if (blank($this->referral_code)) {
                do { $code = Str::upper(Str::random(20)); }
                while (static::query()->where('referral_code', $code)->exists());
                $this->referral_code = $code;
            }
        } else {
            $this->referral_code = null;
            $this->referred_by_member_id = null;
        }
    }
}
