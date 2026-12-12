<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureUserHasRole
{
    public function handle(Request $request, Closure $next, string $role): Response
    {
        $actualRole = $request->user()?->role;
        $user = $request->user();
        $allowed = $role === 'admin' ? in_array($actualRole, ['admin', 'super_admin'], true)
            : ($role === 'student' ? ($actualRole === 'student' && (bool) $user?->is_learner) : $actualRole === $role);
        $active = $request->user()?->getRawOriginal('is_active');
        if ($role === 'student' && $user?->is_learner && $active !== null && ! (bool) $active) {
            $allowed = false;
        }
        abort_unless($allowed, 403);
        if ($request->user()->must_change_password && $request->path() !== 'api/profile/first-password') {
            if ($request->expectsJson()) return response()->json(['message' => 'Change your temporary password before continuing.', 'must_change_password' => true], 423);
            return redirect('/change-password');
        }
        return $next($request);
    }
}
