<?php

declare(strict_types=1);

use App\Modules\Community\Models\AssistantAssignment;
use App\Modules\Courses\Models\Course;
use App\Modules\Tenancy\Actions\RemoveMember;
use App\Modules\Tenancy\Events\WorkspaceMemberRoleChanged;
use App\Modules\Tenancy\Support\Roles;
use App\Shared\Contracts\AssistantScopeDirectory;
use Illuminate\Support\Facades\DB;

// Spec 043, T012 / R9 — a leaver's courses go to «بلا مدرس», their assistants pause.

beforeEach(function (): void {
    [$this->workspace, $this->owner] = $this->createWorkspaceWithOwner();
    $this->setCurrentWorkspace($this->workspace, $this->owner);
    [$this->teacher, $this->course] = $this->addTeacher($this->workspace);

    $this->assistant = $this->addWorkspaceMember($this->workspace, Roles::ASSISTANT_TEACHER);
    $this->assignment = AssistantAssignment::factory()->forTeacher($this->teacher)->create(['assistant_user_id' => $this->assistant->getKey()]);
});

it('hands a removed teacher\'s courses (deleted ones too) to nobody and pauses their assistant', function (): void {
    $deleted = Course::factory()->create(['workspace_id' => $this->workspace->getKey(), 'created_by' => $this->teacher->getKey()]);
    $deleted->delete();

    app(RemoveMember::class)->handle($this->workspace, $this->teacher);

    expect(DB::table('courses')->whereIn('id', [$this->course->getKey(), $deleted->getKey()])->whereNotNull('teacher_user_id')->count())->toBe(0)
        ->and(DB::table('assistant_assignments')->where('id', $this->assignment->getKey())->value('teacher_user_id'))->toBeNull()
        ->and(app(AssistantScopeDirectory::class)->scopedCourseIdsFor($this->assistant, (int) $this->workspace->getKey()))->toBe([]);
});

it('hands over on a demotion and not on a move between teaching roles', function (): void {
    WorkspaceMemberRoleChanged::dispatch($this->workspace, $this->teacher, Roles::TEACHER, Roles::TENANT_OWNER);
    expect(DB::table('courses')->where('id', $this->course->getKey())->value('teacher_user_id'))->toBe($this->teacher->getKey());

    WorkspaceMemberRoleChanged::dispatch($this->workspace, $this->teacher, Roles::TEACHER, Roles::ASSISTANT_TEACHER);
    expect(DB::table('courses')->where('id', $this->course->getKey())->value('teacher_user_id'))->toBeNull();
});
