<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Medium fixes (M13) - `auctions.images` becomes a JSON column.
 *
 * The lighter option from the review: images were stored as one
 * comma-separated string in a TEXT column ('a.jpg,b.jpg'), which
 * broke the moment a filename contained a comma and forced every
 * reader to explode() the string. They are now a real JSON array
 * (Auction::$casts['images'] = 'array'), and the public API shape
 * is unchanged - the accessor still returns an array of public
 * URLs (see the model).
 *
 * The conversion rewrites each row in place: a comma-separated
 * string becomes a JSON array of the same paths, an empty string
 * becomes [], NULL stays NULL. The column type change runs after
 * the conversion, so MySQL's JSON validation never sees a
 * non-JSON value.
 *
 * The separate `auction_images` table from the report stays
 * future work (see the changelog): it needs a per-image ordering
 * / alt-text decision the API does not have yet.
 *
 * Risk: medium (data rewrite + type change on the auctions
 * table). The conversion is idempotent for already-JSON values.
 * Rollback converts the arrays back to comma-separated strings
 * and restores the TEXT column.
 */
return new class extends Migration
{
    public function up(): void
    {
        $auctions = DB::table('auctions')->select('id', 'images')->get();

        foreach ($auctions as $auction) {
            $raw = $auction->images;

            if ($raw === null) {
                continue;
            }

            if (is_string($raw) && str_starts_with(trim($raw), '[')) {
                continue;
            }

            $parts = array_values(array_filter(array_map(
                'trim',
                explode(',', (string) $raw)
            )));

            DB::table('auctions')->where('id', $auction->id)->update([
                'images' => json_encode($parts),
            ]);
        }

        Schema::table('auctions', function (Blueprint $table) {
            $table->json('images')->nullable()->change();
        });
    }

    public function down(): void
    {
        $auctions = DB::table('auctions')->select('id', 'images')->get();

        foreach ($auctions as $auction) {
            $raw = $auction->images;

            if ($raw === null) {
                continue;
            }

            $decoded = is_string($raw) ? json_decode($raw, true) : null;

            if (is_array($decoded)) {
                DB::table('auctions')->where('id', $auction->id)->update([
                    'images' => implode(',', $decoded),
                ]);
            }
        }

        Schema::table('auctions', function (Blueprint $table) {
            $table->text('images')->nullable()->change();
        });
    }
};
