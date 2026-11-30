<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('clients', function (Blueprint $table) {
            $table->integer('otp')->nullable();
            $table->boolean('is_verified')->default(false);
        });
    }

    /**
     * Reverse the migrations.
     */
    // Phase 3: down() targeted the singular table 'client' and did
    // nothing. It now drops exactly the two columns up() added
    // (otp, is_verified) from 'clients'. The Phase 0 columns
    // (otp_expires_at, otp_attempts) belong to migration
    // 2026_11_25_000002 and are NOT dropped here. Only the down()
    // body is fixed; up() is untouched.
    public function down(): void
    {
        Schema::table('clients', function (Blueprint $table) {
            $table->dropColumn(['otp', 'is_verified']);
        });
    }
};
