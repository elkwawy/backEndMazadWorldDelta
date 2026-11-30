<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Wave 1 (E4) - Watchlist.
 *
 * One row per (client, auction) pair: a client watches an auction
 * at most once (unique constraint). Both foreign keys cascade on
 * delete, so deleting a client or an auction removes its watchlist
 * rows with it.
 *
 * Risk: low. Brand-new table, no existing data touched.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('watchlists', function (Blueprint $table) {
            $table->id();
            $table->foreignId('client_id')->constrained('clients')->cascadeOnDelete();
            $table->foreignId('auction_id')->constrained('auctions')->cascadeOnDelete();
            $table->unique(['client_id', 'auction_id']);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('watchlists');
    }
};
