<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Marketplace\Filament\Resources\RegionResource;
use App\Modules\Marketplace\Filament\Resources\SchoolYearResource;
use App\Modules\Marketplace\Models\Region;
use App\Modules\Marketplace\Models\SchoolYear;
use App\Modules\Marketplace\Models\SchoolYearTrack;
use App\Modules\Marketplace\Policies\SchoolYearTrackPolicy;
use App\Modules\Payments\Filament\Resources\CouponResource;
use App\Modules\Payments\Models\Coupon;
use App\Modules\Schools\Models\School;
use App\Modules\Schools\Models\SchoolBook;
use App\Modules\Schools\Models\SchoolLink;
use App\Modules\Schools\Models\SchoolLinkReport;
use App\Modules\Schools\Models\SchoolSuggestion;
use App\Modules\Schools\Policies\SchoolBookPolicy;
use App\Modules\Schools\Policies\SchoolLinkPolicy;
use App\Modules\Schools\Policies\SchoolLinkReportPolicy;
use App\Modules\Schools\Policies\SchoolPolicy;
use App\Modules\Schools\Policies\SchoolSuggestionPolicy;
use App\Modules\Tenancy\Filament\Resources\FeatureFlagResource;
use App\Modules\Tenancy\Models\FeatureFlag;
use App\Modules\Tenancy\Support\Permissions;
use App\Modules\Tenancy\Support\RolePermissionMatrix;
use App\Modules\Tenancy\Support\Roles;
use App\Shared\Traits\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;

/*
| Constitution v1.2.0 §I, kind (ب) — PLATFORM REFERENCE DATA: read by everyone
| who needs it, written only with a platform permission.
|
| ⚠️ THE ASSERTION THE CONSTITUTION ASKS FOR IS THE HIGHEST TENANT ROLE BEING
| REFUSED, and the kind-(أ) tests next door do not serve it: those prove that one
| person has one row across every teacher, which is a question about ownership,
| not about who may WRITE the platform's own vocabulary. A workspace owner holds
| every tenant permission there is, so if the wall holds against them it holds
| against everybody inside a workspace.
|
| ⚠️ AND IT IS MEASURED AT THE PANEL, because for all three of these the panel IS
| the write surface. A Filament LIST never calls the row policy — the only gate a
| table has is `canViewAny()` plus its own query — which is exactly how
| `OrderResource` once handed an assistant every student's email beside the
| amount they paid, with a correct `view()` sitting one method away.
*/

beforeEach(function (): void {
    // `Filament\Http\Middleware\Authenticate` aborts 403 for any user that does
    // not implement `FilamentUser` unless the environment is local, and this
    // product's panel rule lives in `EnsureFilamentAccess`, which runs after it.
    config(['app.env' => 'local']);

    [$this->workspace, $this->owner] = $this->createWorkspaceWithOwner();
});

it('refuses the workspace owner every platform-reference screen', function (): void {
    $this->actingAs($this->owner);
    $this->setCurrentWorkspace($this->workspace, $this->owner);

    expect(RegionResource::canViewAny())->toBeFalse('regions')
        ->and(SchoolYearResource::canViewAny())->toBeFalse('school years')
        ->and(CouponResource::canViewAny())->toBeFalse('coupons')
        ->and(FeatureFlagResource::canViewAny())->toBeFalse('feature flags');
});

it('refuses the workspace owner the permissions behind them', function (): void {
    $this->actingAs($this->owner);
    $this->setCurrentWorkspace($this->workspace, $this->owner);

    // The classification itself: `platformPermissions()` is `all()` minus
    // everything any tenant role holds, so a permission that crept into a matrix
    // would show up here rather than three screens later.
    expect($this->owner->can(Permissions::TAXONOMY_MANAGE))->toBeFalse()
        ->and($this->owner->can(Permissions::FLAGS_MANAGE))->toBeFalse()
        ->and($this->owner->can(Permissions::BILLING_COUPONS_MANAGE))->toBeFalse();
});

it('lets the super admin, who holds every platform permission, in', function (): void {
    $platform = User::factory()->create(['is_super_admin' => true]);

    $this->actingAs($platform);

    // The opposite direction, and it is not decoration: a resource closed to
    // everybody passes the refusal above while being just as broken.
    expect(RegionResource::canViewAny())->toBeTrue('regions')
        ->and(SchoolYearResource::canViewAny())->toBeTrue('school years')
        ->and(FeatureFlagResource::canViewAny())->toBeTrue('feature flags');
});

