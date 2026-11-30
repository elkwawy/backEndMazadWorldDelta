<?php

namespace App\Http\Controllers;

use App\Models\Client;
use App\Models\Seller;
use App\Models\User;
use App\Traits\HttpResponses;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Password;

/**
 * Medium fixes (M28): standard password reset (forgot-password /
 * reset-password) via Laravel's Password broker, for all three
 * actor types - admins (users broker), clients (clients broker)
 * and sellers (sellers broker). Each broker has its own token
 * table (see migration 000026 and config/auth.php), so a token
 * issued for one actor type can never validate for another.
 *
 * Security rules, same for all three actors:
 *   - forgot-password ALWAYS answers 200 with the same generic
 *     message, whether the email exists or not (no account
 *     enumeration - the same rule as resend-otp, M18);
 *   - the reset link lives 60 minutes (broker 'expire') and at
 *     most one token per email per 60 seconds (broker
 *     'throttle');
 *   - the reset URL points at the frontend (FRONTEND_URL, see
 *     AppServiceProvider::boot) with token + email + actor type
 *     as query params - the default Laravel route('password.reset')
 *     does not exist in this API-only backend;
 *   - a successful reset revokes ALL of the account's Sanctum
 *     tokens (a stolen password must not leave live sessions
 *     behind) and the new password must be min 8, confirmed;
 *   - an unknown email, an expired token or a wrong token all
 *     answer the same way (400, generic message), never 404.
 *
 * The routes are throttled 5/min per IP (see routes/api.php).
 */
class PasswordResetController extends Controller
{
    use HttpResponses;

    // -- Admins (users broker) ------------------------------------

    public function forgotAdmin(Request $request)
    {
        return $this->forgot($request, 'users');
    }

    public function resetAdmin(Request $request)
    {
        return $this->reset($request, 'users');
    }

    // -- Clients (clients broker) ---------------------------------

    public function forgotClient(Request $request)
    {
        return $this->forgot($request, 'clients');
    }

    public function resetClient(Request $request)
    {
        return $this->reset($request, 'clients');
    }

    // -- Sellers (sellers broker) ---------------------------------

    public function forgotSeller(Request $request)
    {
        return $this->forgot($request, 'sellers');
    }

    public function resetSeller(Request $request)
    {
        return $this->reset($request, 'sellers');
    }

    // -- Shared flow ----------------------------------------------

    private function forgot(Request $request, string $broker)
    {
        $request->validate([
            'email' => 'required|email',
        ]);

        // Normalised lookup (M6): the token is stored under the
        // canonical email, so 'User@X.com' and 'user@x.com' share
        // one reset flow.
        $email = strtolower(trim($request->email));

        // Always 200 + generic message (see class docblock) - the
        // caller cannot tell whether the email exists.
        Password::broker($broker)->sendResetLink(['email' => $email]);

        return $this->success(
            null,
            'If an account exists for this email, a password reset link has been sent.'
        );
    }

    private function reset(Request $request, string $broker)
    {
        $request->validate([
            'token' => 'required|string',
            'email' => 'required|email',
            'password' => 'required|string|min:8|confirmed',
        ]);

        $email = strtolower(trim($request->email));

        $status = Password::broker($broker)->reset(
            [
                'email' => $email,
                'password' => $request->password,
                'password_confirmation' => $request->password_confirmation,
                'token' => $request->token,
            ],
            function ($user, $password) {
                // Low fixes (L9): passed plain - User, Client and
                // Seller ALL have the 'hashed' cast now, so the
                // model hashes it once. The old Hash::make() here
                // would still have worked (the cast leaves hashed
                // values alone), but the cast is the single
                // hashing point for every password write.
                $user->forceFill(['password' => $password])->save();

                // A reset revokes every live session (see class
                // docblock).
                if (method_exists($user, 'tokens')) {
                    $user->tokens()->delete();
                }
            }
        );

        if ($status === Password::PASSWORD_RESET) {
            return $this->success(null, 'Password reset successfully');
        }

        // Invalid / expired token (and the broker's throttle) all
        // answer the same generic 400 - never a 404, never a
        // distinction the caller could use to probe.
        return $this->error(null, 'Invalid or expired reset token', 400);
    }
}
