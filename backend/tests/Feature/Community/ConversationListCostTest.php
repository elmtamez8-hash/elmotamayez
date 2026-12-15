<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Community\Contracts\OnlineDirectory;
use App\Modules\Community\Models\AssistantAssignment;
use App\Modules\Community\Models\AssistantScope;
use App\Modules\Community\Models\Conversation;
use App\Modules\Community\Models\Message;
use App\Modules\Courses\Models\Course;
use App\Modules\Learning\Models\Enrollment;
use App\Modules\Tenancy\Support\Permissions;
use App\Modules\Tenancy\Support\Roles;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\PermissionRegistrar;

/*
| What the inbox and its green dots cost, at two sizes.
|
| ⚠️ A CONFINED ASSISTANT'S LIST IS THE ONE THAT GREW. The teacher's side lists
| every private thread in the workspace and then narrows it by
| `mayActOnStudent()`; for a confined reader that predicate read the student and
| their enrolments PER STUDENT — two queries a row, on a list the sidebar re-reads
| on every message. The list form, `scopedStudentIdsFor()`, answers the same
| question once per scoped course.
|
| ⚠️ AND THE DOTS ARE THE LIST'S OWN THREADS, NOT THE LIST'S DISPLAY. `/online`
| needs who is at the other end of each thread and nothing the screen draws — no
| last message, no photos, no ban stamps — but it must stay the SAME predicate
| (`docs/gotchas/community.md`), so the confined assistant's dots are asked
| about their own students only.
|
| Both halves assert the rows as well as the count: a cheaper list that lost
| its rows, or its `can_moderate`, would read as an improvement.
*/

final class AnsweringOnlineDirectory implements OnlineDirectory
{
    /** @var list<list<string>> */
    public array $asked = [];

    public function onlineAmong(array $userUuids): array
    {
        $this->asked[] = $userUuids;

        return $userUuids;
    }
}

beforeEach(function (): void {
    [$this->workspace, $this->owner] = $this->createWorkspaceWithOwner();
    $this->setCurrentWorkspace($this->workspace, $this->owner);
    app(PermissionRegistrar::class)->setPermissionsTeamId($this->workspace->getKey());

    $this->near = Course::factory()->published()->create(['workspace_id' => $this->workspace->getKey()]);
    $this->far = Course::factory()->published()->create(['workspace_id' => $this->workspace->getKey()]);

    $this->assistant = $this->addWorkspaceMember($this->workspace, Roles::ASSISTANT_TEACHER);
    $assignment = AssistantAssignment::factory()->create([
        'assistant_user_id' => $this->assistant->getKey(),
        'invited_by_user_id' => $this->owner->getKey(),
    ]);
    $this->assistant->givePermissionTo([Permissions::CHAT_REPLY, Permissions::CHAT_MODERATE]);
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    $this->assistant->unsetRelation('permissions');

    AssistantScope::factory()->create([
        'assistant_assignment_id' => $assignment->getKey(),
        'course_id' => $this->near->getKey(),
    ]);

    /** @var array<string, string> conversation uuid => student uuid */
    $this->threads = ['near' => [], 'far' => []];

    // One private thread with one line in it, for a new student of `$course`.
    $this->threadIn = function (Course $course, string $side): void {
        $this->setCurrentWorkspace($this->workspace, $this->owner);
        $student = $this->addWorkspaceMember($this->workspace, Roles::STUDENT);
        $this->createEnrollment($this->workspace, $course, $student);

        $thread = Conversation::factory()->create([
            'workspace_id' => $this->workspace->getKey(),
            'student_user_id' => $student->getKey(),
        ]);
        $line = Message::factory()->create([
            'workspace_id' => $this->workspace->getKey(),
            'conversation_id' => $thread->getKey(),
            'sender_user_id' => $student->getKey(),
        ]);
        $thread->forceFill(['last_message_id' => $line->getKey()])->save();

        $this->threads[$side][(string) $thread->uuid] = (string) $student->uuid;
    };

    $this->grow = function (int $each): void {
        for ($i = 0; $i < $each; $i++) {
            ($this->threadIn)($this->near, 'near');
            ($this->threadIn)($this->far, 'far');
        }
    };

    $this->as = function (User $reader): void {
        $this->setCurrentWorkspace($this->workspace, $reader);
        app()->forgetScopedInstances();
        Sanctum::actingAs($reader);
    };
});

