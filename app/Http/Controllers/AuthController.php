<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Models\PersonalReferralAttribution;
use App\Services\UserAccessLogRecorder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\DB;
use Illuminate\Database\QueryException;
use Illuminate\Validation\Rules\Password as PasswordRule;
use Throwable;

class AuthController extends Controller
{
    public function register(Request $request, UserAccessLogRecorder $accessLogs)
    {
        // A timed-out registration may be retried in the same authenticated session.
        // Return only the current session's user; never authenticate by submitted email.
        if (Auth::check()) {
            return response()->json($this->authenticatedPayload(Auth::user()) + ['already_authenticated' => true]);
        }

        $data = $request->validate(['name' => ['required', 'string', 'max:120'], 'email' => ['required', 'email', 'max:255'], 'password' => ['required', 'confirmed', PasswordRule::defaults()], 'country'=>['required','string','max:100'], 'address'=>['required','string','max:500'], 'phone_country_code'=>['required','regex:/^\+[1-9][0-9]{0,3}$/'], 'phone_number'=>['required','regex:/^[0-9 ()-]{4,24}$/'], 'who_invited'=>['required','string','max:191']]);
        if (User::query()->where('email', $data['email'])->exists()) return $this->registrationConflict();

        try {
            $user = DB::transaction(function () use ($request, $data): User {
                $referrerId = $request->session()->get('registration_referrer_id');
                $referrer = $referrerId ? User::query()->whereKey($referrerId)->whereIn('role', ['student', 'member', 'admin', 'super_admin'])->first() : null;
                $user = User::create([...$data, 'role' => 'student']);
                if ($referrer) {
                    $user->forceFill(['referred_by_member_id' => $referrer->id])->save();
                    PersonalReferralAttribution::query()->firstOrCreate(['student_id' => $user->id], [
                        'referrer_user_id' => $referrer->id, 'referral_code' => (string) $referrer->referral_code, 'registered_at' => now(),
                    ]);
                }
                $campaignId = $request->session()->get('registration_campaign_id');
                $campaign = $campaignId ? \App\Models\PromotionalCampaign::query()->lockForUpdate()->whereKey($campaignId)->where('is_active', true)->first() : null;
                if ($campaign) \App\Models\PromotionalAttribution::query()->firstOrCreate(['student_id' => $user->id], [
                    'campaign_id' => $campaign->id, 'promotion_user_id' => $campaign->owner_user_id,
                    'campaign_category' => $campaign->category, 'campaign_source' => $campaign->source,
                    'referral_code' => $campaign->referral_code, 'registered_at' => now(),
                ]);
                return $user;
            });
        } catch (QueryException $exception) {
            // The database unique index remains authoritative for concurrent requests.
            if (User::query()->where('email', $data['email'])->exists()) return $this->registrationConflict();
            throw $exception;
        }

        $request->session()->forget(['registration_referrer_id', 'registration_referral_code']);
        $request->session()->forget('registration_campaign_id');
        Auth::login($user, true);
        $request->session()->regenerate();
        $this->recordAccess($accessLogs, 'login', $request, $user);
        return response()->json($this->authenticatedPayload($user), 201);
    }

    private function registrationConflict()
    {
        return response()->json([
            'message' => 'This email already has an account. Sign in or reset its password to continue; this request did not sign in to that account.',
            'recovery_url' => '/login',
        ], 409);
    }

    private function authenticatedPayload(User $user): array
    {
        $dashboard = match ($user->role) {
            'student' => '/',
            'member' => '/member/dashboard',
            'admin', 'super_admin' => '/admin/dashboard',
            default => '/login',
        };
        return ['user' => $user->only('id', 'name', 'email', 'role', 'is_learner', 'promotion_access', 'must_change_password'), 'redirect' => $dashboard];
    }

