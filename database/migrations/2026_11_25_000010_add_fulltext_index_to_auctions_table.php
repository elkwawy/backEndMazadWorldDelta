<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Wave 1 (E5) - FULLTEXT index on auctions (title, description).
 *
 * Preparatory index for text search: the E5 list endpoint searches
 * with LIKE (see AuctionController@index), which cannot use a
 * FULLTEXT index - the index is laid down now so a later
 * MATCH ... AGAINST step can use it without another migration, and
 * so MySQL can use it for any full-text query the frontend or a
 * future endpoint issues. On SQLite (the test suite) the statement
 * is skipped entirely - same MySQL-only guard pattern as the 000003
 * migration fix in Phase 4.
 *
 * Risk: low. Additive index only, no data rewritten. On a very
 * large auctions table the index build briefly locks the table on
 * MySQL - run on staging first.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() === 'mysql') {
            DB::statement('ALTER TABLE `auctions` ADD FULLTEXT INDEX `auctions_title_description_fulltext` (`title`, `description`)');
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'mysql') {
            DB::statement('ALTER TABLE `auctions` DROP INDEX `auctions_title_description_fulltext`');
        }
    }
};
