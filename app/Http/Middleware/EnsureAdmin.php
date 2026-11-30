<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Phase 0 minimal role gate.
 *
 * Must run AFTER the auth middleware (e.g. ['auth:api', 'admin']), so
 * $request->user() is the authenticated admin User. Any authenticated
 * user whose `role` is not 'admin' gets a 403 JSON response.
 *
 * This is intentionally minimal: a single `role` column on users, no
 * permission system. A fuller roles/permissions model is Phase 3 work.
 */
class EnsureAdmin
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user || ! method_exists($user, 'isAdmin') || ! $user->isAdmin()) {
            // Test fixes: the 403 uses the Phase 3 envelope like every
            // other API error ({success, message, data}), not the old
            // {status: 'error'} shape - AdminGateTest asserts
            // `success` is false on this response.
            return response()->json([
                'success' => false,
                'message' => 'Forbidden. Admin access required.',
                'data' => null,
            ], 403);
        }

        return $next($request);
    }
}
