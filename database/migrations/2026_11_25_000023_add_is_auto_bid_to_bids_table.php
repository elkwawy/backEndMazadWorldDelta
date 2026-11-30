<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * High fixes (H6): distinguish auto-bid rows from manual bids.
 *
 * Until now an auto-bid round created a Bid row byte-identical to
 * a manual bid, so neither the admin list, the API nor the fraud
 * rules could tell them apart. `is_auto_bid` is set by
 * AutoBidService::createAutoBidRow() only; BidService (manual
 * bids) leaves the default false.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bids', function (Blueprint $table) {
            $table->boolean('is_auto_bid')->default(false)->after('client_id');
        });
    }

    public function down(): void
    {
        Schema::table('bids', function (Blueprint $table) {
            $table->dropColumn('is_auto_bid');
        });
    }
};
