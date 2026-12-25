<?php

declare(strict_types=1);

namespace App\Modules\Community\Actions;

use App\Modules\Community\Models\AssistantAssignment;
use App\Modules\Courses\Models\Course;
use App\Shared\Actions\Action;
use Illuminate\Database\Eloquent\Collection;

/**
 * The teacher's team, as it stands.
 *
 * ⚠️ THE WITHDRAWN ARE INCLUDED, and the screen says so rather than hiding them.
 * A row that vanishes is a row nobody can ask about, and «who marked this paper
 * in March» is a question a teacher asks about somebody who has left (FR-009).
 *
 * ⚠️ AND BOTH RELATIONS ARE EAGER-LOADED. A Resource runs once per row, so the
 * assistant's name and their course list are an N+1 by construction — the defect
 * `ClassSessionResource` shipped and `QueryBudgetTest` exists to stop.
 */
class ListAssistants extends Action
{
    /**
     * What every reader of an assignment's Resource eager-loads — one list,
     * because the index and the scope write each spelled it, and a second
     * spelling is how one of them drops `creator` and turns the course chips
     * into an N+1.
     *
     * @var list<string>
     */
    public const RELATIONS = [
        'assistant:id,uuid,first_name,last_name',
        'teacher:id,uuid,first_name,last_name',
        'scopes.course:id,uuid,workspace_id,title,cover_path,status,created_by,teacher_profile_id',
        'scopes.course.creator:id,first_name,last_name',
        // The course's TEACHER (2026-09-30) — see `AssistantCourseResource`.
        'scopes.course.teacherProfile:id,user_id',
        'scopes.course.teacherProfile.user:id,first_name,last_name',
    ];

    /** @return Collection<int, AssistantAssignment> */
    public function handle(int $workspaceId): Collection
    {
        $assignments = AssistantAssignment::query()
            ->withoutWorkspaceScope()
            ->where('workspace_id', $workspaceId)
            ->with(self::RELATIONS)
            ->orderBy('id')
            ->get();

        // «Who teaches it» for every course chip at once — see `AssistantCourseResource`.
        Course::primeCreatorTeaches($assignments->flatMap->scopes->map->course->filter());

        return $assignments;
    }
}
