<?php

declare(strict_types=1);

namespace App\Modules\Whiteboard\Http\Requests;

use App\Shared\Support\WorkspaceRules;

/**
 * File mode: every page of a PDF of this board at once. `screens` is each PDF
 * page's height in board pages, in order. The file is found through the board.
 */
class AddPdfPagesRequest extends LockRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            ...parent::rules(),
            'after' => ['nullable', 'uuid'],
            'file' => ['required', 'uuid', WorkspaceRules::exists('media_assets', 'uuid')],
            'name' => ['required', 'string', 'max:255'],
            'screens' => ['required', 'array', 'min:1', 'max:300'],
            'screens.*' => ['required', 'integer', 'min:1', 'max:20'],
        ];
    }

    /** @return list<int> */
    public function screens(): array
    {
        /** @var array<int, int|string> $screens */
        $screens = $this->validated('screens');

        return array_values(array_map('intval', $screens));
    }
}
