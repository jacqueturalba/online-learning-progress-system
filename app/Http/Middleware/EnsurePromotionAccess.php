<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsurePromotionAccess
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        abort_unless($user && (in_array($user->role, ['admin', 'super_admin'], true) || $user->promotion_access), 403);
        if ($user->must_change_password) {
            if ($request->expectsJson()) return response()->json(['message' => 'Change your temporary password before continuing.', 'must_change_password' => true], 423);
            return redirect('/change-password');
        }
        return $next($request);
    }
}
