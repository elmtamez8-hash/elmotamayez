<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The off-server backup was dropped before it ever ran (owner decision
 * 2026-12-19), but its register row had already reached production, where the
 * privacy page reads it. Reverting the seeder alone would leave the row there.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('data_processors')->where('key', 'r2_backup')->delete();
    }

    public function down(): void {}
};
