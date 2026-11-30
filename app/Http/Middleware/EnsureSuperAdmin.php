<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Wave Final (super admin) - the owner-only gate.
 *
 * Must run AFTER the auth middleware (e.g. ['auth:api',
 * 'super_admin']), so $request->user() is the authenticated User.
 * Only a user whose role is 'super_admin' passes; staff admins
 * ('admin') and everyone else get a 403 JSON response. This is
 * the gate for user management (v1/users/*) and platform
 * settings (v1/settings/*): the two areas where a staff admin
 * could otherwise wreck the platform (deleting other admins,
 * changing the commission model).
 *
 * This is intentionally still a two-role model, not a permission
 * matrix: a fuller roles/permissions system stays deferred (see
 * the features proposal, A2). The 403 uses the Phase 3 envelope
 * ({success, message, data}), like every other API error -
 * Medium fixes (M11) verified all four middlewares return it
 * (the old {status: 'error'} shape is gone everywhere).
 */
class EnsureSuperAdmin
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user || ! method_exists($user, 'isSuperAdmin') || ! $user->isSuperAdmin()) {
            // Test fixes: same envelope as EnsureAdmin (see there).
            return response()->json([
                'success' => false,
                'message' => 'Forbidden. Super admin access required.',
                'data' => null,
            ], 403);
        }

        return $next($request);
    }
}
