<?php

declare(strict_types=1);

/*
| Schools routes — spec 041.
|
| Auto-prefixed `/api/v1` with the `api` middleware group by
| `App\Shared\Modules\Module::registerRoutes()`.
*/

use App\Modules\Schools\Http\Controllers\BooksController;
use App\Modules\Schools\Http\Controllers\SignupSchoolsController;
use App\Modules\Schools\Http\Controllers\TeacherSchoolsController;
use Illuminate\Support\Facades\Route;

/*
| The signup picker (US1) — public, no token, no parameters, behind the same
| `throttle:public` limiter as `/signup/school-years` beside it.
*/
Route::middleware('throttle:public')
    ->get('/signup/schools', SignupSchoolsController::class)
    ->name('signup.schools');

/*
| «كتبي» (US2). Every refusal on the file and report doors is one 404
| (research A11), answered by `BooksController`.
*/
Route::middleware('auth:sanctum')->group(function (): void {
    Route::get('/books', [BooksController::class, 'index'])->name('books.index');
    // US6: a guardian's view of one child (`?student=`), the same payload.
    Route::get('/books/child', [BooksController::class, 'child'])->name('books.child');

    // PDF.js reads a book in RANGES — one request per chunk while the reader
    // scrolls — so the file has its own generous limiter and drops the `api`
    // group's floor, which runs first and would cap it (the `whiteboard-files`
    // and `chat-media` shape, `http-and-security.md`).
    Route::get('/books/{book}/file', [BooksController::class, 'file'])
        ->middleware('throttle:books-files')
        ->withoutMiddleware('throttle:api')
        ->name('books.file');

    Route::post('/books/links/{link}/report', [BooksController::class, 'report'])->name('books.links.report');

    // US7: «مدارسي» — the teacher's own schools, editable under review too.
    Route::get('/teacher/schools', [TeacherSchoolsController::class, 'show'])->name('teacher.schools.show');
    Route::put('/teacher/schools', [TeacherSchoolsController::class, 'update'])->name('teacher.schools.update');
});
