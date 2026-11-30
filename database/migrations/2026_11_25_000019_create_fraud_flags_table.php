<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Wave Final (A6) - Fraud detection flags (rules only).
 *
 * One row per rule hit. Flags NEVER block anything: a bid that
 * trips a rule still succeeds, and an order that trips a rule
 * still expires normally - the flag is only a note for an admin
 * to review (see FraudDetectionService). `status` is the admin
 * review state: 'open' (unreviewed), 'reviewed' or 'dismissed'.
 * `reviewed_by` is the admin user's id (plain integer, no FK -
 * the admin user table is outside this feature's scope).
 * `details` is free-form JSON evidence (counts, amounts, ...).
 *
 * Risk: low. Brand-new table, no existing data touched.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('fraud_flags', function (Blueprint $table) {
            $table->id();
            $table->foreignId('client_id')->nullable()->constrained('clients')->nullOnDelete();
            $table->foreignId('seller_id')->nullable()->constrained('sellers')->nullOnDelete();
            $table->foreignId('auction_id')->nullable()->constrained('auctions')->nullOnDelete();
            $table->foreignId('bid_id')->nullable()->constrained('bids')->nullOnDelete();
            $table->string('rule');
            $table->json('details')->nullable();
            $table->string('status')->default('open');
            $table->unsignedBigInteger('reviewed_by')->nullable();
            $table->text('admin_note')->nullable();
            $table->timestamps();
            $table->index('status');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('fraud_flags');
    }
};
