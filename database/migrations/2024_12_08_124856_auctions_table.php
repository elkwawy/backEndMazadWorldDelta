<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('auctions', function (Blueprint $table) {
            $table->id();
            $table->string('title')->nullable();
            $table->text('description')->nullable();
            $table->text('paymentLink')->nullable();
            $table->text('images')->nullable();
            $table->decimal('starting_price', 10, 2)->nullable();
            $table->decimal('current_price', 10, 2)->nullable();
            $table->foreignId('category_id')->constrained('categories')->onDelete('cascade');
            $table->timestamp('start_time')->nullable();
            $table->timestamp('end_time')->nullable();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    // Phase 3: down() was an empty comment, so rollback left the
    // auctions table in place. Only the down() body is fixed here;
    // up() is untouched.
    public function down(): void
    {
        Schema::dropIfExists('auctions');
    }
};
