<?php

declare(strict_types=1);

use Database\Seeders\DataCategorySeeder;
use Illuminate\Database\Migrations\Migration;

/** Homework, accommodations and exemptions, for databases that already exist: the seeder only adds what is missing. */
return new class extends Migration
{
    public function up(): void
    {
        (new DataCategorySeeder)->run();
    }

    public function down(): void {}
};
