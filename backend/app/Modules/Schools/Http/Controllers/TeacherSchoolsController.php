<?php

declare(strict_types=1);

namespace App\Modules\Schools\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Schools\Actions\SyncTeacherSchools;
use App\Modules\Schools\Http\Requests\SyncTeacherSchoolsRequest;
use App\Modules\Schools\Support\BookShelf;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * «مدارسي» on the teacher's profile (spec 041 · US7 · T065). No route
 * parameter: the profile is the caller's own, so there is no ownership check
 * to forget. An account with no teacher profile is refused 403 (contracts).
 */
class TeacherSchoolsController extends Controller
{
    public function show(Request $request, BookShelf $shelf): JsonResponse
    {
        $profile = $shelf->teacherProfileOf($this->currentUser($request), approvedOnly: false);

        abort_if($profile === null, 403, 'لا يوجد ملف مدرّس لهذا الحساب.');

        return response()->json(['data' => SyncTeacherSchools::listFor((int) $profile->getKey())]);
    }

    public function update(SyncTeacherSchoolsRequest $request, SyncTeacherSchools $action): JsonResponse
    {
        return response()->json([
            'data' => $action->handle($this->currentUser($request), $request->schoolUuids()),
        ]);
    }
}
