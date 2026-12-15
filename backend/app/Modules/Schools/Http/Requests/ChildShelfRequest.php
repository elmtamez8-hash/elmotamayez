<?php

declare(strict_types=1);

namespace App\Modules\Schools\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * `GET /books/child?student=` (spec 041 · US6 · T060).
 *
 * ⚠️ NO `exists` RULE. «No such account» must read exactly like «not your
 * child» (research A11) — a 422 naming a missing uuid would confirm which uuids
 * are students. `BookShelf::forChild()` answers both with the one 404.
 */
class ChildShelfRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'student' => ['required', 'string', 'max:64'],
        ];
    }

    public function studentUuid(): string
    {
        return (string) $this->validated('student');
    }
}
