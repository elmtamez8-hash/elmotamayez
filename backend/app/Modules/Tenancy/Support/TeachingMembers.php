<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Support;

use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/** Who teaches in an academy — the one predicate behind «which teacher?». */
final class TeachingMembers
{
    /** @return Builder<User> */
    public static function query(int $workspaceId): Builder
    {
        return User::query()->whereIn('id', DB::table('workspace_members')
            ->select('user_id')
            ->where('workspace_id', $workspaceId)
            ->whereIn('role', [Roles::TENANT_OWNER, Roles::TEACHER]));
    }

    /** @return list<array{uuid: string, name: string}> */
    public static function options(int $workspaceId): array
    {
        return array_values(self::query($workspaceId)
            ->orderBy('id')
            ->get(['id', 'uuid', 'first_name', 'last_name'])
            ->map(fn (User $teacher): array => ['uuid' => (string) $teacher->uuid, 'name' => $teacher->name])
            ->all());
    }
}
