<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Wave 2-A (H1) - Auto-bidding (proxy bidding).
 *
 * One row per (client, auction) pair: a client sets at most one
 * maximum amount per auction (unique constraint). While the
 * auto-bid is active, AutoBidService bids on the client's behalf
 * inside BidService's transaction whenever another client outbids
 * them, in steps defined by the platform_settings tiers (H4).
 * The step applies ONLY to auto-bids: manual bids still have no
 * minimum increment (Phase 1 rule, unchanged).
 *
 * Risk: low. Brand-new table, no existing data touched.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('auto_bids', function (Blueprint $table) {
            $table->id();
            $table->foreignId('client_id')->constrained('clients')->cascadeOnDelete();
            $table->foreignId('auction_id')->constrained('auctions')->cascadeOnDelete();
            $table->decimal('max_amount', 10, 2);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->unique(['client_id', 'auction_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('auto_bids');
    }
};