it('refuses the owner a region delete even where a policy would be bypassed', function (): void {
    $region = Region::query()->first();

    $this->actingAs($this->owner);

    /*
    | ⚠️ REPEATED ON THE RESOURCE, NOT LEFT TO THE POLICY. `Gate::before` waves a
    | super admin past every policy method, so a refusal written only in
    | `TaxonomyPolicy::delete()` is no refusal at all for the person most likely
    | to press the button — and `student_profiles.region_id` names this row with
    | no foreign key behind it.
    */
    expect(RegionResource::canDelete($region))->toBeFalse();

    $this->actingAs(User::factory()->create(['is_super_admin' => true]));

    expect(RegionResource::canDelete($region))->toBeFalse();
});

it('refuses even the super admin a school-year delete', function (): void {
    /*
    | Spec 022. Two tables name this row as TEXT — `student_profiles` and
    | `parent_student_relations` — with no foreign key behind either, so a delete
    | leaves students in a year nothing can name.
    |
    | ⚠️ ASSERTED ON THE RESOURCE, NOT THE POLICY. `Gate::before` waves a super
    | admin past every policy method, so `TaxonomyPolicy::delete()` is no refusal
    | at all for the one person who will actually see the button.
    */
    $year = SchoolYear::query()->first();

    $this->actingAs($this->owner);

    expect(SchoolYearResource::canDelete($year))->toBeFalse()
        ->and(SchoolYearResource::canDeleteAny())->toBeFalse();

    $this->actingAs(User::factory()->create(['is_super_admin' => true]));

    expect(SchoolYearResource::canDelete($year))->toBeFalse()
        ->and(SchoolYearResource::canDeleteAny())->toBeFalse();
});

it('keeps every platform-reference table free of a workspace scope', function (): void {
    /*
    | The mirror-image defect. A `workspace_id` on `regions` would give the
    | platform one «الدوحة» per teacher and make the regional report a count of
    | teacher-region pairs; on `school_years` it would make «الصف العاشر» mean a
    | different row for every teacher a student studies with; on `feature_flags`
    | it would hide the `0` row every reader falls back to; on `coupons` it would
    | silently split one campaign.
    */
    foreach ([
        Region::class, SchoolYear::class, FeatureFlag::class, Coupon::class,
        // Spec 041: one «الفرقان» for the product, read by every student there
        // whoever teaches them — and the student's own suggestion and report,
        // which are one row per person, not one per teacher.
        SchoolYearTrack::class, School::class, SchoolLink::class, SchoolBook::class,
        SchoolSuggestion::class, SchoolLinkReport::class,
    ] as $model) {
        expect(in_array(BelongsToWorkspace::class, class_uses_recursive($model), true))
            ->toBeFalse("{$model} must not be workspace-scoped");
    }
});

/*
| Spec 041 · T017 — the schools catalogue, written with `schools.manage` alone.
|
| ⚠️ THE READER IS A FINANCE OFFICER WHO OWNS A WORKSPACE, IN A TREE WITH TWO
| (research A3). A plain workspace owner is stopped at the panel door before any
| policy is asked, so a refusal measured on them proves nothing about the
| screens; the officer is the one non-admin `/admin` actually lets in, and owning
| a workspace gives them every tenant permission there.
|
| ⚠️ MEASURED AT THE POLICY IN THIS PHASE. The Schools screens arrive with US3
| and US5 (T045, T052–T056), and the Livewire half of this — every action and
| inline column refused, `DeleteAction` refused even for the super admin — is
| `tests/Feature/Schools/SchoolAdminTest.php` (T058). Until then the guard is the
| policy binding itself, which is what a missing screen would fail open on.
*/

/** @return array<class-string, array{0: class-string, 1: callable(): Model}> */
function schoolsCatalogueModels(): array
{
    return [
        School::class => [SchoolPolicy::class, fn () => School::factory()->create()],
        SchoolLink::class => [SchoolLinkPolicy::class, fn () => SchoolLink::factory()->create()],
        SchoolBook::class => [SchoolBookPolicy::class, fn () => SchoolBook::factory()->create()],
        SchoolSuggestion::class => [SchoolSuggestionPolicy::class, fn () => SchoolSuggestion::factory()->create()],
        SchoolLinkReport::class => [SchoolLinkReportPolicy::class, fn () => SchoolLinkReport::factory()->create()],
        SchoolYearTrack::class => [SchoolYearTrackPolicy::class, fn () => SchoolYearTrack::factory()->create()],
    ];
}

