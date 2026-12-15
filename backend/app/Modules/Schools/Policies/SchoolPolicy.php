<?php

declare(strict_types=1);

namespace App\Modules\Schools\Policies;

use App\Models\User;
use Illuminate\Auth\Access\Response;
use Illuminate\Database\Eloquent\Model;

/**
 * `schools.manage` for everything, and no deletion at all (spec 041 · A3).
 *
 * ⚠️ A SCHOOL IS HIDDEN, NEVER DELETED. `student_profiles.school_id` names it
 * with no foreign key, so a deleted school is a student at a school nothing can
 * name. And because `Gate::before` waves the super admin past this refusal, the
 * screen repeats it (`getDeleteAuthorizationResponse()`,
 * `getDeleteAnyAuthorizationResponse()`, no delete action at all).
 */
class SchoolPolicy extends SchoolsCataloguePolicy
{
    public function delete(User $user, Model $record): Response
    {
        return self::neverDeleted();
    }

    public function deleteAny(User $user): Response
    {
        return self::neverDeleted();
    }

    public function forceDelete(User $user, Model $record): Response
    {
        return self::neverDeleted();
    }

    public function forceDeleteAny(User $user): Response
    {
        return self::neverDeleted();
    }

    public static function neverDeleted(): Response
    {
        return Response::deny('المدرسة تُخفى ولا تُحذف: ملفّات الطلاب تشير إليها.');
    }
}