    public function login(Request $request, UserAccessLogRecorder $accessLogs)
    {
        $data = $request->validate(['email' => ['required', 'string', 'max:255'], 'password' => ['required', 'string']]);
        $identifier = trim($data['email']);
        if (filter_var($identifier, FILTER_VALIDATE_EMAIL)) {
            $credentials = [
                'email' => $identifier,
                'password' => $data['password'],
                fn ($query) => $query->where(fn ($accounts) => $accounts->whereIn('role', ['admin', 'super_admin', 'member'])
                    ->orWhere(fn ($student) => $student->where('is_learner', true)->where('is_active', true))),
            ];
        } else {
            $credentials = ['serial_no' => $identifier, 'role' => ['admin', 'member'], 'password' => $data['password']];
        }
        if (! Auth::attempt($credentials, $request->boolean('remember'))) {
            $this->recordAccess($accessLogs, 'failed_login', $request, null, $identifier);
            return response()->json(['message' => 'The provided credentials are incorrect.'], 422);
        }
        $request->session()->regenerate();
        $this->recordAccess($accessLogs, 'login', $request, $request->user());
        return response()->json($this->authenticatedPayload($request->user()));
    }

    public function logout(Request $request, UserAccessLogRecorder $accessLogs)
    {
        $this->recordAccess($accessLogs, 'logout', $request, $request->user());
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();
        return response()->json(['message' => 'Signed out.']);
    }

    public function me(Request $request) { return response()->json(['user' => $request->user()->only('id', 'name', 'email', 'role', 'is_learner', 'promotion_access', 'country', 'address', 'phone_country_code', 'phone_number', 'must_change_password')]); }

    private function recordAccess(UserAccessLogRecorder $accessLogs, string $event, Request $request, ?User $user = null, ?string $identifier = null): void
    {
        try { $accessLogs->record($event, $request, $user, $identifier); } catch (Throwable) { /* Logging must not interrupt authentication. */ }
    }

    public function updatePassword(Request $request)
    {
        $data = $request->validate([
            'current_password' => ['required', 'string', 'current_password:web'],
            'password' => ['required', 'confirmed', 'different:current_password', PasswordRule::defaults()],
        ], [
            'current_password.current_password' => 'The current password is incorrect.',
            'password.different' => 'Choose a new password that differs from your current password.',
        ]);

        $request->user()->forceFill(['password' => $data['password']])->save();

        return response()->json(['message' => 'Your password has been changed.']);
    }

    public function updateRequiredPassword(Request $request)
    {
        abort_unless($request->user()->must_change_password, 409, 'A first-login password change is not pending.');
        $data = $request->validate([
            'current_password' => ['required', 'string', 'current_password:web'],
            'password' => ['required', 'confirmed', 'different:current_password', PasswordRule::defaults()],
        ]);
        DB::transaction(function () use ($request, $data): void {
            $request->user()->forceFill(['password' => $data['password'], 'must_change_password' => false])->save();
        });
        return response()->json(['message' => 'Your password has been changed. You can continue to your portal.']);
    }

    public function updateContact(Request $request)
    {
        $data = $request->validate(['country'=>['required','string','max:100'], 'address'=>['required','string','max:500'], 'phone_country_code'=>['required','regex:/^\+[1-9][0-9]{0,3}$/'], 'phone_number'=>['required','regex:/^[0-9 ()-]{4,24}$/']]);
        $request->user()->update($data);
        return response()->json(['message'=>'Contact information updated.']);
    }

    public function forgotPassword(Request $request)
    {
        $request->validate(['email' => ['required', 'email']]);
        Password::sendResetLink($request->only('email'));
        return response()->json(['message' => 'If an account matches that email, a reset link will be sent.']);
    }

    public function resetPassword(Request $request)
    {
        $data = $request->validate(['token' => ['required'], 'email' => ['required', 'email'], 'password' => ['required', 'confirmed', PasswordRule::defaults()]]);
        $status = Password::reset($data, function (User $user, string $password) {
            $user->forceFill(['password' => $password])->save();
            $user->setRememberToken(\Illuminate\Support\Str::random(60));
            $user->save();
        });
        return response()->json(['message' => __($status)], $status === Password::PASSWORD_RESET ? 200 : 422);
    }
}
