<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Wave Final - Delete the Customer entity completely.
 *
 * The user decided (2026-11-25) that the Customer entity has no
 * use: it is a leftover CRUD table with no relation to anything
 * else in the system (no other model, controller, request or
 * route references it - verified by grep before deletion), and
 * it is NOT the same thing as a Client (the site user who bids -
 * see the clients table). Its model, controller, form requests,
 * resource and the v1/customers route group were deleted in this
 * wave, and this migration drops the table.
 *
 * The ORIGINAL create-customers migration
 * (2025_01_28_010645_create_customers_table.php) is NOT deleted
 * or edited - it already ran on staging. Only this new migration
 * removes the table, so rolling THIS migration back restores it:
 * down() recreates the table with the exact original columns
 * (id, name nullable, phone nullable, email nullable, location
 * nullable, note nullable, timestamps), copied from the original
 * migration. Any rows in the table are LOST by the drop - that
 * is the point of the deletion, and the data was unused.
 *
 * Risk: low for the code (nothing references Customer), but the
 * DROP is destructive for data: run it on staging first and
 * confirm no external tool reads the customers table.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::dropIfExists('customers');
    }

    public function down(): void
    {
        Schema::create('customers', function (Blueprint $table) {
            $table->id();
            $table->string('name')->nullable();
            $table->string('phone')->nullable();
            $table->string('email')->nullable();
            $table->string('location')->nullable();
            $table->string('note')->nullable();
            $table->timestamps();
        });
    }
};
