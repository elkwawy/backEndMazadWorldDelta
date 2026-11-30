<?php

namespace App\Http\Controllers;

use App\Http\Resources\ClientResource;
use App\Traits\HttpResponses;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use App\Models\Client;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use App\Mail\SendOtpMail;
class SiteAuthController extends Controller
{
    use HttpResponses;


    public function getAllClients(Request $request)
    {
        return $this->successPaginated(
            Client::orderBy('created_at', 'desc')->paginate($this->perPage($request)),
            ClientResource::class,
            'Clients retrieved successfully'
        );
    }

    public function verifyOtp(Request $request)
    {
        $request->validate([
            'email' => 'required|email',
            // Medium fixes (M1): the OTP is stored HASHED now, so
            // the input is compared with Hash::check - it may arrive
            // as a JSON number or a string, hence no 'integer' rule
            // (casting to string below normalises both).
            'otp' => 'required',
        ]);

        // Medium fixes (M6): emails are compared normalised
        // (lowercase, trimmed) everywhere, so 'User@X.com' and
        // 'user@x.com' are the same account.
        $client = Client::where('email', strtolower(trim($request->email)))->first();

        if (!$client) {
            return $this->error(null, 'Invalid OTP', 400);
        }

        // Phase 0: at most 5 failed attempts per OTP, then the code is
        // unusable until a fresh one is requested via resend-otp.
        if ($client->otp_attempts >= 5) {
            return $this->error(null, 'Too many failed attempts. Please request a new code.', 429);
        }

        if (is_null($client->otp) || is_null($client->otp_expires_at) || $client->otp_expires_at->isPast()) {
            return $this->error(null, 'OTP has expired. Please request a new code.', 400);
        }

        // Medium fixes (M1): Hash::check against the stored hash.
        // A plaintext code stored before migration 000026 can never
        // match (the migration cleared those - see there).
        if (! Hash::check((string) $request->otp, (string) $client->otp)) {
            $client->increment('otp_attempts');

            return $this->error(null, 'Invalid OTP', 400);
        }

        $client->forceFill([
            // Low fixes (L9): otp / is_verified are internal-only
            // now (not $fillable), so this is forceFill() - the
            // old update() would have silently dropped them.
            'is_verified' => true,
            'otp' => null,
            'otp_expires_at' => null,
            'otp_attempts' => 0,
        ])->save();

        // Low fixes (L16): the token carries the client abilities
        // (see Client::TOKEN_ABILITIES) - enforced by the
        // `ability:` middleware on the /site write endpoints.
        $token = $client->createToken('site-token', Client::TOKEN_ABILITIES)->plainTextToken;

        return $this->success(['user' => $this->resourceArray(new ClientResource($client)), 'token' => $token], 'Account verified successfully', 200);
    }

    public function resendOtp(Request $request)
    {
        $request->validate([
            'email' => 'required|email',
        ]);

        // Medium fixes (M18): an unknown email answers the SAME 200
        // generic message as a real resend - the old 404 'Client not
        // found' let anyone probe whether an email is registered.
        // The cooldown / cap logic below only runs for a real,
        // unverified client; an unknown or verified email still
        // gets the generic 200 (a verified account has no code to
        // resend, and saying so would also leak its existence).
        $client = Client::where('email', strtolower(trim($request->email)))->first();

        if (! $client || $client->is_verified) {
            return $this->success(null, 'If an account exists for this email, a new verification code has been sent.', 200);
        }

        // High fixes (H11): resend used to have no per-email
        // cooldown (anyone knowing a victim's email could flood
        // their inbox and invalidate their live code on every
        // request) and reset otp_attempts on every resend (so the
        // 5-attempt limit was per code, not per account).
        //   - 60-second cooldown between resends (429 with the
        //     wait time);
        //   - at most 5 resends per hour per account (429 after
        //     that, the hourly window restarts the counter);
        //   - otp_attempts is NOT reset here anymore: it resets
        //     only on successful verification (verifyOtp) or when
        //     a fresh code is requested after expiry.
        $now = now();

        if ($client->otp_resend_window_at === null
            || $client->otp_resend_window_at->lte($now->copy()->subHour())
        ) {
            $client->otp_resend_count = 0;
            $client->otp_resend_window_at = $now;
        }

        if ($client->otp_resend_count >= 5) {
            return $this->error(null, 'Too many resend attempts. Please try again later.', 429);
        }

        if ($client->otp_resent_at !== null) {
            $secondsSinceLastResend = $client->otp_resent_at->diffInSeconds($now);

            if ($secondsSinceLastResend < 60) {
                return $this->error(
                    null,
                    'Please wait '.(60 - $secondsSinceLastResend).' seconds before requesting a new code.',
                    429
                );
            }
        }

        $otp = random_int(100000, 999999);

        try {
            DB::transaction(function () use ($client, $otp, $now) {
                // Low fixes (L9): otp / resend state are
                // internal-only now (not $fillable), so this is
                // forceFill() - the old update() would have
                // silently dropped them and the resend would
                // have "succeeded" without storing a code.
                $client->forceFill([
                    // Medium fixes (M1): stored hashed, never plaintext.
                    'otp' => Hash::make((string) $otp),
                    'otp_expires_at' => $now->copy()->addMinutes(10),
                    'otp_resent_at' => $now,
                    'otp_resend_count' => $client->otp_resend_count + 1,
                    'otp_resend_window_at' => $client->otp_resend_window_at ?? $now,
                ])->save();

                Mail::to($client->email)->send(new SendOtpMail($otp, $client->name));
            });
        } catch (\Exception $e) {
            return $this->error(null, 'Failed to send OTP email. Please try again later.', 500);
        }

        return $this->success(null, 'OTP sent to your email. Please verify your account.', 200);
    }

