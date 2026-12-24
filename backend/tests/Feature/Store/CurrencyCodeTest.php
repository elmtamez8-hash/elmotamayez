<?php

declare(strict_types=1);

use App\Modules\Courses\Http\Requests\CreateCourseRequest;
use App\Modules\Courses\Http\Requests\UpdateCourseRequest;
use App\Modules\Marketplace\Http\Requests\TeacherStepFourRequest;
use App\Modules\Store\Http\Requests\SaveStoreItemRequest;
use Illuminate\Support\Facades\Validator;

/*
| `Intl.NumberFormat` throws on a code that is not three letters, and each of
| these four is drawn on a public page — one row took the page down for everybody.
*/
it('takes a currency the platform knows and nothing else', function (string $request): void {
    $rules = ['currency' => (new $request)->rules()['currency']];

    foreach (['1$%', 'ZZZ'] as $code) {
        expect(Validator::make(['currency' => $code], $rules)->fails())->toBeTrue();
    }

    expect(Validator::make(['currency' => 'QAR'], $rules)->passes())->toBeTrue();
})->with([SaveStoreItemRequest::class, CreateCourseRequest::class, UpdateCourseRequest::class, TeacherStepFourRequest::class]);
