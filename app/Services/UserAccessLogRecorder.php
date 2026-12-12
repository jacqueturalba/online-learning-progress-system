<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Throwable;

class UserAccessLogRecorder
{
    public function record(string $eventType, Request $request, ?User $user = null, ?string $attemptedIdentifier = null): void
    {
        try {
            DB::table('user_access_logs')->insert([
                'user_id' => $eventType === 'failed_login' ? null : $user?->id,
                'user_name' => $eventType === 'failed_login' ? null : $user?->name,
                'user_role' => $eventType === 'failed_login' ? null : $user?->role,
                'user_email' => $eventType === 'failed_login' ? null : $user?->email,
                'user_serial_no' => $eventType === 'failed_login' ? null : $user?->serial_no,
                'attempted_identifier' => $eventType === 'failed_login' ? mb_substr(trim((string) $attemptedIdentifier), 0, 255) : null,
                'event_type' => $eventType,
                'ip_address' => filter_var($request->ip(), FILTER_VALIDATE_IP) ? $request->ip() : null,
                'user_agent' => mb_substr((string) $request->userAgent(), 0, 1000) ?: null,
                'occurred_at' => now(),
            ]);
        } catch (Throwable) {
            // Access logging must never change the outcome of authentication.
        }
    }
}
