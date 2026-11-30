<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Medium fixes (M16 + M21, database guarantees).
 *
 * M21 - NULL prices: old auctions may have starting_price NULL
 * (the column was nullable since day one). They are backfilled
 * first (starting_price = current_price, else 0), then the column
 * becomes NOT NULL on every driver (via change(), the same
 * driver-agnostic pattern as migration 000022). BidService treats
 * NULL prices as 0 at runtime as well, so a missed row can never
 * bypass the price check.
 *
 * M16 - missing indexes + FK + CHECK constraints:
 *   - bids (auction_id, bid_value, created_at): the winner
 *     selection ordering (CloseExpiredAuctions, ExpireUnpaidOrders
 *     runner-up, BidService previous-bid) all sort by amount desc
 *     then earliest first on the same auction.
 *   - price_alerts (client_id, category_id, max_price): the
 *     CheckPriceAlerts match query.
 *   - fraud_flags.reviewed_by -> users (null on delete): orphan
 *     values (an admin deleted before the FK existed) are nulled
 *     first, otherwise MySQL refuses to create the FK. The count
 *     is logged.
 *   - CHECK constraints (MySQL only): auctions end_time >
 *     start_time, reserve_price >= 0, starting_price >= 0; bids
 *     bid_value > 0. SQLite cannot ADD a CHECK to an existing
 *     table via ALTER TABLE, so on SQLite (the test suite) these
 *     are skipped and the same rules are enforced at the app level
 *     instead (UpdateAuctionRequest / StoreAuctionRequest /
 *     placeBid validation). Violating rows are fixed before the
 *     CHECK is added, never deleted:
 *       * auctions with end_time <= start_time get end_time =
 *         start_time + 1 day;
 *       * auctions with reserve_price < 0 get reserve_price = NULL
 *         (no reserve - a negative reserve is meaningless);
 *       * bids with bid_value <= 0 cannot be repaired honestly,
 *         so that one CHECK is SKIPPED when violations exist and a
 *         warning is logged (an operator must fix the rows by hand
 *         and add the CHECK manually).
 *     Every fix/skip is logged with its row count
 *     (Log::warning) so staging can see exactly what happened.
 *
 * NOTE (M16): MySQL has no partial unique index, so the "one
 * pending order per auction" rule is NOT a DB constraint - it
 * stays enforced by the app-level transaction + row lock in
 * CloseExpiredAuctions / ExpireUnpaidOrders (see the changelog).
 *
 * Risk: medium (data rewrite on auctions + DDL on big tables).
 * The backfill touches only NULL starting_price rows; the CHECK
 * fixes touch only rows that violate the new rules. Run on
 * staging first and read the log for the warning counts.
 */