const SCHOOLS_CLASS_ABILITIES = ['viewAny', 'create', 'deleteAny', 'forceDeleteAny', 'restoreAny', 'reorder'];

const SCHOOLS_RECORD_ABILITIES = ['view', 'update', 'delete', 'forceDelete', 'restore'];

it('binds every schools model to its own policy explicitly', function (): void {
    // Laravel's guesser fails OPEN and Filament v5 reads «no policy» as allow,
    // so an unbound model is a screen every panel reader may write on.
    foreach (schoolsCatalogueModels() as $model => [$policy]) {
        expect(Gate::getPolicyFor($model))->toBeInstanceOf($policy);
    }
});

it('keeps schools.manage out of every role, platform roles included', function (): void {
    $officer = makePlatformStaff(Roles::FINANCE_ADMIN, $this->owner);

    expect($this->owner->can(Permissions::SCHOOLS_MANAGE))->toBeFalse()
        ->and($officer->can(Permissions::SCHOOLS_MANAGE))->toBeFalse()
        ->and(makePlatformStaff(Roles::COMPLIANCE_OFFICER)->can(Permissions::SCHOOLS_MANAGE))->toBeFalse()
        ->and(RolePermissionMatrix::platformPermissions())->toContain(Permissions::SCHOOLS_MANAGE);
});

it('refuses a finance officer who owns a workspace every ability on every schools model', function (): void {
    [$otherWorkspace] = $this->createWorkspaceWithOwner();
    $officer = makePlatformStaff(Roles::FINANCE_ADMIN, $this->owner);

    $this->actingAs($officer);
    $this->setCurrentWorkspace($this->workspace, $officer);

    $allowed = [];

    foreach (schoolsCatalogueModels() as $model => [, $make]) {
        $record = $make();

        foreach (SCHOOLS_CLASS_ABILITIES as $ability) {
            if (Gate::forUser($officer)->allows($ability, $model)) {
                $allowed[] = class_basename($model).'::'.$ability;
            }
        }

        foreach (SCHOOLS_RECORD_ABILITIES as $ability) {
            if (Gate::forUser($officer)->allows($ability, $record)) {
                $allowed[] = class_basename($model).'::'.$ability;
            }
        }
    }

    expect($allowed)->toBe([])
        ->and($otherWorkspace->getKey())->not->toBe($this->workspace->getKey());
});

it('lets the super admin manage the catalogue, and delete a link and a book', function (): void {
    $admin = User::factory()->create(['is_super_admin' => true]);

    // The allow direction is the one that catches a policy nobody reads.
    foreach (schoolsCatalogueModels() as $model => [, $make]) {
        $record = $make();

        expect(Gate::forUser($admin)->allows('viewAny', $model))->toBeTrue(class_basename($model))
            ->and(Gate::forUser($admin)->allows('update', $record))->toBeTrue(class_basename($model));
    }

    expect(Gate::forUser($admin)->allows('delete', SchoolLink::factory()->create()))->toBeTrue()
        ->and(Gate::forUser($admin)->allows('delete', SchoolBook::factory()->create()))->toBeTrue();
});

it('refuses deleting a school or a track in the policy itself, whoever asks', function (): void {
    /*
    | ⚠️ ASKED OF THE POLICY DIRECTLY, NOT THROUGH THE GATE. `Gate::before` waves
    | the super admin past every policy method, so a Gate check here would be
    | green whatever the policy said. The binding refusal for the super admin is
    | the screen's `getDeleteAuthorizationResponse()` (T052/T056, asserted in
    | T058); this proves the policy beneath it says no as well.
    */
    $admin = User::factory()->create(['is_super_admin' => true]);
    $school = School::factory()->create();
    $track = SchoolYearTrack::factory()->create();

    foreach ([[new SchoolPolicy, $school], [new SchoolYearTrackPolicy, $track]] as [$policy, $record]) {
        expect($policy->delete($admin, $record)->denied())->toBeTrue()
            ->and($policy->deleteAny($admin)->denied())->toBeTrue()
            ->and($policy->forceDelete($admin, $record)->denied())->toBeTrue()
            ->and($policy->forceDeleteAny($admin)->denied())->toBeTrue();
    }

    expect((new SchoolLinkPolicy)->delete($admin, SchoolLink::factory()->create())->allowed())->toBeTrue();
});
