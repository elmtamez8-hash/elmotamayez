<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * «الكتب» for the guardian links `2026_12_15_000600` could not reach (spec 041).
 *
 * That backfill granted the permission to ACTIVE links only, and the signup
 * form («أضف ابنك») went on sending a hand-written list without it until this
 * release. So two kinds of link lack it without anybody having chosen that:
 *
 * - a PENDING link — the child has not answered, so nobody has decided
 *   anything on it yet;
 * - an ACTIVE link made since 2026-12-15 — created by that form after the
 *   first backfill ran.
 *
 * An active link from before is left alone: the first backfill granted it, so a
 * missing «books» there is the student's own removal.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('parent_student_relations')
            ->where(function ($query): void {
                $query->where('status', 'pending')
                    ->orWhere(fn ($active) => $active->where('status', 'active')->where('created_at', '>=', '2026-12-15 00:00:00'));
            })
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
        // Left in place, as 2026_12_15_000600 is: a rollback cannot tell this
        // grant from the student's own choice since.
    }
};
