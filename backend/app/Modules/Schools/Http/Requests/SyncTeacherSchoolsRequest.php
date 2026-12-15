<?php

declare(strict_types=1);

namespace App\Modules\Schools\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * `PUT /teacher/schools` (spec 041 · US7 · T065).
 *
 * ⚠️ NO `exists` RULE: a hidden school the teacher is already linked to is a
 * valid answer, and only `SyncTeacherSchools` knows which those are.
 */
class SyncTeacherSchoolsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            // `present`, so `[]` («remove all my schools») is accepted and a
            // missing key is not read as one.
            'school_uuids' => ['present', 'array', 'max:50'],
            'school_uuids.*' => ['required', 'string', 'uuid'],
        ];
    }

    /** @return list<string> */
    public function schoolUuids(): array
    {
        /** @var array<int, string> $uuids */
        $uuids = $this->validated('school_uuids', []);

        return array_values(array_map('strval', $uuids));
    }
}
