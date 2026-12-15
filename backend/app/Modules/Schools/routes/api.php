<?php

declare(strict_types=1);

/*
| Schools routes — spec 041.
|
| Auto-prefixed `/api/v1` with the `api` middleware group by
| `App\Shared\Modules\Module::registerRoutes()`.
|
| `/books` arrives with US2 and `/teacher/schools` with US7
| (specs/041-school-books/tasks.md).
*/

use App\Modules\Schools\Http\Controllers\SignupSchoolsController;
use Illuminate\Support\Facades\Route;

/*
| The signup picker (US1) — public, no token, no parameters, behind the same
| `throttle:public` limiter as `/signup/school-years` beside it.
*/
Route::middleware('throttle:public')
    ->get('/signup/schools', SignupSchoolsController::class)
    ->name('signup.schools');