    public function register(Request $request)
    {
        // Medium fixes (M6): normalise the email BEFORE validation,
        // so the unique check and the stored value both see the
        // canonical form ('User@X.com' registers as 'user@x.com').
        $request->merge(['email' => strtolower(trim((string) $request->input('email')))]);

        $request->validate([
            'name' => 'required|string|max:255',
            'email' => 'required|string|email|max:255|unique:clients',
            // Medium fixes (M10): password minimum is 8 everywhere
            // now (was 6 here); 'confirmed' stays.
            'password' => 'required|string|min:8|confirmed',
        ]);

        // Phase 0: random_int (CSPRNG) instead of the weak generator; the
        // OTP expires after 10 minutes. Creation + mail send run in one
        // transaction so
        // a mail failure rolls the client back instead of leaving an
        // unverifiable account behind.
        $otp = random_int(100000, 999999);

        try {
            DB::transaction(function () use ($request, $otp) {
                // Low fixes (L9): the password is passed PLAIN -
                // the model's 'hashed' cast hashes it once (the
                // old Hash::make() here would still have worked,
                // the cast leaves hashed values alone, but the
                // cast is now the single hashing point).
                $client = Client::create([
                    'name' => $request->name,
                    'email' => $request->email,
                    'password' => $request->password,
                ]);

                // Low fixes (L9): otp / is_verified are
                // internal-only now (not $fillable) - create()
                // above would silently drop them, so they are
                // set with forceFill() in the same transaction.
                $client->forceFill([
                    // Medium fixes (M1): stored hashed, never plaintext.
                    'otp' => Hash::make((string) $otp),
                    'otp_expires_at' => now()->addMinutes(10),
                    'otp_attempts' => 0,
                    'is_verified' => false,
                ])->save();

                Mail::to($request->email)->send(new SendOtpMail($otp, $request->name));
            });
        } catch (\Exception $e) {
            return $this->error(null, 'Registration failed: could not send the verification email. Please try again later.', 500);
        }

        return $this->success(null, 'OTP sent to your email. Please verify your account.', 201);
    }

    public function login(Request $request)
    {
        $request->validate([
            'email' => 'required|email',
            'password' => 'required',
        ]);

        // Medium fixes (M6): normalised lookup (see verifyOtp).
        $client = Client::where('email', strtolower(trim($request->email)))->first();

        // Phase 2: check the password BEFORE is_verified, so the
        // verification state of an account is not leaked to someone who
        // does not know the password. Both failure cases share one message.
        if (!$client || !Hash::check($request->password, $client->password)) {
            return $this->error(null, 'Invalid credentials', 401);
        }

        if (!$client->is_verified) {
            return $this->error(null, 'Please verify your account first', 403);
        }

        // Low fixes (L16): the token carries the client abilities
        // (see Client::TOKEN_ABILITIES).
        $token = $client->createToken('site-token', Client::TOKEN_ABILITIES)->plainTextToken;

        return $this->success(['user' => $this->resourceArray(new ClientResource($client)), 'token' => $token], 'Login successful', 200);
    }

    /**
     * Medium fixes (M17): logout deletes the CURRENT token only -
     * the old code deleted ALL of the client's tokens, logging
     * them out of every device at once. Use logoutAll() below for
     * the "log out everywhere" case. The null-safe call also
     * covers SPA cookie auth, where there is no current access
     * token to delete.
     */
    public function logout(Request $request)
    {
        $request->user()?->currentAccessToken()?->delete();

        return $this->success(null, 'Logged out successfully');
    }

    /**
     * Medium fixes (M17): explicit "log out everywhere" - deletes
     * ALL of the client's tokens. Separate from logout() on
     * purpose, so a normal logout never surprises the user by
     * killing their other sessions.
     */
    public function logoutAll(Request $request)
    {
        $request->user()?->tokens()->delete();

        return $this->success(null, 'Logged out from all devices successfully');
    }
}
