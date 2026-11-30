<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 1 - Single bid flow: link bids to auctions and bidders.
 *
 * Adds `bids.auction_id` (FK -> auctions, cascade on delete) and
 * `bids.client_id` (FK -> clients, set null on delete). The FK on
 * `auction_id` creates the index on that column in MySQL, so no
 * separate ->index() call is needed.
 *
 * Makes the legacy free-text columns nullable (name, email, phone,
 * payment_method, product_title, product_image_url, product_price).
 * New bids created by BidService only fill auction_id, client_id,
 * bid_value and a server-side snapshot (name/email/phone from the
 * authenticated Client, product_title/product_price from the auction);
 * payment_method is NULL for auction bids until payment is added.
 *
 * NOTE: ->change() needs doctrine/dbal, which is NOT installed, so
 * the nullability change uses MySQL MODIFY statements. This migration
 * is therefore MySQL-only (same as the rest of the project, which
 * targets MySQL per .env.example). The column types below match the
 * original create migration exactly (VARCHAR(255) / TEXT /
 * DECIMAL(10,2)).
 *
 * Risk: medium-low. Additive FK columns (nullable, so existing rows
 * are untouched). The MODIFY statements only relax NOT NULL to NULL,
 * they do not rewrite data. Run on staging first.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bids', function (Blueprint $table) {
            $table->foreignId('auction_id')->nullable()->after('id')->constrained('auctions')->cascadeOnDelete();
            $table->foreignId('client_id')->nullable()->after('auction_id')->constrained('clients')->nullOnDelete();
        });

        // Phase 4: the MODIFY statements are MySQL-only syntax. Guard
        // them so this migration also runs on SQLite (the test suite
        // uses an in-memory SQLite database). On SQLite the legacy
        // columns stay NOT NULL, which is fine: BidService always
        // fills name/email/phone and the product snapshot.
        if (DB::getDriverName() === 'mysql') {
            DB::statement('ALTER TABLE `bids` MODIFY `name` VARCHAR(255) NULL');
            DB::statement('ALTER TABLE `bids` MODIFY `email` VARCHAR(255) NULL');
            DB::statement('ALTER TABLE `bids` MODIFY `phone` VARCHAR(255) NULL');
            DB::statement('ALTER TABLE `bids` MODIFY `payment_method` VARCHAR(255) NULL');
            DB::statement('ALTER TABLE `bids` MODIFY `product_title` VARCHAR(255) NULL');
            DB::statement('ALTER TABLE `bids` MODIFY `product_image_url` TEXT NULL');
            DB::statement('ALTER TABLE `bids` MODIFY `product_price` DECIMAL(10, 2) NULL');
        }
    }

    public function down(): void
    {
        Schema::table('bids', function (Blueprint $table) {
            $table->dropForeign(['auction_id']);
            $table->dropForeign(['client_id']);
            $table->dropColumn(['auction_id', 'client_id']);
        });

        // Low fixes (L2): reversing the MODIFYs back to NOT NULL
        // used to fail whenever any row had NULL in one of these
        // columns - and every bid created by the Phase 1 flow
        // leaves payment_method NULL, so ANY rollback failed on
        // staging. Backfill the NULLs with empty defaults FIRST
        // ('' for the strings, 0 for the price), then re-apply
        // NOT NULL. The backfill is data-preserving in the only
        // sense that matters here: a rolled-back database has no
        // use for these legacy snapshot columns at all (the FK
        // columns are dropped above), and '' / 0 are the
        // pre-Phase-1 "empty" values. Phase 4: MySQL-only guard,
        // same as up() (SQLite test runs).
        if (DB::getDriverName() === 'mysql') {
            DB::statement("UPDATE `bids` SET `name` = '' WHERE `name` IS NULL");
            DB::statement("UPDATE `bids` SET `email` = '' WHERE `email` IS NULL");
            DB::statement("UPDATE `bids` SET `phone` = '' WHERE `phone` IS NULL");
            DB::statement("UPDATE `bids` SET `payment_method` = '' WHERE `payment_method` IS NULL");
            DB::statement("UPDATE `bids` SET `product_title` = '' WHERE `product_title` IS NULL");
            DB::statement("UPDATE `bids` SET `product_image_url` = '' WHERE `product_image_url` IS NULL");
            DB::statement('UPDATE `bids` SET `product_price` = 0 WHERE `product_price` IS NULL');

            DB::statement('ALTER TABLE `bids` MODIFY `name` VARCHAR(255) NOT NULL');
            DB::statement('ALTER TABLE `bids` MODIFY `email` VARCHAR(255) NOT NULL');
            DB::statement('ALTER TABLE `bids` MODIFY `phone` VARCHAR(255) NOT NULL');
            DB::statement('ALTER TABLE `bids` MODIFY `payment_method` VARCHAR(255) NOT NULL');
            DB::statement('ALTER TABLE `bids` MODIFY `product_title` VARCHAR(255) NOT NULL');
            DB::statement('ALTER TABLE `bids` MODIFY `product_image_url` TEXT NOT NULL');
            DB::statement('ALTER TABLE `bids` MODIFY `product_price` DECIMAL(10, 2) NOT NULL');
        }
    }
};
