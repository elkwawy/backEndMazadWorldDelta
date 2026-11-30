<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 3 - FeaturedSeller images.
 *
 * The FeaturedSeller controller validated and "handled" an image
 * upload, but the Featured_Sellers table had no image column, so
 * the assignment could never persist. This adds a nullable
 * `image` column (stored path on the public disk, same as the
 * other image columns). Rollback drops the column.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('Featured_Sellers', function (Blueprint $table) {
            $table->string('image')->nullable()->after('countReviews');
        });
    }

    public function down(): void
    {
        Schema::table('Featured_Sellers', function (Blueprint $table) {
            $table->dropColumn('image');
        });
    }
};
