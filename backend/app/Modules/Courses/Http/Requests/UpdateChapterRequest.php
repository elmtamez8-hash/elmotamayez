<?php

declare(strict_types=1);

namespace App\Modules\Courses\Http\Requests;

use Illuminate\Auth\Access\Response;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

class UpdateChapterRequest extends FormRequest
{
    public function authorize(): bool|Response
    {
        return Gate::inspect('manageLessons', $this->route('course'));
    }

    /**
     * Renaming only — see StoreSectionRequest for why position is not writable
     * through the ordinary update path.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'title' => ['required', 'string', 'max:255'],
        ];
    }
}
