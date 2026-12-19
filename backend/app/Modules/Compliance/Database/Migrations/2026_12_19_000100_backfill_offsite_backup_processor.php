<?php

declare(strict_types=1);

use Database\Seeders\DataProcessorSeeder;
use Illuminate\Database\Migrations\Migration;

/**
 * The off-server backup store reaches the register of an existing database.
 *
 * The seeder is `firstOrCreate` on the key alone, so a row an operator edited is
 * left as it is. `down()` is empty: rolling back does not recall the copies.
 */
return new class extends Migration
{
    public function up(): void
    {
        (new DataProcessorSeeder)->run();
    }

    public function down(): void {}
};
