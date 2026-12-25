<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Community\Events\MessagePosted;
use App\Modules\Community\Models\AssistantAssignment;
use App\Modules\Community\Models\Conversation;
use App\Modules\Community\Support\BackfillConversationTeachers;
use App\Modules\Courses\Models\Course;
use App\Modules\Tenancy\Support\Permissions;
use App\Modules\Tenancy\Support\Roles;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

/*
| Spec 043 · FR-012a — a student has one private thread with each teacher of an
| academy, read by that teacher, their assistant and the owner, and nobody else.
*/

beforeEach(function (): void {
    [$this->workspace, $this->owner] = $this->createWorkspaceWithOwner();
    $this->setCurrentWorkspace($this->workspace, $this->owner);
    [$this->a, $this->courseA] = $this->addTeacher($this->workspace);
    [$this->b, $this->courseB] = $this->addTeacher($this->workspace);
    $this->shared = User::factory()->create();
    foreach ([$this->courseA, $this->courseB] as $course) {
        $this->createEnrollment($this->workspace, $course, $this->shared);
    }

    $this->helper = $this->addWorkspaceMember($this->workspace, Roles::ASSISTANT_TEACHER);
    $this->assignment = AssistantAssignment::factory()->create([
        'workspace_id' => $this->workspace->getKey(), 'assistant_user_id' => $this->helper->getKey(),
    ]);
    $this->assignment->forceFill(['teacher_user_id' => $this->a->getKey()])->save();
    $this->helper->givePermissionTo(Permissions::CHAT_REPLY);

    $this->as = function (User $reader): void {
        app()->forgetScopedInstances();
        Sanctum::actingAs($reader);
        $this->setCurrentWorkspace($this->workspace, $reader);
    };
    $this->write = function (User $by, array $extra = []): string {
        ($this->as)($by);

        return (string) $this->postJson('/api/v1/conversations', [
            'workspace' => $this->workspace->uuid, 'body' => 'سؤال '.fake()->unique()->word(), ...$extra,
        ])->assertCreated()->json('uuid');
    };
    $this->names = function (User $reader): array {
        ($this->as)($reader);

        return collect($this->getJson('/api/v1/conversations')->assertOk()->json())->pluck('counterparty_name')->sort()->values()->all();
    };
});

it('keeps one thread per teacher, and shows each to its own side only', function (): void {
    $withA = ($this->write)($this->shared, ['course' => (string) $this->courseA->uuid]);
    $withB = ($this->write)($this->shared, ['course' => (string) $this->courseB->uuid]);

    expect($withA)->not->toBe($withB)
        ->and(($this->write)($this->shared, ['course' => (string) $this->courseA->uuid]))->toBe($withA);

    foreach ([[$this->a, $withA, $withB], [$this->helper, $withA, $withB], [$this->b, $withB, $withA]] as [$reader, $mine, $other]) {
        ($this->as)($reader);
        $this->getJson("/api/v1/conversations/{$mine}/messages")->assertOk();
        $this->getJson("/api/v1/conversations/{$other}/messages")->assertNotFound();
        $this->postJson("/api/v1/conversations/{$other}/messages", ['body' => 'x'])->assertNotFound();
        expect(($this->names)($reader))->toBe([$this->shared->name]);
    }

    // The owner reads both and is told whose each is; the student is told which teacher.
    expect(($this->names)($this->owner))->toEqualCanonicalizing([
        "{$this->shared->name} — مع {$this->a->name}", "{$this->shared->name} — مع {$this->b->name}",
    ])->and(($this->names)($this->shared))->toEqualCanonicalizing([
        "{$this->a->name} ({$this->workspace->name})", "{$this->b->name} ({$this->workspace->name})",
    ]);
});

it('notifies the thread\'s own side, never the colleague who shares the student', function (): void {
    Event::fake([MessagePosted::class]);
    ($this->write)($this->shared, ['course' => (string) $this->courseA->uuid]);

    Event::assertDispatched(MessagePosted::class, function (MessagePosted $event): bool {
        $told = collect((array) $event)->first(fn (mixed $value): bool => is_array($value));
        expect($told)->toEqualCanonicalizing([(string) $this->a->uuid, (string) $this->helper->uuid, (string) $this->owner->uuid]);

        return true;
    });
});

