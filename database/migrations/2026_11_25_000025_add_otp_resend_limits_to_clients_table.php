<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * High fixes (H11): OTP resend cooldown + hourly cap.
 *
 * Before this fix resendOtp() had no per-email cooldown (anyone
 * knowing a victim's email could flood their inbox and invalidate
 * their live code every request) and reset otp_attempts on every
 * resend (so the 5-attempt limit was per code, not per account).
 *   - otp_resent_at: last resend time - a new resend is refused
 *     within 60 seconds of it (429);
 *   - otp_resend_count + otp_resend_window_at: resends in the
 *     current hourly window (max 5 per hour, 429 after that).
 * otp_attempts is NOT touched by resend anymore: it resets only
 * on successful verification (see SiteAuthController::verifyOtp).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('clients', function (Blueprint $table) {
            $table->timestamp('otp_resent_at')->nullable()->after('otp_attempts');
            $table->unsignedInteger('otp_resend_count')->default(0)->after('otp_resent_at');
            $table->timestamp('otp_resend_window_at')->nullable()->after('otp_resend_count');
        });
    }

    public function down(): void
    {
        Schema::table('clients', function (Blueprint $table) {
            $table->dropColumn(['otp_resent_at', 'otp_resend_count', 'otp_resend_window_at']);
        });
    }
};
