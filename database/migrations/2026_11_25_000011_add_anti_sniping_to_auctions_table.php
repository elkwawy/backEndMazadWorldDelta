<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Wave 1 (H2) - Anti-sniping (soft close).
 *
 * - anti_sniping_enabled: when true (the default), a bid placed in
 *   the last `extend_minutes` of an auction extends its end_time.
 * - extend_minutes: how many minutes each extension adds (default 5).
 * - total_extended_minutes: running total of minutes already added
 *   by extensions; the extension stops once the total would pass 30
 *   minutes (the cap lives in BidService, this column is its ledger).
 *
 * Risk: low. Additive columns with defaults; existing auctions get
 * the feature enabled with 5-minute extensions and a 0 total, i.e.
 * the behaviour approved in the Wave 1 plan.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('auctions', function (Blueprint $table) {
            $table->boolean('anti_sniping_enabled')->default(true);
            $table->unsignedTinyInteger('extend_minutes')->default(5);
            $table->unsignedInteger('total_extended_minutes')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('auctions', function (Blueprint $table) {
            $table->dropColumn(['anti_sniping_enabled', 'extend_minutes', 'total_extended_minutes']);
        });
    }
};