it('files a staff message under the teacher who wrote it', function (): void {
    ($this->write)($this->b, ['student' => (string) $this->shared->uuid]);
    ($this->write)($this->helper, ['student' => (string) $this->shared->uuid]);

    expect(Conversation::query()->withoutWorkspaceScope()->pluck('teacher_user_id')->all())
        ->toEqualCanonicalizing([(int) $this->b->getKey(), (int) $this->a->getKey()]);
});

it('holds an assistant on some courses to the students of those courses', function (): void {
    $thread = ($this->write)($this->shared, ['course' => (string) $this->courseA->uuid]);
    $other = Course::factory()->create([
        'workspace_id' => $this->workspace->getKey(), 'teacher_user_id' => $this->a->getKey(),
    ]);
    $this->assignment->scopes()->create(['course_id' => $other->getKey()]);

    ($this->as)($this->helper);
    $this->getJson("/api/v1/conversations/{$thread}/messages")->assertNotFound();
    expect(($this->names)($this->helper))->toBe([]);
});

it('counts a student of one teacher as new to the other, and never to the owner', function (): void {
    $onlyA = User::factory()->create();
    $this->createEnrollment($this->workspace, $this->courseA, $onlyA);
    ($this->as)($onlyA);

    $ask = fn (string $course) => $this->getJson('/api/v1/conversations/contact-options?'.http_build_query([
        'workspace' => $this->workspace->uuid, 'course' => $course,
    ]))->assertOk()->json('data.options.0.is_subscriber');
    $unassigned = Course::factory()->create(['workspace_id' => $this->workspace->getKey()]);
    $unassigned->forceFill(['teacher_user_id' => null])->save();

    expect($ask((string) $this->courseA->uuid))->toBeTrue()
        ->and($ask((string) $this->courseB->uuid))->toBeFalse()
        ->and($ask((string) $unassigned->uuid))->toBeTrue();
});

it('gives old threads their teacher once, and refuses a second thread with the same one', function (): void {
    $onlyA = User::factory()->create();
    $this->createEnrollment($this->workspace, $this->courseA, $onlyA);
    $old = fn (User $student): int => (int) Conversation::factory()->create([
        'workspace_id' => $this->workspace->getKey(), 'student_user_id' => $student->getKey(),
    ])->getKey();
    [$single, $many] = [$old($onlyA), $old($this->shared)];
    DB::table('conversations')->update(['teacher_user_id' => null]);

    expect(app(BackfillConversationTeachers::class)())->toBe(2)
        ->and(app(BackfillConversationTeachers::class)())->toBe(0);
    $teachers = DB::table('conversations')->pluck('teacher_user_id', 'id');
    expect((int) $teachers[$single])->toBe((int) $this->a->getKey())
        ->and((int) $teachers[$many])->toBe((int) $this->owner->getKey());

    expect(fn () => $old($this->shared))->toThrow(UniqueConstraintViolationException::class);
});

it('places a thread the old release wrote, joining the owner\'s when every place is taken', function (): void {
    $onlyA = User::factory()->create();
    $this->createEnrollment($this->workspace, $this->courseA, $onlyA);
    $thread = fn (?int $teacher): int => (int) DB::table('conversations')->insertGetId([
        'uuid' => (string) Str::uuid(), 'workspace_id' => $this->workspace->getKey(), 'kind' => 'private',
        'student_user_id' => $onlyA->getKey(), 'teacher_user_id' => $teacher, 'created_at' => now(), 'updated_at' => now(),
    ]);
    $say = function (int $conversation) use ($onlyA): int {
        $id = (int) DB::table('messages')->insertGetId([
            'uuid' => (string) Str::uuid(), 'workspace_id' => $this->workspace->getKey(),
            'conversation_id' => $conversation, 'sender_user_id' => $onlyA->getKey(), 'body' => 'x', 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('conversations')->where('id', $conversation)->update(['last_message_id' => $id]);

        return $id;
    };

    $thread((int) $this->a->getKey());
    $late = $thread(null);
    $say($late);
    app(BackfillConversationTeachers::class)();
    expect((int) DB::table('conversations')->where('id', $late)->value('teacher_user_id'))->toBe((int) $this->owner->getKey());

    $later = $thread(null);
    $last = $say($later);
    app(BackfillConversationTeachers::class)();
    expect((int) DB::table('messages')->where('id', $last)->value('conversation_id'))->toBe($late)
        ->and((int) DB::table('conversations')->where('id', $late)->value('last_message_id'))->toBe($last)
        ->and(DB::table('conversations')->where('id', $later)->value('last_message_id'))->toBeNull()
        ->and(app(BackfillConversationTeachers::class)())->toBe(0);
});
