<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Learning\Models\Cohort;
use App\Modules\LiveSessions\Enums\ClassSessionType;
use App\Modules\LiveSessions\Models\ClassSession;
use App\Modules\Payments\Enums\PlanCoverage;
use App\Modules\Payments\Models\Order;
use App\Modules\Payments\Models\Plan;
use App\Modules\Payments\Models\Subscription;
use App\Modules\Payments\Support\SubscriptionEligibility;
use App\Shared\Contracts\SubscriptionDirectory;

/*
| A group priced apart is paid for with its own plan or per session (owner
| decision 2026-12-24). Every reader is asked together: the seat, the charge and
| the teacher's pay disagreeing is money nobody can explain.
*/
beforeEach(function (): void {
    $this->travelTo('2027-01-10 12:00:00');

    [$this->workspace, $this->owner] = $this->createWorkspaceWithOwner();
    $this->setCurrentWorkspace($this->workspace, $this->owner);
    $this->course = courseWithRate((int) $this->workspace->getKey());
    $this->student = User::factory()->create(['last_workspace_id' => null]);

    $this->sessionOf = function (string $name): ClassSession {
        $cohort = Cohort::factory()->create([
            'workspace_id' => $this->workspace->getKey(),
            'course_id' => $this->course->getKey(),
            'name' => $name,
        ]);

        return ClassSession::factory()->create([
            'workspace_id' => $this->workspace->getKey(),
            'teacher_profile_id' => $this->course->teacher_profile_id,
            'course_id' => $this->course->getKey(),
            'cohort_id' => $cohort->getKey(),
            'type' => ClassSessionType::Group,
            'starts_at' => now()->addDays(3),
            'ends_at' => now()->addDays(3)->addHour(),
        ]);
    };

    $this->apart = ($this->sessionOf)('مجموعة خاصة');
    $this->ordinary = ($this->sessionOf)('مجموعة عادية');

    $this->ownPlan = Plan::factory()
        ->forCohort((string) Cohort::query()->whereKey($this->apart->cohort_id)->value('uuid'))
        ->create(['workspace_id' => $this->workspace->getKey()]);
    $this->widePlan = Plan::factory()->group()->create([
        'workspace_id' => $this->workspace->getKey(),
        'coverage_type' => PlanCoverage::Workspace,
        'coverage_uuid' => null,
    ]);

    $this->travel(1)->hours();
});

function heldPlan(Plan $plan): Subscription
{
    return Subscription::factory()->create([
        'plan_id' => $plan->getKey(),
        'student_user_id' => test()->student->getKey(),
    ]);
}

/** The one answer all four readers give, or a failure if they differ. */
function planReachesSession(ClassSession $session): bool
{
    $id = (int) test()->student->getKey();
    $eligibility = app(SubscriptionEligibility::class);

    $answers = [
        $eligibility->coveringSession($id, $session) !== null,
        isset($eligibility->coveringSessionFor([$id], $session)[$id]),
        app(SubscriptionDirectory::class)->subscriberIdsAmong(
            [$id], (int) $session->course_id, $session->type->value, $session->starts_at, $session->cohort_id,
        ) === [$id],
        $eligibility->coversCourse(
            $id, (int) $session->course_id, $session->starts_at, $session->type->value, $session->cohort_id,
        ),
    ];

    expect(array_unique($answers))->toHaveCount(1);

    return $answers[0];
}

it('does not carry a wider plan into a group priced apart', function (): void {
    heldPlan($this->widePlan);

    expect(planReachesSession($this->apart))->toBeFalse()
        ->and(planReachesSession($this->ordinary))->toBeTrue();
});

it('covers the group with its own plan', function (): void {
    heldPlan($this->widePlan);
    heldPlan($this->ownPlan);

    expect(planReachesSession($this->apart))->toBeTrue();
});

it('keeps what was bought before the rule, and before the group had a plan of its own', function (string $boughtAt, string $pricedAt): void {
    $subscription = heldPlan($this->widePlan);
    Order::query()->withoutWorkspaceScope()->whereKey($subscription->order_id)->update(['created_at' => $boughtAt]);
    Plan::query()->withoutWorkspaceScope()->whereKey($this->ownPlan->getKey())->update(['created_at' => $pricedAt]);

    expect(planReachesSession($this->apart))->toBeTrue();
})->with([
    'an order from before the rule' => ['2026-12-20 10:00:00', '2026-12-01 10:00:00'],
    'a group priced apart afterwards' => ['2027-01-02 10:00:00', '2027-01-05 10:00:00'],
]);

it('is asked with the session s group by every caller', function (): void {
    $calls = 0;

    foreach (glob(app_path('Modules/LiveSessions/{Actions,Listeners}/*.php'), GLOB_BRACE) ?: [] as $file) {
        preg_match_all('/subscriberIdsAmong\((.*?)\n\s*\)/s', (string) file_get_contents($file), $found);

        foreach ($found[1] as $arguments) {
            $calls++;
            expect($arguments)->toContain('$session->cohort_id');
        }
    }

    expect($calls)->toBeGreaterThanOrEqual(8);
});
