<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Courses\Models\Course;
use App\Modules\Payments\Actions\CountWithheldStudents;
use App\Modules\Payments\Actions\ManageExamModeWindow;
use App\Modules\Payments\Enums\BillingMode;
use App\Modules\Payments\Models\CreditBalance;
use App\Modules\Payments\Models\TermsConsent;
use App\Modules\Payments\Support\BillingSettings;
use App\Modules\Payments\Support\WithholdingReader;
use App\Modules\Tenancy\Models\Workspace;
use App\Modules\Tenancy\Support\Roles;
use App\Shared\Support\WorkspaceContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Event;

/*
| The withheld-students count walks only the balances that COULD be withheld.
|
| `CountWithheldStudents` used to hydrate and stamp every active balance of the
| workspace — every paying student on every dashboard load — to find the few in
| debt. It now skips, in SQL, the rows `isBlocked()` can never mark, and
| `stamp()` still decides every row it reads. These cases pin both halves:
| the count is exactly what stamping EVERY balance gives (the oracle below), and
| the rows walked are the candidates only.
*/

/** A student enrolled (active) in `$course` with a balance forced to the given state. */
function withheldCountRow(Workspace $workspace, Course $course, int $remaining, int $ceiling = 0, bool $consent = false): User
{
    $student = test()->addWorkspaceMember($workspace, Roles::STUDENT);
    test()->createEnrollment($workspace, $course, $student);

    billingBalance($workspace, $student, $course)
        ->forceFill(['remaining_credits' => $remaining, 'credit_limit_credits' => $ceiling])
        ->save();

    if ($consent) {
        TermsConsent::factory()->create([
            'user_id' => $student->getKey(),
            'student_user_id' => $student->getKey(),
        ]);
    }

    return $student;
}

/** The count, through the Action, under the workspace's own context. */
function withheldCountFor(Workspace $workspace): int
{
    return app(WorkspaceContext::class)->forWorkspace(
        $workspace,
        fn (): int => app(CountWithheldStudents::class)->handle($workspace),
    );
}

/** The oracle: stamp EVERY balance of the workspace, with no pre-filter at all. */
function withheldCountOracle(Workspace $workspace): int
{
    $balances = CreditBalance::query()
        ->withoutWorkspaceScope()
        ->where('workspace_id', $workspace->getKey())
        ->get();

    return app(WithholdingReader::class)->stamp($balances)
        ->filter(fn (CreditBalance $balance): bool => (bool) $balance->getAttribute('is_withheld'))
        ->pluck('student_user_id')
        ->unique()
        ->count();
}

it('counts the same people as stamping every balance, inside an exam window that remind-only workspaces still answer', function (): void {
    [$workspace, $owner] = $this->createWorkspaceWithOwner();
    app(BillingSettings::class)->save($workspace, [
        'mode' => BillingMode::ManualCollection->value,
        'zero_balance_behavior' => 'remind',
    ]);
    $course = billingCourse($workspace);

    // One credit and a ceiling, inside an exam window: the floor is zero and one
    // session still fits — never withheld, and never walked.
    withheldCountRow($workspace, $course, remaining: 1, ceiling: 3, consent: true);
    // Zero in a remind-only workspace: walked (it could be), and stamp() says no.
    withheldCountRow($workspace, $course, remaining: 0, ceiling: 3, consent: true);
    // In debt: withheld whatever the behaviour.
    withheldCountRow($workspace, $course, remaining: -1, ceiling: 3, consent: true);

    app(ManageExamModeWindow::class)->handle(
        $workspace->refresh(),
        CarbonImmutable::now()->subDay(),
        CarbonImmutable::now()->addDays(7),
        $owner,
    );

    expect(withheldCountFor($workspace))->toBe(1)
        ->and(withheldCountFor($workspace))->toBe(withheldCountOracle($workspace));
});

it('counts a zero balance in a workspace that blocks at zero', function (): void {
    [$workspace] = $this->createWorkspaceWithOwner();
    $course = billingCourse($workspace);

    // Prepaid (the default) blocks at zero.
    withheldCountRow($workspace, $course, remaining: 0);
    withheldCountRow($workspace, $course, remaining: 5);

    expect(withheldCountFor($workspace))->toBe(1)
        ->and(withheldCountFor($workspace))->toBe(withheldCountOracle($workspace));
});

it('agrees with stamp() on a positive balance whose ceiling is negative', function (): void {
    /*
    | The `credit_limit_credits < 0` arm of the pre-filter. The Action keeps the
    | ceiling at zero or above, but the column is signed, and `floorFor()` returns
    | `-credit_limit_credits` — POSITIVE for a negative ceiling — whenever the
    | consent is read as current. Today `stamp()` asks for consent only where the
    | ceiling is above zero, so this row's floor is zero and it is not withheld;
    | the arm keeps the row walked anyway, so the count stays right if that
    | shortcut ever changes. What is pinned is agreement with stamp().
    */
    [$workspace] = $this->createWorkspaceWithOwner();
    app(BillingSettings::class)->save($workspace, [
        'mode' => BillingMode::ManualCollection->value,
        'zero_balance_behavior' => 'block',
    ]);
    $course = billingCourse($workspace);

    withheldCountRow($workspace, $course, remaining: 1, ceiling: -2, consent: true);
    withheldCountRow($workspace, $course, remaining: 0, ceiling: 0);

    expect(withheldCountFor($workspace))->toBe(1)
        ->and(withheldCountFor($workspace))->toBe(withheldCountOracle($workspace));
});

it('hydrates only the balances that could be withheld', function (): void {
    [$workspace] = $this->createWorkspaceWithOwner();
    $course = billingCourse($workspace);

    foreach (range(1, 10) as $ignored) {
        withheldCountRow($workspace, $course, remaining: 4);
    }
    withheldCountRow($workspace, $course, remaining: 0);

    $hydrated = 0;
    Event::listen('eloquent.retrieved: '.CreditBalance::class, function () use (&$hydrated): void {
        $hydrated++;
    });

    expect(withheldCountFor($workspace))->toBe(1)
        // Before the pre-filter: 11 — every paying student, stamped to find one.
        ->and($hydrated)->toBe(1);
});
