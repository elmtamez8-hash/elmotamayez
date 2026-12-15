<?php

declare(strict_types=1);

namespace App\Modules\Marketplace\Policies;

use App\Models\User;
use App\Modules\Tenancy\Support\Permissions;
use App\Policies\BasePolicy;
use Illuminate\Auth\Access\Response;
use Illuminate\Database\Eloquent\Model;

/**
 * Who may write a school-year track (spec 041 · research A3).
 *
 * ⚠️ ITS OWN POLICY, NOT {@see TaxonomyPolicy}. That one has no `deleteAny`,
 * and Filament v5 reads a missing policy METHOD as «allow» — so a bulk delete on
 * a tracks relation manager would reach no refusal at all. Every method is
 * spelled out here for that reason.
 *
 * ⚠️ `schools.manage`, NOT `taxonomy.manage` (research R2): the tracks exist
 * for the schools feature and are edited beside the school links that name them.
 * Both are platform permissions no workspace role holds.
 *
 * ⚠️ AND `delete` REFUSES EVERYONE HERE, BUT NOT THE SUPER ADMIN IN PRACTICE.
 * `Gate::before` waves a super admin past every policy method, so the refusal
 * that actually binds them is repeated on the Filament screen
 * (`getDeleteAuthorizationResponse()` · `getDeleteAnyAuthorizationResponse()`).
 * A track is never deleted: `student_profiles.school_year_track_id` names it with
 * no foreign key, and `is_active` retires it instead.
 */
class SchoolYearTrackPolicy extends BasePolicy
{
    public function viewAny(User $user): Response
    {
        return $this->manage($user);
    }

    public function view(User $user, Model $record): Response
    {
        return $this->manage($user);
    }

    public function create(User $user): Response
    {
        return $this->manage($user);
    }

    public function update(User $user, Model $record): Response
    {
        return $this->manage($user);
    }

    public function reorder(User $user): Response
    {
        return $this->manage($user);
    }

    public function delete(User $user, Model $record): Response
    {
        return $this->neverDeleted();
    }

    public function deleteAny(User $user): Response
    {
        return $this->neverDeleted();
    }

    public function forceDelete(User $user, Model $record): Response
    {
        return $this->neverDeleted();
    }

    public function forceDeleteAny(User $user): Response
    {
        return $this->neverDeleted();
    }

    public function restore(User $user, Model $record): Response
    {
        return $this->manage($user);
    }

    public function restoreAny(User $user): Response
    {
        return $this->manage($user);
    }

    private function manage(User $user): Response
    {
        return $user->can(Permissions::SCHOOLS_MANAGE)
            ? Response::allow()
            : Response::deny();
    }

    private function neverDeleted(): Response
    {
        return Response::deny('المسار يُعطَّل ولا يُحذف: ملفّات الطلاب ولينكات المدارس تشير إليه.');
    }
}
