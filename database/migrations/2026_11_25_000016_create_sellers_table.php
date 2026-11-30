<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Wave Final (H5) - Seller accounts.
 *
 * One row per seller (a business/person who lists auctions). The
 * `status` is the admin approval state: 'pending' (just registered,
 * cannot create auctions yet), 'approved' (may create auctions -
 * they start as 'draft' and need admin approval to go live),
 * 'rejected' (registration refused) or 'suspended' (was approved,
 * later blocked). `verified_at` is set when an admin approves the
 * seller (manual verification - there is no automated KYC here).
 *
 * Risk: low. Brand-new table, no existing data touched.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sellers', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('password');
            $table->string('phone')->nullable();
            $table->string('business_name')->nullable();
            $table->string('status')->default('pending');
            $table->timestamp('verified_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sellers');
    }
};
