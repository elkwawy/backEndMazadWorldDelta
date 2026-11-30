<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 3 - Missing indexes.
 *
 * No migration defined any ->index() call; the only indexes were
 * primary keys, the two unique emails and the auctions.category_id
 * foreign key. These are the columns the list / filter / close
 * queries actually use:
 *  - bids.created_at (admin bid list is ordered by it)
 *  - contacts (is_read, created_at) (admin list filters on is_read)
 *  - faqs.is_active (public list filters on it)
 *
 * NOT included here: auctions end_time/status — Phase 1 migration
 * 2026_11_25_000004 already added those indexes. auctions.category_id
 * already has an index via its foreign key.
 *
 * Risk: low. Additive indexes only; no data is rewritten.
 * Rollback drops the three indexes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bids', function (Blueprint $table) {
            $table->index('created_at');
        });

        Schema::table('contacts', function (Blueprint $table) {
            $table->index(['is_read', 'created_at']);
        });

        Schema::table('faqs', function (Blueprint $table) {
            $table->index('is_active');
        });
    }

    public function down(): void
    {
        Schema::table('bids', function (Blueprint $table) {
            $table->dropIndex(['created_at']);
        });

        Schema::table('contacts', function (Blueprint $table) {
            $table->dropIndex(['is_read', 'created_at']);
        });

        Schema::table('faqs', function (Blueprint $table) {
            $table->dropIndex(['is_active']);
        });
    }
};
