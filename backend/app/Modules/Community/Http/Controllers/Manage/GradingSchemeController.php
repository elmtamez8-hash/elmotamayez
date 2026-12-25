<?php

declare(strict_types=1);

namespace App\Modules\Community\Http\Controllers\Manage;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Community\Actions\SaveGradingScheme;
use App\Modules\Community\Data\GradingSchemeData;
use App\Modules\Community\Http\Requests\SaveGradingSchemeRequest;
use App\Modules\Community\Models\GradingScheme;
use App\Shared\Contracts\AssistantScopeDirectory;
use App\Shared\Support\WorkspaceContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class GradingSchemeController extends Controller
{
    /** @return array<int, array<string, mixed>> */
    public function index(Request $request): array
    {
        abort_if($request->user()?->cannot('manage', GradingScheme::class) ?? true, 403);

        $workspaceId = app(WorkspaceContext::class)->id();
        $reader = $this->currentUser($request);
        $directory = app(AssistantScopeDirectory::class);
        $scoped = $workspaceId === null ? null : $directory->scopedCourseIdsFor($reader, $workspaceId);
        $names = User::query()->whereIn('id', GradingScheme::query()->select('teacher_user_id'))->get(['id', 'first_name', 'last_name'])->keyBy('id');

        return GradingScheme::query()
            // Their own courses, and the academy's default, which grades them too.
            ->when($scoped !== null, fn ($query) => $query->whereIn('course_id', [GradingScheme::ALL_COURSES, ...($scoped ?? [])])
                ->whereIn('teacher_user_id', [GradingScheme::ACADEMY, $directory->linkedTeacherOf($reader, (int) $workspaceId) ?? (int) $reader->getKey()]))
            ->latest('period_end')
            ->get()
            ->map(fn (GradingScheme $scheme): array => [
                'uuid' => $scheme->uuid,
                'course_id' => $scheme->course_id,
                // Null: the academy's own, which grades whoever set none.
                'teacher_name' => $names->get($scheme->teacher_user_id)?->name,
                'period_start' => $scheme->period_start->toDateString(),
                'period_end' => $scheme->period_end->toDateString(),
                'weights' => $scheme->weights,
            ])
            ->all();
    }

    public function store(SaveGradingSchemeRequest $request, SaveGradingScheme $action): JsonResponse
    {
        $scheme = $action->handle($this->currentUser($request), GradingSchemeData::fromArray($request->validated()));

        return response()->json([
            'uuid' => $scheme->uuid,
            'period_start' => $scheme->period_start->toDateString(),
            'period_end' => $scheme->period_end->toDateString(),
            'weights' => $scheme->weights,
        ], 201);
    }
}
