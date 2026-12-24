<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The students who came of age before `TransferDataOwnershipJob` began ending the
 * guardian's authority over their data. It never looks at them again: the stamp
 * is what it filters on.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('parent_student_relations as r')
            ->join('student_profiles as p', 'p.user_id', '=', 'r.student_user_id')
            ->whereNotNull('p.ownership_transferred_at')
            ->select('r.id', 'r.permissions', 'r.created_at', 'p.date_of_birth')
            ->chunkById(500, function ($rows): void {
                foreach ($rows as $row) {
                    $adultOn = date('Y-m-d', (int) strtotime($row->date_of_birth.' +18 years'));

                    // A link made after the birthday is the adult's own decision.
                    if ($row->date_of_birth === null || $row->created_at >= $adultOn) {
                        continue;
                    }

                    $permissions = json_decode((string) $row->permissions, true);
                    $permissions = is_array($permissions) ? $permissions : [];

                    DB::table('parent_student_relations')->where('id', $row->id)->update([
                        'permissions' => json_encode(array_values(array_diff($permissions, ['data_rights']))),
                    ]);
                }
            }, 'r.id', 'id');
    }

    public function down(): void
    {
        // Left in place: a rollback cannot tell who held it.
    }
};
