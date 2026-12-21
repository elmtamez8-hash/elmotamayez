<?php

declare(strict_types=1);

use App\Modules\Community\Models\AssistantAssignment;
use App\Modules\Community\Models\AssistantScope;
use App\Modules\Community\Support\BackfillAssistantTeachers;
use App\Modules\Tenancy\Support\Roles;
use Illuminate\Support\Facades\DB;

// Spec 043, T011 — decision 2-ب: linked when the answer is unambiguous, else paused.

beforeEach(function (): void {
    [$this->workspace, $this->owner] = $this->createWorkspaceWithOwner();
    $this->setCurrentWorkspace($this->workspace, $this->owner);
});

function unlinkedAssistant(array $scopeCourseIds = [], bool $revoked = false): AssistantAssignment
{
    $assistant = test()->addWorkspaceMember(test()->workspace, Roles::ASSISTANT_TEACHER);
    $factory = AssistantAssignment::factory()->paused();
    $assignment = ($revoked ? $factory->revoked() : $factory)->create(['assistant_user_id' => $assistant->getKey()]);

    foreach ($scopeCourseIds as $courseId) {
        AssistantScope::factory()->create(['assistant_assignment_id' => $assignment->getKey(), 'course_id' => $courseId]);
    }

    return $assignment;
}

function linkedTo(AssistantAssignment $assignment): ?int
{
    $id = DB::table('assistant_assignments')->where('id', $assignment->getKey())->value('teacher_user_id');

    return $id === null ? null : (int) $id;
}

it('links to the single teacher, not counting an owner who teaches nothing', function (): void {
    [$teacher] = $this->addTeacher($this->workspace);
    $live = unlinkedAssistant();
    $revoked = unlinkedAssistant(revoked: true);

    app(BackfillAssistantTeachers::class)();

    expect(linkedTo($live))->toBe((int) $teacher->getKey())
        ->and(linkedTo($revoked))->toBe((int) $teacher->getKey())
        ->and(app(BackfillAssistantTeachers::class)())->toBe(0);
});

it('links by the scope when every scoped course has one teacher, and pauses a mix', function (): void {
    [$a, $courseA] = $this->addTeacher($this->workspace);
    [, $courseB] = $this->addTeacher($this->workspace);

    $onlyA = unlinkedAssistant([(int) $courseA->getKey()]);
    $mixed = unlinkedAssistant([(int) $courseA->getKey(), (int) $courseB->getKey()]);
    $unscoped = unlinkedAssistant();

    app(BackfillAssistantTeachers::class)();

    expect(linkedTo($onlyA))->toBe((int) $a->getKey())
        ->and(linkedTo($mixed))->toBeNull()
        ->and(linkedTo($unscoped))->toBeNull();
});
