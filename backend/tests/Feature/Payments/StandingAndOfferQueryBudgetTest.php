<?php

declare(strict_types=1);

use App\Modules\Courses\Enums\ContentStatus;
use App\Modules\Courses\Enums\LessonType;
use App\Modules\Courses\Models\Lesson;
use App\Modules\LiveSessions\Actions\BookSeat;
use App\Modules\LiveSessions\Contracts\BroadcastProviderInterface;
use App\Modules\LiveSessions\Jobs\CloseClassSessionJob;
use App\Modules\LiveSessions\Jobs\SendSessionReportsJob;
use App\Modules\LiveSessions\Models\SessionBooking;
use App\Modules\Tenancy\Support\Roles;
use App\Shared\Contracts\AccountStanding;
use App\Shared\Contracts\SessionContentAccess;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Tests\Support\FakeBroadcastProvider;

/*
| SAME PREDICATES, FEWER READS — on two hot single-course questions.
|
| 1. `AccountStanding::refusalFor()` is asked at every booking, again at the
|    room, and before every high-value file plays. It needs ONE balance — the
|    row keyed by (course, student) — and it used to read the account and then
|    hydrate every balance the student holds with every teacher to pick it.
|
| 2. `stampAll(withOffer: true)` already knows which rows are locked, and the
|    offer it builds for them asked `mayOpenSessionContent()` again: the same
|    three reads for an answer the caller was holding.
|
| Both payloads are asserted unchanged: the stamp and the openable set stay the
| one spelling, they are simply not asked twice.
*/

/** @return list<string> */
function standingOfferQueries(Closure $work): array
{
    $sql = [];
    DB::listen(static function ($query) use (&$sql): void {
        $sql[] = $query->sql;
    });

    $work();

    return $sql;
}

/** @param list<string> $sql */
function standingOfferCount(array $sql, string $needle): int
{
    return count(array_filter($sql, static fn (string $q): bool => str_contains($q, $needle)));
}

it('reads one balance row to answer one course, and answers it the same', function (): void {
    [$workspace, $owner] = $this->createWorkspaceWithOwner();
    $this->setCurrentWorkspace($workspace, $owner);

    $funded = courseWithRate((int) $workspace->getKey());
    $empty = courseWithRate((int) $workspace->getKey());
    $owing = courseWithRate((int) $workspace->getKey());
    $never = courseWithRate((int) $workspace->getKey());

    $student = $this->addWorkspaceMember($workspace, Roles::STUDENT);
    $this->setCurrentWorkspace($workspace, $owner);

    fundBooking($workspace, $student, $funded, 10);
    billingBalance($workspace, $student, $empty);
    consumeCredits(billingBalance($workspace, $student, $owing), 3);

    // Balances in more courses than the question is about: the old read
    // hydrated every one of them to pick one.
    foreach (range(1, 5) as $n) {
        fundBooking($workspace, $student, courseWithRate((int) $workspace->getKey()), 2);
    }

    $standing = app(AccountStanding::class);
    $answers = [];

    $sql = standingOfferQueries(function () use ($standing, $student, $funded, $empty, $owing, $never, &$answers): void {
        foreach ([$funded, $empty, $owing, $never] as $course) {
            $answers[] = $standing->refusalFor($student, (int) $course->getKey());
        }
    });

    expect($answers)->toBe([
        ['withheld' => false, 'credits_needed' => 0],
        ['withheld' => true, 'credits_needed' => 1],
        ['withheld' => true, 'credits_needed' => 4],
        ['withheld' => true, 'credits_needed' => 1],
    ]);

    // The account is never read: the balance carries the student itself.
    expect(standingOfferCount($sql, 'student_credit_accounts'))->toBe(0)
        // One balance read per question, four questions.
        ->and(standingOfferCount($sql, 'from "credit_balances"'))->toBe(4);
});

it('builds the offer of a locked session without re-asking whether it is open', function (): void {
    Queue::fake([CloseClassSessionJob::class, SendSessionReportsJob::class]);
    $this->app->instance(BroadcastProviderInterface::class, new FakeBroadcastProvider);

    [$workspace, $owner] = $this->createWorkspaceWithOwner();
    $this->setCurrentWorkspace($workspace, $owner);

    $course = courseWithRate((int) $workspace->getKey());
    $session = billableSession($workspace, $owner, $course, seatsTotal: 1);

    Lesson::factory()->create([
        'workspace_id' => $workspace->getKey(),
        'course_id' => $course->getKey(),
        'class_session_id' => $session->getKey(),
        'type' => LessonType::Video,
        'status' => ContentStatus::Published,
    ]);

    $student = $this->addWorkspaceMember($workspace, Roles::STUDENT);
    $this->createEnrollment($workspace, $course, $student);
    $this->setCurrentWorkspace($workspace, $owner);
    fundBooking($workspace, $student, $course);

    app(BookSeat::class)->handle($session->refresh(), $student);

    SessionBooking::query()->withoutWorkspaceScope()
        ->where('class_session_id', $session->getKey())
        ->update(['excused_at' => now(), 'excused_by_user_id' => $owner->getKey()]);

    $session->refresh()->forceFill(['billable_seats' => 1])->save();
    $session = deliverBillableSession($session->refresh(), $owner, []);

    $expected = app(SessionContentAccess::class)->unlockOfferFor($student, (int) $session->getKey());
    expect($expected)->not->toBeNull();

    Sanctum::actingAs($student);

    $response = null;
    $sql = standingOfferQueries(function () use (&$response, $session): void {
        $response = $this->getJson("/api/v1/class-sessions/{$session->uuid}");
    });

    $response->assertOk()
        ->assertJsonPath('content_locked', true)
        ->assertJsonPath('content_offer', json_decode((string) json_encode($expected), true));

    // The openable set is read once — by `stampAll()` — and the offer trusts it.
    expect(standingOfferCount($sql, 'from "session_unlocks"'))->toBe(1);
});

it('answers an unbooked upcoming session with no offer, reading the openable set once', function (): void {
    [$workspace, $owner] = $this->createWorkspaceWithOwner();
    $this->setCurrentWorkspace($workspace, $owner);

    $course = courseWithRate((int) $workspace->getKey());
    $session = billableSession($workspace, $owner, $course, seatsTotal: 1);

    $student = $this->addWorkspaceMember($workspace, Roles::STUDENT);
    $this->createEnrollment($workspace, $course, $student);
    $this->setCurrentWorkspace($workspace, $owner);

    Sanctum::actingAs($student);

    $response = null;
    $sql = standingOfferQueries(function () use (&$response, $session): void {
        $response = $this->getJson("/api/v1/class-sessions/{$session->uuid}");
    });

    // Never delivered: locked, and nothing to sell — the same answer as before.
    $response->assertOk()
        ->assertJsonPath('content_locked', true)
        ->assertJsonPath('content_offer', null);

    expect(standingOfferCount($sql, 'from "session_unlocks"'))->toBe(1);
});
