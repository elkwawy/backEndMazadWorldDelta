<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 0 - OTP fix.
 *
 * Adds `clients.otp_expires_at` (nullable timestamp) and
 * `clients.otp_attempts` (integer, default 0). Existing rows get NULL
 * expiry and 0 attempts, which the verification code treats as
 * "no usable OTP" - existing unverified clients must use resend-otp
 * to get a fresh code. No existing data is rewritten.
 *
 * Risk: low. Additive nullable columns with defaults; no data loss.
 * Rollback drops both columns (down() below).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('clients', function (Blueprint $table) {
            $table->timestamp('otp_expires_at')->nullable()->after('otp');
            $table->integer('otp_attempts')->default(0)->after('otp_expires_at');
        });
    }

    public function down(): void
    {
        Schema::table('clients', function (Blueprint $table) {
            $table->dropColumn(['otp_expires_at', 'otp_attempts']);
        });
    }
};
