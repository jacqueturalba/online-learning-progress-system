<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rules\Password as PasswordRule;

class AuthController extends Controller
{
    public function register(Request $request)
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:120'], 'email' => ['required', 'email', 'max:255', 'unique:users'], 'password' => ['required', 'confirmed', PasswordRule::defaults()], 'country'=>['required','string','max:100'], 'address'=>['required','string','max:500'], 'phone_country_code'=>['required','regex:/^\+[1-9][0-9]{0,3}$/'], 'phone_number'=>['required','regex:/^[0-9 ()-]{4,24}$/'], 'who_invited'=>['required','string','max:191']]);
        $referrerId = $request->session()->pull('registration_referrer_id');
        $referrer = $referrerId ? User::query()->whereKey($referrerId)->whereIn('role', ['admin', 'member'])->first() : null;
        $user = User::create([...$data, 'role' => 'student']);
        if ($referrer) $user->forceFill(['referred_by_member_id' => $referrer->id])->save();
        Auth::login($user, true);
        $request->session()->regenerate();
        return response()->json(['user' => $user->only('id', 'name', 'email', 'role')], 201);
    }

    public function login(Request $request)
    {
        $data = $request->validate(['email' => ['required', 'string', 'max:255'], 'password' => ['required', 'string']]);
        $identifier = trim($data['email']);
        $candidate = filter_var($identifier, FILTER_VALIDATE_EMAIL)
            ? User::query()->where('email', $identifier)->first()
            : User::query()->where('serial_no', $identifier)->whereIn('role', ['admin', 'member'])->whereNotNull('serial_no')->first();
        if ($candidate?->role === 'student' && ! $candidate->is_active) {
            return response()->json(['message' => 'The provided credentials are incorrect.'], 422);
        }
        if (! $candidate || ! Auth::attempt(['email' => $candidate->email, 'password' => $data['password']], $request->boolean('remember'))) {
            return response()->json(['message' => 'The provided credentials are incorrect.'], 422);
        }
        $request->session()->regenerate();
        return response()->json(['user' => $request->user()->only('id', 'name', 'email', 'role')]);
    }

    public function logout(Request $request)
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();
        return response()->json(['message' => 'Signed out.']);
    }

    public function me(Request $request) { return response()->json(['user' => $request->user()->only('id', 'name', 'email', 'role', 'country', 'address', 'phone_country_code', 'phone_number', 'must_change_password')]); }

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