return new class extends Migration
{
    public function up(): void
    {
        // M21 backfill, then NOT NULL (both drivers).
        $backfilled = DB::table('auctions')
            ->whereNull('starting_price')
            ->update(['starting_price' => DB::raw('COALESCE(current_price, 0)')]);

        if ($backfilled > 0) {
            Log::warning("Medium fixes (M21): backfilled {$backfilled} auction(s) with NULL starting_price (current_price, else 0).");
        }

        Schema::table('auctions', function (Blueprint $table) {
            $table->decimal('starting_price', 10, 2)->nullable(false)->change();
        });

        // M16 indexes (both drivers).
        Schema::table('bids', function (Blueprint $table) {
            $table->index(['auction_id', 'bid_value', 'created_at'], 'bids_auction_amount_created_idx');
        });

        Schema::table('price_alerts', function (Blueprint $table) {
            $table->index(['client_id', 'category_id', 'max_price'], 'price_alerts_client_category_price_idx');
        });

        if (DB::getDriverName() !== 'mysql') {
            return;
        }

        // M16: fraud_flags.reviewed_by FK (MySQL only: SQLite
        // cannot add a foreign key to an existing table).
        $orphaned = DB::table('fraud_flags')
            ->whereNotNull('reviewed_by')
            ->whereNotIn('reviewed_by', function ($query) {
                $query->select('id')->from('users');
            })
            ->update(['reviewed_by' => null]);

        if ($orphaned > 0) {
            Log::warning("Medium fixes (M16): nulled {$orphaned} fraud_flags.reviewed_by value(s) pointing at deleted users before adding the FK.");
        }

        Schema::table('fraud_flags', function (Blueprint $table) {
            $table->foreign('reviewed_by')->references('id')->on('users')->nullOnDelete();
        });

        // M16 CHECKs (MySQL only - see docblock). Fix violating
        // rows first, then add the constraint.
        $badWindow = DB::table('auctions')
            ->whereNotNull('start_time')
            ->whereNotNull('end_time')
            ->whereColumn('end_time', '<=', 'start_time')
            ->count();

        if ($badWindow > 0) {
            DB::table('auctions')
                ->whereNotNull('start_time')
                ->whereNotNull('end_time')
                ->whereColumn('end_time', '<=', 'start_time')
                ->update(['end_time' => DB::raw('DATE_ADD(start_time, INTERVAL 1 DAY)')]);

            Log::warning("Medium fixes (M16): {$badWindow} auction(s) had end_time <= start_time; end_time moved to start_time + 1 day before adding the CHECK.");
        }

        DB::statement('ALTER TABLE `auctions` ADD CONSTRAINT `auctions_end_after_start_chk` CHECK (`end_time` > `start_time`)');

        $badReserve = DB::table('auctions')
            ->whereNotNull('reserve_price')
            ->where('reserve_price', '<', 0)
            ->count();

        if ($badReserve > 0) {
            DB::table('auctions')
                ->whereNotNull('reserve_price')
                ->where('reserve_price', '<', 0)
                ->update(['reserve_price' => null]);

            Log::warning("Medium fixes (M16): {$badReserve} auction(s) had a negative reserve_price; set to NULL (no reserve) before adding the CHECK.");
        }

        DB::statement('ALTER TABLE `auctions` ADD CONSTRAINT `auctions_reserve_non_negative_chk` CHECK (`reserve_price` >= 0)');
        DB::statement('ALTER TABLE `auctions` ADD CONSTRAINT `auctions_starting_price_non_negative_chk` CHECK (`starting_price` >= 0)');

        $badBids = DB::table('bids')->where('bid_value', '<=', 0)->count();

        if ($badBids > 0) {
            Log::warning("Medium fixes (M16): {$badBids} bid(s) have bid_value <= 0 - the bids_bid_value_positive_chk CHECK was SKIPPED. Fix or remove those rows by hand, then add the CHECK manually: ALTER TABLE `bids` ADD CONSTRAINT `bids_bid_value_positive_chk` CHECK (`bid_value` > 0).");
        } else {
            DB::statement('ALTER TABLE `bids` ADD CONSTRAINT `bids_bid_value_positive_chk` CHECK (`bid_value` > 0)');
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'mysql') {
            DB::statement('ALTER TABLE `bids` DROP CHECK `bids_bid_value_positive_chk`');
            DB::statement('ALTER TABLE `auctions` DROP CHECK `auctions_starting_price_non_negative_chk`');
            DB::statement('ALTER TABLE `auctions` DROP CHECK `auctions_reserve_non_negative_chk`');
            DB::statement('ALTER TABLE `auctions` DROP CHECK `auctions_end_after_start_chk`');

            Schema::table('fraud_flags', function (Blueprint $table) {
                $table->dropForeign(['reviewed_by']);
            });
        }

        Schema::table('price_alerts', function (Blueprint $table) {
            $table->dropIndex('price_alerts_client_category_price_idx');
        });

        Schema::table('bids', function (Blueprint $table) {
            $table->dropIndex('bids_auction_amount_created_idx');
        });

        Schema::table('auctions', function (Blueprint $table) {
            $table->decimal('starting_price', 10, 2)->nullable()->change();
        });
    }
};
