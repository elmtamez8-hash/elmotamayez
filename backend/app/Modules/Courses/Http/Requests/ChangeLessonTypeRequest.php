<?php

declare(strict_types=1);

namespace App\Modules\Courses\Http\Requests;

use App\Modules\Courses\Enums\LessonType;
use Illuminate\Auth\Access\Response;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class ChangeLessonTypeRequest extends FormRequest
{
    public function authorize(): bool|Response
    {
        return Gate::inspect('manageLessons', $this->route('course'));
    }

    /**
     * `type` alone. What the change discards is decided from the stored row, not
     * from anything the client sends alongside — a payload that could also carry
     * the new content would let one request change the type AND write the field
     * the type change was meant to clear.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'type' => ['required', Rule::enum(LessonType::class)],
        ];
    }
}
