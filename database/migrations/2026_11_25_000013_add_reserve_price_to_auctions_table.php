<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Wave 2-A (E6) - Reserve price.
 *
 * One nullable column on auctions. NULL means "no reserve" (any
 * winning bid stands). A set value is the minimum acceptable
 * winning amount; CloseExpiredAuctions enforces it at close time.
 * The value itself is NEVER exposed in any API response (see
 * AuctionResource: only the boolean `reserve_met` is shown).
 *
 * Risk: low. Additive nullable column; existing auctions get NULL,
 * i.e. no reserve, exactly as before.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('auctions', function (Blueprint $table) {
            $table->decimal('reserve_price', 10, 2)->nullable()->after('current_price');
        });
    }

    public function down(): void
    {
        Schema::table('auctions', function (Blueprint $table) {
            $table->dropColumn('reserve_price');
        });
    }
};
