<?php

declare(strict_types=1);

use Database\Seeders\NotificationTemplateSeeder;
use Illuminate\Database\Migrations\Migration;

/**
 * Spec 041 · FR-013 — the template `school_suggestion_decided` needs on an
 * existing database. Without it `DispatchNotification` logs and drops every
 * «راجعنا المدرسة التي كتبتها» on production while the suite, which seeds the
 * templates fresh, stays green (`docs/gotchas/database.md`, catalogue rows).
 *
 * `seedMissing()`, never `run()`: every other template is editable from the
 * panel, and an overwrite on release would undo an admin's wording.
 */
return new class extends Migration
{
    public function up(): void
    {
        (new NotificationTemplateSeeder)->seedMissing();
    }

    public function down(): void
    {
        //
    }
};
