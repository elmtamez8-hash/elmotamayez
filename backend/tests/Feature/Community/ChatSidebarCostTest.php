<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Community\Events\MessagePosted;
use App\Modules\Community\Listeners\NotifyOfflineRecipient;
use App\Modules\Community\Models\Conversation;
use App\Modules\Community\Models\Message;
use App\Modules\Courses\Models\Course;
use App\Modules\Learning\Actions\JoinCohort;
use App\Modules\Tenancy\Models\Workspace;
use App\Modules\Tenancy\Support\Roles;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Events\CallQueuedListener;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/*
| What the /messages sidebar costs per line written.
|
| ⚠️ THE LIST CARRIES A PREVIEW, AND THE THREAD CARRIES THE MESSAGE. The sidebar
| draws the newest line of each of up to two hundred threads on one truncated
| line, and re-reads the whole list on every frame — so a full 4000-character
| body per row was hundreds of kilobytes for nothing the reader can see. The
| thread's own read still answers every character.
|
| ⚠️ AND A PUBLIC ROOM QUEUES NO NOTIFICATION JOB. It tells nobody by design
| (`PostMessage::announce()`), so the queued listener used to restore the
| message, read the sender and run `whereIn('uuid', [])` on a worker, once per
| line of a class chat, to loop over nothing.
*/

/** @return array{0: Workspace, 1: User, 2: User, 3: Conversation} */
function sidebarPrivateThread(): array
{
    /** @var TestCase $test */
    $test = test();

    [$workspace, $teacher] = $test->createWorkspaceWithOwner();
    $test->setCurrentWorkspace($workspace, $teacher);

    $course = Course::factory()->create(['workspace_id' => $workspace->getKey()]);
    $student = $test->addWorkspaceMember($workspace, Roles::STUDENT);
    $test->createEnrollment($workspace, $course, $student);

    $conversation = Conversation::query()->create([
        'workspace_id' => $workspace->getKey(),
        'kind' => 'private',
        'student_user_id' => $student->getKey(),
    ]);

    return [$workspace, $teacher, $student, $conversation];
}

it('previews a long last message on the list and still serves the whole of it in the thread', function (): void {
    [$workspace, $teacher, $student, $conversation] = sidebarPrivateThread();

    $long = str_repeat('أ', 3990).' نهاية';

    Sanctum::actingAs($student);
    $this->postJson("/api/v1/conversations/{$conversation->uuid}/messages", ['body' => $long])->assertCreated();

    $this->setCurrentWorkspace($workspace, $teacher);
    Sanctum::actingAs($teacher);

    $preview = (string) $this->getJson('/api/v1/conversations')->assertOk()->json('0.last_message.body');

    expect(mb_strlen($preview))->toBeLessThanOrEqual(141)
        ->and($preview)->toStartWith('أأأأ');

    $messages = $this->getJson("/api/v1/conversations/{$conversation->uuid}/messages")->assertOk()->json();

    expect($messages[0]['body'])->toBe($long);
});

it('keeps a short last message whole on the list', function (): void {
    [$workspace, $teacher, $student, $conversation] = sidebarPrivateThread();

    Sanctum::actingAs($student);
    $this->postJson("/api/v1/conversations/{$conversation->uuid}/messages", ['body' => 'سؤال قصير'])->assertCreated();

    $this->setCurrentWorkspace($workspace, $teacher);
    Sanctum::actingAs($teacher);

    expect($this->getJson('/api/v1/conversations')->assertOk()->json('0.last_message.body'))->toBe('سؤال قصير');
});

it('queues the offline notification for a private thread', function (): void {
    [, , $student, $conversation] = sidebarPrivateThread();

    Queue::fake([CallQueuedListener::class]);

    Sanctum::actingAs($student);
    $this->postJson("/api/v1/conversations/{$conversation->uuid}/messages", ['body' => 'هل من جديد؟'])->assertCreated();

    Queue::assertPushed(CallQueuedListener::class, fn (CallQueuedListener $job): bool => $job->class === NotifyOfflineRecipient::class);
});

it('queues no offline notification for a line in a public room, which tells nobody', function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);

    $fx = cohortFixture();
    $this->asGuest();
    app(JoinCohort::class)->handle($fx['a'], $fx['student']);

    Queue::fake([CallQueuedListener::class]);

    Sanctum::actingAs($fx['student']);
    $room = $this->getJson('/api/v1/cohorts/'.$fx['a']->uuid.'/chat')->assertOk()->json();

    $this->postJson('/api/v1/conversations/'.$room['uuid'].'/messages', ['body' => 'تمام'])->assertCreated();

    Queue::assertNotPushed(CallQueuedListener::class, fn (CallQueuedListener $job): bool => $job->class === NotifyOfflineRecipient::class);
});

it('reads nothing when a job for a room with nobody to tell is already on the queue', function (): void {
    [, , $student, $conversation] = sidebarPrivateThread();

    $message = Message::factory()->create([
        'workspace_id' => $conversation->workspace_id,
        'conversation_id' => $conversation->getKey(),
        'sender_user_id' => $student->getKey(),
    ]);

    $listener = app(NotifyOfflineRecipient::class);

    [$queries] = countingQueries(fn () => $listener->handle(new MessagePosted($message, (string) $conversation->uuid, [])));

    expect($listener->shouldQueue(new MessagePosted($message, (string) $conversation->uuid, [])))->toBeFalse()
        ->and($listener->shouldQueue(new MessagePosted($message, (string) $conversation->uuid, ['u-1'])))->toBeTrue()
        ->and($queries)->toBe(0);
});

it('says nothing of a hidden message on the list', function (): void {
    [$workspace, $teacher, $student, $conversation] = sidebarPrivateThread();

    Sanctum::actingAs($student);
    $this->postJson("/api/v1/conversations/{$conversation->uuid}/messages", ['body' => 'كلام مسحوب'])->assertCreated();
    Message::query()->withoutWorkspaceScope()->where('conversation_id', $conversation->getKey())->update(['hidden_at' => now()]);

    $this->setCurrentWorkspace($workspace, $teacher);
    Sanctum::actingAs($teacher);

    $last = $this->getJson('/api/v1/conversations')->assertOk()->json('0.last_message');

    expect($last['body'])->toBe('رسالة محذوفة')->and($last['sender_name'])->toBeNull();
});
