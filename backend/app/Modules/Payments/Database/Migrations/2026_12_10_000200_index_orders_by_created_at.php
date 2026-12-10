<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * `orders (created_at)` and `orders (workspace_id, created_at)` — the order lists.
 *
 * Every order list pages by `created_at DESC`: the finance officer's
 * platform-wide one (`/orders` with view-all and approve, and `/admin/orders`)
 * with no WHERE at all, and a teacher's one inside their workspace. The existing
 * composites lead with something else or follow `workspace_id` with the status
 * or the kind, so each page sorted the whole set it read. The first index serves
 * the platform list, the second the workspace one.
 *
 * Named by hand, under MySQL's 64-character identifier limit
 * (`SchemaIdentifierLengthTest`); guarded by `hasIndex()` both ways, each in its
 * own statement.
 */
return new class extends Migration
{
    /** @var array<string, list<string>> */
    private const INDEXES = [
        'orders_created_at_index' => ['created_at'],
        'orders_workspace_created_index' => ['workspace_id', 'created_at'],
    ];

    public function up(): void
    {
        foreach (self::INDEXES as $name => $columns) {
            if (! Schema::hasIndex('orders', $name)) {
                Schema::table('orders', fn (Blueprint $table) => $table->index($columns, $name));
            }
        }
    }

    public function down(): void
    {
        foreach (array_keys(self::INDEXES) as $name) {
            if (Schema::hasIndex('orders', $name)) {
                Schema::table('orders', fn (Blueprint $table) => $table->dropIndex($name));
            }
        }
    }
};
