<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Low fixes (L6): drop the orphan `auction_detiales` table.
 *
 * The table is a leftover of the original code (note the
 * misspelling): its controller and model were deleted in
 * Phase 1, and zero references to it exist in app/ or routes/.
 * It ships in every environment for nothing and confuses
 * anyone inspecting the schema.
 *
 * SAFETY: the table is dropped ONLY when it exists AND is
 * empty. If it contains rows, the migration ABORTS with a
 * clear exception - the operator must inspect the rows first
 * (they would be data nobody in the codebase can read, so
 * they are almost certainly junk, but deleting user data
 * silently is never acceptable). Confirm emptiness on staging
 * before running this (SELECT COUNT(*) FROM auction_detiales).
 *
 * down() recreates the exact original table (same columns as
 * migration 2024_12_13_230901), so the migration is
 * reversible.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('auction_detiales')) {
            return;
        }

        $rows = DB::table('auction_detiales')->count();

        if ($rows > 0) {
            throw new RuntimeException(
                "Refusing to drop 'auction_detiales': it still contains {$rows} row(s). "
                .'Inspect them first (SELECT * FROM auction_detiales) - if they are junk, '
                .'delete them manually and re-run this migration.'
            );
        }

        Schema::drop('auction_detiales');
    }

    public function down(): void
    {
        Schema::create('auction_detiales', function ($table) {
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
};
