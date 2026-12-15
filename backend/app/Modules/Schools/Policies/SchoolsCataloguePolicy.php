<?php

declare(strict_types=1);

namespace App\Modules\Schools\Policies;

use App\Models\User;
use App\Modules\Tenancy\Support\Permissions;
use App\Policies\BasePolicy;
use Illuminate\Auth\Access\Response;
use Illuminate\Database\Eloquent\Model;

/**
 * Every ability on a Schools model asks `schools.manage` (spec 041 · research A3).
 *
 * ⚠️ EVERY METHOD FILAMENT ASKS IS SPELLED OUT, BECAUSE A MISSING ONE IS AN
 * «ALLOW». Filament v5's `get_authorization_response()` returns allow when the
 * policy or the METHOD is absent, `DeleteBulkAction` asks `deleteAny` alone,
 * and the panel admits finance and compliance officers — so one forgotten method
 * here is a screen they can write on. Each concrete policy inherits all eleven
 * and narrows only what it must.
 *
 * ⚠️ AND EACH MODEL IS BOUND WITH AN EXPLICIT `Gate::policy()` in
 * `SchoolsServiceProvider`: Laravel's guesser fails OPEN into «no policy
 * applies», which is how `taxonomy.manage` shipped guarding nothing.
 *
 * `Gate::before` waves the super admin past every method here; a refusal that
 * must bind them too (deleting a school) is repeated on the Filament screen.
 */
abstract class SchoolsCataloguePolicy extends BasePolicy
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

    public function delete(User $user, Model $record): Response
    {
        return $this->manage($user);
    }

    public function deleteAny(User $user): Response
    {
        return $this->manage($user);
    }

    public function forceDelete(User $user, Model $record): Response
    {
        return $this->manage($user);
    }

    public function forceDeleteAny(User $user): Response
    {
        return $this->manage($user);
    }

    public function restore(User $user, Model $record): Response
    {
        return $this->manage($user);
    }

    public function restoreAny(User $user): Response
    {
        return $this->manage($user);
    }

    public function reorder(User $user): Response
    {
        return $this->manage($user);
    }

    protected function manage(User $user): Response
    {
        return $user->can(Permissions::SCHOOLS_MANAGE)
            ? Response::allow()
            : Response::deny();
    }
}
