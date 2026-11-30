<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 0 - minimal role gate.
 *
 * Adds `users.role` (string, default 'admin'). Every existing user keeps
 * role 'admin', so no existing account loses access: this migration is
 * backward compatible by design. Only 'admin' exists for now; introducing
 * other roles (and restricting who may be assigned them) is later work.
 *
 * Risk: low. Additive column with a default; no data is rewritten and no
 * other table is touched. Rollback drops the column (down() below).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('role')->default('admin')->after('password');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('role');
        });
    }
};
