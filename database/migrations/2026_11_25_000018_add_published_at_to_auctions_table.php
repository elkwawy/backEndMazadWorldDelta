<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Wave Final (A5) - Auction scheduling.
 *
 * `published_at` is the moment a 'scheduled' auction should go
 * live. The PublishScheduledAuctions job (every minute) flips a
 * scheduled auction to 'active' once published_at AND start_time
 * have both passed. NULL means "not scheduled" (drafts and
 * admin-created active auctions never use it).
 *
 * Risk: low. Additive nullable column; existing auctions get NULL,
 * i.e. no scheduling, exactly as before.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('auctions', function (Blueprint $table) {
            $table->timestamp('published_at')->nullable()->after('status');
        });
    }

    public function down(): void
    {
        Schema::table('auctions', function (Blueprint $table) {
            $table->dropColumn('published_at');
        });
    }
};
