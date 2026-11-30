<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Test fixes - make the legacy free-text bid columns nullable on ALL
 * drivers (MySQL and SQLite).
 *
 * Migration 000003 relaxed these columns with MySQL-only MODIFY
 * statements (guarded by DB::getDriverName() === 'mysql'), so on
 * SQLite - the test suite's in-memory database - they stayed NOT NULL
 * and every Bid insert that omits them failed
 * ("NOT NULL constraint failed: bids.phone"). That was the dominant
 * cause of the first real test run's failures (most of the 500s).
 *
 * This migration uses ->nullable()->change(), which is driver-agnostic
 * but needs doctrine/dbal (added to require-dev). The column types
 * match the original create migration exactly (VARCHAR(255) / TEXT /
 * DECIMAL(10,2)).
 *
 * On MySQL this is a no-op for databases where 000003 already ran
 * (the columns are already NULL there); on SQLite it finally relaxes
 * them. No rows are deleted and no columns are dropped.
 *
 * Rollback caveat (same as 000003): down() back to NOT NULL fails if
 * any row has NULL in one of these columns. Clear or backfill such
 * rows before rolling back.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bids', function (Blueprint $table) {
            $table->string('name')->nullable()->change();
            $table->string('email')->nullable()->change();
            $table->string('phone')->nullable()->change();
            $table->string('payment_method')->nullable()->change();
            $table->string('product_title')->nullable()->change();
            $table->text('product_image_url')->nullable()->change();
            $table->decimal('product_price', 10, 2)->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('bids', function (Blueprint $table) {
            $table->string('name')->nullable(false)->change();
            $table->string('email')->nullable(false)->change();
            $table->string('phone')->nullable(false)->change();
            $table->string('payment_method')->nullable(false)->change();
            $table->string('product_title')->nullable(false)->change();
            $table->text('product_image_url')->nullable(false)->change();
            $table->decimal('product_price', 10, 2)->nullable(false)->change();
        });
    }
};
