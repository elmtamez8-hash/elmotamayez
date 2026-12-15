<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * `books` onto every ACTIVE guardian relation (spec 041 · US6 · research A5,
 * owner decision 2026-12-15).
 *
 * «See my child's school books» is new, and the owner chose to grant it to every
 * guardian the student has already accepted rather than make each family tick
 * it. The student removes it on /family like any other permission. Pending and
 * revoked rows are left alone: a link nobody accepted grants nothing.
 *
 * The `2026_09_28_000600_grant_messages_to_accepted_guardians` shape: through
 * `DB::table()`, never the model — a migration speaks the schema of its own
 * date — and walked by id so a large table is not held in memory.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('parent_student_relations')
            ->where('status', 'active')
            ->orderBy('id')
            ->chunkById(500, function ($rows): void {
                foreach ($rows as $row) {
                    $permissions = json_decode((string) $row->permissions, true);
                    $permissions = is_array($permissions) ? $permissions : [];

                    if (in_array('books', $permissions, true)) {
                        continue;
                    }

                    $permissions[] = 'books';

                    DB::table('parent_student_relations')
                        ->where('id', $row->id)
                        ->update(['permissions' => json_encode(array_values($permissions))]);
                }
            });
    }

    public function down(): void
    {
        // Left in place: a student may have kept or removed it since, and a
        // rollback cannot tell the backfill from their choice.
    }
};
