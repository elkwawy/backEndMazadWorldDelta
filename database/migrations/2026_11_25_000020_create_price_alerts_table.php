<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Wave Final (I2) - Smart price alerts.
 *
 * One row per client alert: "tell me when an auction appears in
 * category X (optional) and/or matching keyword Y (optional) with
 * a price at or below max_price". At least one of category_id /
 * keyword is required (enforced in StorePriceAlertRequest).
 * `is_active` lets a client pause an alert without deleting it
 * (the endpoints currently delete the row instead; the flag exists
 * so a future "pause" does not need a migration). The
 * CheckPriceAlerts job (hourly) matches new active auctions
 * against active alerts and notifies the alert owner.
 *
 * Risk: low. Brand-new table, no existing data touched.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('price_alerts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('client_id')->constrained('clients')->cascadeOnDelete();
            $table->foreignId('category_id')->nullable()->constrained('categories')->nullOnDelete();
            $table->string('keyword')->nullable();
            $table->decimal('max_price', 10, 2);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('price_alerts');
    }
};
