<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Medium fixes (M1 + M28).
 *
 * M1 - OTP hashed at rest: `clients.otp` becomes a string column
 * (it holds a bcrypt hash from now on, see SiteAuthController).
 * Any OTP stored before this migration is a plaintext 6-digit
 * code, not a hash, so it could never verify after the code
 * change: it is cleared here (with its expiry and attempt count)
 * so the client gets the clear "OTP has expired, request a new
 * code" message instead of a confusing "Invalid OTP". OTPs live
 * 10 minutes, so at most one code per unverified client is lost.
 *
 * M28 - password-reset token tables (one per actor type, so a
 * reset token can never validate for the wrong actor): the stock
 * `password_reset_tokens` for admins (users broker) plus
 * `client_password_reset_tokens` and
 * `seller_password_reset_tokens` for the new clients / sellers
 * brokers (see config/auth.php and PasswordResetController).
 * Shape is Laravel's default: email primary key, hashed token,
 * created_at. The broker expiry is 60 minutes (config).
 *
 * Risk: low. Three brand-new tables; the otp column type change
 * is data-preserving except for the deliberate clearing above.
 * Rollback drops the three tables and restores the integer otp
 * column (any hashed OTPs stored meanwhile are lost, which is
 * expected - they are single-use codes).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('password_reset_tokens', function (Blueprint $table) {
            $table->string('email')->primary();
            $table->string('token');
            $table->timestamp('created_at')->nullable();
        });

        Schema::create('client_password_reset_tokens', function (Blueprint $table) {
            $table->string('email')->primary();
            $table->string('token');
            $table->timestamp('created_at')->nullable();
        });

        Schema::create('seller_password_reset_tokens', function (Blueprint $table) {
            $table->string('email')->primary();
            $table->string('token');
            $table->timestamp('created_at')->nullable();
        });

        Schema::table('clients', function (Blueprint $table) {
            $table->string('otp', 255)->nullable()->change();
        });

        // M1: clear pre-migration plaintext OTPs (see docblock).
        DB::table('clients')->whereNotNull('otp')->update([
            'otp' => null,
            'otp_expires_at' => null,
            'otp_attempts' => 0,
        ]);
    }

    public function down(): void
    {
        Schema::table('clients', function (Blueprint $table) {
            $table->integer('otp')->nullable()->change();
        });

        Schema::dropIfExists('seller_password_reset_tokens');
        Schema::dropIfExists('client_password_reset_tokens');
        Schema::dropIfExists('password_reset_tokens');
    }
};
