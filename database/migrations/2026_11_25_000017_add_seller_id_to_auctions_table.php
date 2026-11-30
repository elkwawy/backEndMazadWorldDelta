<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Wave Final (H5) - Link auctions to their seller.
 *
 * `seller_id` is NULL for admin-created auctions (the historical
 * behaviour - the admin is the seller of record). Seller-created
 * auctions carry their seller's id. nullOnDelete: deleting a seller
 * keeps their auctions (they become admin auctions) instead of
 * wiping the catalogue.
 *
 * Risk: low. Additive nullable column; existing auctions get NULL,
 * i.e. admin auctions, exactly as before.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('auctions', function (Blueprint $table) {
            $table->foreignId('seller_id')->nullable()->after('winner_id')->constrained('sellers')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('auctions', function (Blueprint $table) {
            $table->dropForeign(['seller_id']);
            $table->dropColumn('seller_id');
        });
    }
};
