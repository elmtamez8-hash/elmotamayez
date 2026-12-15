<?php

declare(strict_types=1);

use App\Modules\Community\Events\MessagePosted;
use App\Modules\Community\Listeners\NotifyOfflineRecipient;
use App\Modules\Community\Models\Conversation;
use App\Modules\Courses\Models\Course;
use App\Modules\Notifications\Models\Notification;
use App\Modules\Tenancy\Support\Roles;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Laravel\Sanctum\Sanctum;

/*
| `MessagePosted` travels through the queue twice for every chat line — once as
| the broadcast job, once as `NotifyOfflineRecipient`. Both read three scalars
| off the message (its uuid, its sender, its workspace), so the event carries
| those scalars rather than the model: a model on the event is a `SELECT` on
| `messages`, the largest community table, in each job only to restore it.
|
| ⚠️ The frame is still the TWO identifiers (`docs/gotchas/community.md`) —
| asserted here as well, because a scalar event is exactly where somebody adds
| «just the body» next.
*/

it('restores no message row when the queued event is unpacked and handled', function (): void {
    [$workspace, $teacher] = $this->createWorkspaceWithOwner();
    $this->setCurrentWorkspace($workspace, $teacher);

    $course = Course::factory()->create(['workspace_id' => $workspace->getKey()]);
    $student = $this->addWorkspaceMember($workspace, Roles::STUDENT);
    $this->createEnrollment($workspace, $course, $student);

    $conversation = Conversation::query()->create([
        'workspace_id' => $workspace->getKey(),
        'kind' => 'private',
        'student_user_id' => $student->getKey(),
    ]);

    Event::fake([MessagePosted::class]);
    Sanctum::actingAs($student);

    $sent = $this->postJson("/api/v1/conversations/{$conversation->uuid}/messages", ['body' => 'سؤال'])
        ->assertCreated();

    /** @var MessagePosted|null $event */
    $event = null;
    Event::assertDispatched(MessagePosted::class, function (MessagePosted $posted) use (&$event): bool {
        $event = $posted;

        return true;
    });

    expect($event)->not->toBeNull();

    $messageReads = 0;
    DB::listen(function (QueryExecuted $query) use (&$messageReads): void {
        if (str_starts_with(strtolower($query->sql), 'select') && str_contains($query->sql, 'from "messages"')) {
            $messageReads++;
        }
    });

    // What a worker does: unpack the payload, then run the job.
    /** @var MessagePosted $onWorker */
    $onWorker = unserialize(serialize($event));
    $payload = $onWorker->broadcastWith();
    app(NotifyOfflineRecipient::class)->handle($onWorker);

    expect($messageReads)->toBe(0)
        ->and($payload)->toBe([
            'message_uuid' => $sent->json('uuid'),
            'conversation_uuid' => (string) $conversation->uuid,
        ])
        // The teacher's side was still told, by the sender's name, in the
        // conversation's workspace.
        ->and(Notification::query()->withoutGlobalScopes()
            ->where('recipient_user_id', $teacher->getKey())
            ->where('workspace_id', $workspace->getKey())
            ->exists())->toBeTrue();
});
