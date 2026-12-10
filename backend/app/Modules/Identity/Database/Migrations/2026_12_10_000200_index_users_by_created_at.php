<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * `users (created_at)` — the `/admin/users` list.
 *
 * The list opens sorted by `created_at DESC` with no filter, and `users` was
 * indexed only on `platform_role` and `last_workspace_id`, so every load sorted
 * every account on the platform to show one page.
 *
 * Named by hand, under MySQL's 64-character identifier limit
 * (`SchemaIdentifierLengthTest`); guarded by `hasIndex()` both ways.
 */
return new class extends Migration
{
    private const INDEX = 'users_created_at_index';

    public function up(): void
    {
        if (! Schema::hasIndex('users', self::INDEX)) {
            Schema::table('users', fn (Blueprint $table) => $table->index(['created_at'], self::INDEX));
        }
    }

    public function down(): void
    {
        if (Schema::hasIndex('users', self::INDEX)) {
            Schema::table('users', fn (Blueprint $table) => $table->dropIndex(self::INDEX));
        }
    }
};
