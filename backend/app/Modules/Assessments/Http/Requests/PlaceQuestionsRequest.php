<?php

declare(strict_types=1);

namespace App\Modules\Assessments\Http\Requests;

use App\Modules\Assessments\Support\QuestionPlacement;
use App\Modules\Tenancy\Support\Permissions;
use Illuminate\Foundation\Http\FormRequest;

class PlaceQuestionsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can(Permissions::QUESTIONS_MANAGE) ?? false;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            // Two pages of the bank screen at its largest.
            'questions' => ['required', 'array', 'max:100'],
            'questions.*' => ['required', 'uuid'],
            ...QuestionPlacement::rules(),
        ];
    }
}
