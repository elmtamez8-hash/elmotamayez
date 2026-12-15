<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * `conversations (student_user_id, kind)` — a guardian's inbox.
 *
 * A guardian has no participant row: `ListConversations` ORs «private threads
 * whose student is my child» into the list, across workspaces by design. Every
 * index on `conversations` led with `workspace_id`, so that one disjunct turned
 * the whole OR into a scan of every conversation on the platform, on every load
 * of the guardian's inbox. With it, each arm of the OR is an index lookup.
 *
 * Named by hand, under MySQL's 64-character identifier limit
 * (`SchemaIdentifierLengthTest`); guarded by `hasIndex()` both ways.
 */
return new class extends Migration
{
    private const INDEX = 'conversations_student_kind_index';

    public function up(): void
    {
        if (! Schema::hasIndex('conversations', self::INDEX)) {
            Schema::table('conversations', fn (Blueprint $table) => $table->index(['student_user_id', 'kind'], self::INDEX));
        }
    }

    public function down(): void
    {
        if (Schema::hasIndex('conversations', self::INDEX)) {
            Schema::table('conversations', fn (Blueprint $table) => $table->dropIndex(self::INDEX));
        }
    }
};
