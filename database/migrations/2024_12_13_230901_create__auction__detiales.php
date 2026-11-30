<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('auction_detiales', function (Blueprint $table) {
            $table->id();
            $table->string('auction_name')->nullable();
            $table->string('auction_description')->nullable();
            $table->string('start_salary')->nullable();
            $table->string('current_salary')->nullable();
            $table->string('start_time')->nullable();
            $table->string('end_time')->nullable();
            $table->string('photo')->nullable();
            $table->json('photos')->nullable();
            $table->boolean('isFav')->nullable();
            $table->boolean('isPublished')->nullable();
            $table->timestamps();
        });
    }
    // Phase 3: down() dropped '_auction__detiales', a table that was
    // never created (up() creates 'auction_detiales'). Only the
    // down() body is fixed here; up() is untouched.
    public function down(): void
    {
        Schema::dropIfExists('auction_detiales');
    }
};
