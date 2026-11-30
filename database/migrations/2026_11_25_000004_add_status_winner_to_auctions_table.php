<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 1 - Auction close / winner.
 *
 * Adds `auctions.status` (string, default 'active'; values used by
 * the codebase: 'active', 'ended') and `auctions.winner_id`
 * (nullable FK -> clients, set null on delete). Adds indexes on
 * `end_time` and `status`, which the CloseExpiredAuctions job and
 * the placeBid checks filter on.
 *
 * Risk: low. Additive columns with defaults; existing rows get
 * status 'active' and winner_id NULL, i.e. they keep behaving as
 * open auctions (subject to their existing end_time). No data is
 * rewritten. Rollback drops both columns and both indexes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('auctions', function (Blueprint $table) {
            $table->string('status')->default('active')->after('current_price');
            $table->foreignId('winner_id')->nullable()->after('status')->constrained('clients')->nullOnDelete();
            $table->index('end_time');
            $table->index('status');
        });
    }

    public function down(): void
    {
        Schema::table('auctions', function (Blueprint $table) {
            $table->dropForeign(['winner_id']);
            $table->dropIndex(['end_time']);
            $table->dropIndex(['status']);
            $table->dropColumn(['status', 'winner_id']);
        });
    }
};
