<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * QA mandate (2026-11-30) — F1: make `products.image` nullable.
 *
 * `StoreProductRequest` allows 'image' => 'nullable' and the
 * dashboard's CreateProduct form treats the image as optional,
 * but the original migration created the column NOT NULL — so
 * creating a product without an image failed with a 500
 * ("NOT NULL constraint failed: products.image") instead of a
 * 201. The other image columns (latest_news.image,
 * featured_sellers.image) are already nullable; products was the
 * odd one out. `ProductResource` already returns null for a
 * missing image (`UploadDisk::url(null)` is null), and the
 * dashboard renders a null image as "—" / no thumbnail, so no
 * frontend change is needed.
 *
 * down() refuses to run while NULL rows exist (same safety
 * pattern as 000031): silently converting them to '' would
 * fabricate image paths. Delete or fill those rows first.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function ($table) {
            $table->string('image')->nullable()->change();
        });
    }

    public function down(): void
    {
        $nulls = DB::table('products')->whereNull('image')->count();

        if ($nulls > 0) {
            throw new RuntimeException(
                "Refusing to make 'products.image' NOT NULL: {$nulls} product(s) "
                .'have no image. Fill or delete them first.'
            );
        }

        Schema::table('products', function ($table) {
            $table->string('image')->nullable(false)->change();
        });
    }
};