it('lists a confined assistant\'s inbox at a cost that does not grow with its students', function (): void {
    ($this->grow)(1);
    // Warmed until steady (`docs/gotchas/testing.md`): two requests, not one.
    for ($warm = 0; $warm < 2; $warm++) {
        ($this->as)($this->assistant);
        $this->getJson('/api/v1/conversations')->assertOk();
    }

    ($this->as)($this->assistant);
    [$small, $smallResponse] = countingQueries(fn () => $this->getJson('/api/v1/conversations')->assertOk());

    ($this->grow)(5);
    ($this->as)($this->assistant);
    [$large, $largeResponse] = countingQueries(fn () => $this->getJson('/api/v1/conversations')->assertOk());

    expect($large)->toBe($small);

    // Their own students' threads only, every one of them moderatable.
    $listed = collect($largeResponse->json())->mapWithKeys(fn (array $row): array => [$row['uuid'] => $row['can_moderate']])->all();
    $near = array_keys($this->threads['near']);
    sort($near);
    $got = array_keys($listed);
    sort($got);

    expect($got)->toBe($near)
        ->and(array_unique(array_values($listed)))->toBe([true])
        ->and($smallResponse->json())->toHaveCount(1);
});

it('lists a confined assistant whose course has nobody in it as having no threads', function (): void {
    ($this->grow)(2);
    Enrollment::query()->withoutWorkspaceScope()->where('course_id', $this->near->getKey())->delete();

    ($this->as)($this->assistant);

    expect($this->getJson('/api/v1/conversations')->assertOk()->json())->toBe([]);
});

it('reads the green dots from the list\'s threads without reading what the list draws', function (): void {
    ($this->grow)(1);
    $directory = new AnsweringOnlineDirectory;

    $online = function () use ($directory) {
        app()->instance(OnlineDirectory::class, $directory);

        return $this->getJson('/api/v1/conversations/online')->assertOk();
    };

    for ($warm = 0; $warm < 2; $warm++) {
        ($this->as)($this->owner);
        $online();
    }

    ($this->as)($this->owner);
    [$small] = countingQueries($online);

    ($this->grow)(5);
    ($this->as)($this->owner);
    $log = [];
    [$large, $response] = countingQueries(function () use ($online, &$log) {
        $result = $online();
        $log = array_column(DB::getQueryLog(), 'query');

        return $result;
    });

    $all = [...array_keys($this->threads['near']), ...array_keys($this->threads['far'])];
    sort($all);
    $got = $response->json('online');
    sort($got);

    expect($large)->toBe($small)
        ->and($got)->toBe($all)
        // Nothing the screen draws: no last line, no ban stamps, no photos.
        ->and(array_values(array_filter($log, fn (string $sql): bool => preg_match('/from "(messages|moderation_actions|teacher_profiles|student_profiles)"/', $sql) === 1)))->toBe([]);
});

it('asks about a confined assistant\'s own students only', function (): void {
    ($this->grow)(2);
    $directory = new AnsweringOnlineDirectory;
    app()->instance(OnlineDirectory::class, $directory);

    ($this->as)($this->assistant);
    app()->instance(OnlineDirectory::class, $directory);

    $got = $this->getJson('/api/v1/conversations/online')->assertOk()->json('online');
    sort($got);
    $near = array_keys($this->threads['near']);
    sort($near);
    $asked = $directory->asked[0] ?? [];
    sort($asked);
    $nearStudents = array_values($this->threads['near']);
    sort($nearStudents);

    expect($got)->toBe($near)->and($asked)->toBe($nearStudents);
});
