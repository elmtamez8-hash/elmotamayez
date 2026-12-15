<?php

declare(strict_types=1);

namespace App\Modules\Schools\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Schools\Actions\Public\ListSignupSchools;
use Illuminate\Http\JsonResponse;

/**
 * `GET /signup/schools` — the school picker's list, before there is an account
 * (spec 041 · T018). No parameters, for the reason `SignupTaxonomyController`
 * gives: the answer is the catalogue, and a parameter would be a second cache
 * dimension and a way for the screen and the door to drift apart.
 */
class SignupSchoolsController extends Controller
{
    public function __invoke(ListSignupSchools $action): JsonResponse
    {
        return response()->json($action->handle());
    }
}
