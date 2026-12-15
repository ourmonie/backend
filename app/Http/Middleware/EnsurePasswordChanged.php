<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * A member whose password was chosen for them by staff cannot go anywhere
 * until they replace it.
 *
 * The temporary credential arrived by email and may have been forwarded,
 * typed into a shared device, or read over a shoulder - so while it still
 * holds, the only things this account may do are read its own session, end
 * it, and set a password of its own. Everything else answers 403 with a code
 * the client turns into the change-password screen.
 *
 * The member app enforces the same rule in the route guard; this is the
 * server half, so a direct API call cannot walk around it.
 */
class EnsurePasswordChanged
{
    private const ALLOWED = [
        'api/v1/auth/me',
        'api/v1/auth/logout',
        'api/v1/auth/password',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user !== null && $user->must_change_password && ! in_array($request->path(), self::ALLOWED, true)) {
            return response()->json([
                'message' => 'Set a new password to finish signing in.',
                'code' => 'password_change_required',
                'must_change_password' => true,
            ], 403);
        }

        return $next($request);
    }
}
