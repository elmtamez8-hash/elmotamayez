<?php

declare(strict_types=1);

use Database\Seeders\NotificationTemplateSeeder;
use Illuminate\Database\Migrations\Migration;

/** The «a lesson is waiting» notice reaches an existing database; without its row it is dropped in silence. */
return new class extends Migration
{
    public function up(): void
    {
        (new NotificationTemplateSeeder)->seedMissing();
    }

    /** Empty on purpose — see its predecessors. */
    public function down(): void {}
};
