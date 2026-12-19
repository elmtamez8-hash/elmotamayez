<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Identity\Models\StudentProfile;
use App\Modules\Marketplace\Filament\Resources\SchoolYearResource\Pages\EditSchoolYear;
use App\Modules\Marketplace\Filament\Resources\SchoolYearResource\RelationManagers\TracksRelationManager;
use App\Modules\Marketplace\Models\SchoolYear;
use App\Modules\Marketplace\Models\SchoolYearTrack;
use App\Modules\Schools\Actions\DeleteSchoolBook;
use App\Modules\Schools\Actions\Public\ListSignupSchools;
use App\Modules\Schools\Actions\ReplaceSchoolBookFile;
use App\Modules\Schools\Actions\ResolveLinkReports;
use App\Modules\Schools\Actions\SaveSchoolLink;
use App\Modules\Schools\Actions\StoreSchoolBook;
use App\Modules\Schools\Actions\UpdateSchoolBook;
use App\Modules\Schools\Enums\LinkShows;
use App\Modules\Schools\Filament\Resources\GeneralLinkResource;
use App\Modules\Schools\Filament\Resources\GeneralLinkResource\Pages\CreateGeneralLink;
use App\Modules\Schools\Filament\Resources\GeneralLinkResource\Pages\EditGeneralLink;
use App\Modules\Schools\Filament\Resources\GeneralLinkResource\Pages\ListGeneralLinks;
use App\Modules\Schools\Filament\Resources\SchoolResource;
use App\Modules\Schools\Filament\Resources\SchoolResource\Pages\CreateSchool;
use App\Modules\Schools\Filament\Resources\SchoolResource\Pages\EditSchool;
use App\Modules\Schools\Filament\Resources\SchoolResource\Pages\ListSchools;
use App\Modules\Schools\Filament\Resources\SchoolResource\RelationManagers\BooksRelationManager;
use App\Modules\Schools\Filament\Resources\SchoolResource\RelationManagers\LinksRelationManager;
use App\Modules\Schools\Models\School;
use App\Modules\Schools\Models\SchoolBook;
use App\Modules\Schools\Models\SchoolLink;
use App\Modules\Schools\Models\SchoolLinkReport;
use App\Modules\Tenancy\Support\PlatformSettings;
use App\Modules\Tenancy\Support\Roles;
use App\Shared\Support\WorkspaceContext;
use Database\Seeders\RolesAndPermissionsSeeder;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;

use function Livewire\invade;

/*
| Spec 041 · US5 · T058 — «المدارس», «لينكات عامّة» and «المسارات» in `/admin`
| (FR-014…FR-016, FR-020 · research A3).
|
| ⚠️ THE REFUSAL READER IS A PLATFORM OFFICER WHO OWNS A WORKSPACE, across two
| workspaces (tasks.md «Panel test reader»). A plain workspace owner is stopped
| at the panel's own door, so a test with one would prove nothing about these
| screens; the officer is let into the panel and holds every tenant permission
| in their own workspace — and must reach none of this.
|
| ⚠️ A RELATION MANAGER IS REFUSED BEFORE IT MOUNTS (`bootCanAuthorizeAccess()`
| → `canViewForRecord()`), so the officer's «every action and inline column» is
| measured where each of them is decided: the door that stops the mount, the
| policy ability each button and column asks (`update` / `create` / `delete`),
| and the Action behind each one, called directly — the Action is the door every
| caller shares, the inline column included.
|
| ⚠️ FIXTURES IN `ZZ`, made a required country here. Fifteen Qatari schools and
| their general links are seeded by migration, so a QA fixture would share every
| «links of this country» read with them.
*/

beforeEach(function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);

    [$this->home, $this->homeOwner] = $this->createWorkspaceWithOwner(['name' => 'Home Academy']);
    [$this->away] = $this->createWorkspaceWithOwner(['name' => 'Away Academy']);

    $this->admin = User::factory()->create(['is_super_admin' => true]);
    $this->admin->forceFill(['last_workspace_id' => $this->home->getKey()])->save();

    $this->school = School::factory()->withStages('secondary')->create(['name' => 'مدرسة الاختبار']);
    $this->link = SchoolLink::factory()->create([
        'school_id' => $this->school->getKey(),
        'original_url' => 'https://example.com/old-folder',
    ]);

    Filament::setCurrentPanel(Filament::getPanel('admin'));
});

function adminStudentAt(School $school): User
{
    PlatformSettings::set('schools.required_countries', ['QA', 'ZZ']);

    $student = User::factory()->create(['country' => 'ZZ', 'platform_role' => 'student']);
    StudentProfile::query()->create([
        'user_id' => $student->getKey(),
        'school_year_slug' => 'year-10',
        'school_id' => $school->getKey(),
    ]);

    return $student->refresh();
}

/** @return array<string, mixed> */
function adminLinksManager(School $school): array
{
    return ['ownerRecord' => $school, 'pageClass' => EditSchool::class];
}

/** @return list<string> */
function adminSignupSchoolUuids(): array
{
    return collect(test()->getJson('/api/v1/signup/schools')->assertOk()->json('schools'))
        ->pluck('uuid')
        ->all();
}

// ─── The door ───────────────────────────────────────────────────────────────

it('refuses a platform officer who owns a workspace — every screen, manager, button, column and Action', function (string $role): void {
    $general = SchoolLink::factory()->general()->create();
    $book = SchoolBook::factory()->create(['school_id' => $this->school->getKey()]);
    $track = SchoolYearTrack::query()->where('slug', 'science')->firstOrFail();
    $year = SchoolYear::query()->findOrFail($track->school_year_id);

    $officer = $this->confirmTwoFactor(makePlatformStaff($role, $this->homeOwner));
    $this->actingAs($officer);
    app()->forgetInstance(WorkspaceContext::class);
    $this->setCurrentWorkspace($this->home, $officer);

    // The screens.
    expect(SchoolResource::canViewAny())->toBeFalse()
        ->and(SchoolResource::canCreate())->toBeFalse()
        ->and(SchoolResource::canEdit($this->school))->toBeFalse()
        ->and(GeneralLinkResource::canViewAny())->toBeFalse()
        ->and(GeneralLinkResource::canEdit($general))->toBeFalse();

    $this->get(ListSchools::getUrl())->assertForbidden();
    $this->get(CreateSchool::getUrl())->assertForbidden();
    $this->get(EditSchool::getUrl(['record' => $this->school]))->assertForbidden();
    $this->get(ListGeneralLinks::getUrl())->assertForbidden();
    $this->get(CreateGeneralLink::getUrl())->assertForbidden();
    $this->get(EditGeneralLink::getUrl(['record' => $general]))->assertForbidden();

    // The relation managers — refused before they mount.
    expect(LinksRelationManager::canViewForRecord($this->school, EditSchool::class))->toBeFalse()
        ->and(BooksRelationManager::canViewForRecord($this->school, EditSchool::class))->toBeFalse()
        ->and(TracksRelationManager::canViewForRecord($year, EditSchoolYear::class))->toBeFalse();

    // What every button and inline column asks.
    $gate = Gate::forUser($officer);
    expect($gate->allows('create', SchoolLink::class))->toBeFalse()
        ->and($gate->allows('update', $this->link))->toBeFalse()
        ->and($gate->allows('delete', $this->link))->toBeFalse()
        ->and($gate->allows('create', SchoolBook::class))->toBeFalse()
        ->and($gate->allows('update', $book))->toBeFalse()
        ->and($gate->allows('delete', $book))->toBeFalse()
        ->and($gate->allows('create', SchoolYearTrack::class))->toBeFalse()
        ->and($gate->allows('update', $track))->toBeFalse();

    // The Actions behind them ask again, whoever calls.
    $calls = [
        fn () => app(SaveSchoolLink::class)->handle($officer, ['original_url' => 'https://evil.example/x'], $this->link),
        fn () => app(SaveSchoolLink::class)->handle($officer, ['original_url' => 'https://evil.example/x', 'grade_level_id' => $this->link->grade_level_id], null, $this->school),
        fn () => app(SaveSchoolLink::class)->handle($officer, ['original_url' => 'https://evil.example/x', 'country' => 'ZZ']),
        fn () => app(ResolveLinkReports::class)->handle($officer, $this->link),
        fn () => app(StoreSchoolBook::class)->handle($officer, $this->school, ['title' => 'x', 'school_year_id' => $book->school_year_id], null),
        fn () => app(UpdateSchoolBook::class)->handle($officer, $book, ['title' => 'x', 'school_year_id' => $book->school_year_id]),
        fn () => app(ReplaceSchoolBookFile::class)->handle($officer, $book, null),
        fn () => app(DeleteSchoolBook::class)->handle($officer, $book),
    ];
    foreach ($calls as $call) {
        expect($call)->toThrow(AuthorizationException::class);
    }

    expect($this->link->refresh()->original_url)->toBe('https://example.com/old-folder')
        ->and(SchoolBook::query()->whereKey($book->getKey())->exists())->toBeTrue();
})->with([
    'finance officer' => [Roles::FINANCE_ADMIN],
    'compliance officer' => [Roles::COMPLIANCE_OFFICER],
]);

// ─── Links: inline, and what the student sees ───────────────────────────────

it('lets the super admin edit a link inline, and the student opens the new one', function (): void {
    $student = adminStudentAt($this->school);
    $this->actingAs($this->admin);

    Livewire::test(LinksRelationManager::class, adminLinksManager($this->school))
        ->call('updateTableColumnState', 'original_url', (string) $this->link->getKey(), 'https://example.com/new-folder');

    expect($this->link->refresh()->original_url)->toBe('https://example.com/new-folder');

    /*
    | ⚠️ Against US2's `GET /books` contract (`contracts/api.md`):
    | `data.schools.0.links.*.url`. Run once US2 has landed.
    */
    app()->forgetInstance(WorkspaceContext::class);
    Sanctum::actingAs($student);
    $urls = collect($this->getJson('/api/v1/books')->assertOk()->json('data.schools.0.links'))->pluck('url')->all();

    expect($urls)->toContain('https://example.com/new-folder')
        ->not->toContain('https://example.com/old-folder');
});

it('refuses javascript: and http:// inline, in the form, and at the Action', function (string $url): void {
    $this->actingAs($this->admin);

    // Inline: refused, nothing written.
    Livewire::test(LinksRelationManager::class, adminLinksManager($this->school))
        ->call('updateTableColumnState', 'original_url', (string) $this->link->getKey(), $url)
        ->call('updateTableColumnState', 'resolved_url', (string) $this->link->getKey(), $url);

    expect($this->link->refresh()->original_url)->toBe('https://example.com/old-folder')
        ->and($this->link->resolved_url)->toBeNull();

    // The edit and create forms: refused beside the field.
    Livewire::test(LinksRelationManager::class, adminLinksManager($this->school))
        ->callTableAction('edit', $this->link, data: ['original_url' => $url])
        ->assertHasTableActionErrors(['original_url']);

    Livewire::test(LinksRelationManager::class, adminLinksManager($this->school))
        ->callTableAction('create', data: [
            'grade_level_id' => $this->link->grade_level_id,
            'original_url' => $url,
            'shows' => LinkShows::Original->value,
        ])
        ->assertHasTableActionErrors(['original_url']);

    // The general links' create page.
    Livewire::test(CreateGeneralLink::class)
        ->fillForm(['country' => 'ZZ', 'original_url' => $url, 'shows' => LinkShows::Original->value])
        ->call('create')
        ->assertHasFormErrors(['original_url']);

    // And the Action itself, the door the inline column goes through.
    expect(fn () => app(SaveSchoolLink::class)->handle($this->admin, ['original_url' => $url], $this->link))
        ->toThrow(DomainException::class);
    expect(fn () => app(SaveSchoolLink::class)->handle($this->admin, ['original_url' => ' '.$url, 'country' => 'ZZ']))
        ->toThrow(DomainException::class);

    expect($this->link->refresh()->original_url)->toBe('https://example.com/old-folder')
        ->and(SchoolLink::query()->where('original_url', trim($url))->exists())->toBeFalse()
        ->and(SchoolLink::query()->where('resolved_url', trim($url))->exists())->toBeFalse();
})->with([
    'javascript:' => ['javascript:alert(document.cookie)'],
    'http://' => ['http://example.com/folder'],
    'HTTP upper-case' => ['HTTP://example.com/folder'],
]);

it('refuses «show the resolved url» inline while there is none, judging the whole row', function (): void {
    $this->actingAs($this->admin);

    Livewire::test(LinksRelationManager::class, adminLinksManager($this->school))
        ->call('updateTableColumnState', 'shows', (string) $this->link->getKey(), LinkShows::Resolved->value);

    expect($this->link->refresh()->shows)->toBe(LinkShows::Original);

    // With a resolved url it is accepted — and clearing that url under it is not.
    $this->link->forceFill(['resolved_url' => 'https://example.com/resolved', 'shows' => LinkShows::Resolved])->save();

    Livewire::test(LinksRelationManager::class, adminLinksManager($this->school))
        ->call('updateTableColumnState', 'resolved_url', (string) $this->link->getKey(), '');

    expect($this->link->refresh()->resolved_url)->toBe('https://example.com/resolved')
        ->and($this->link->url())->toBe('https://example.com/resolved');
});

it('creates a link under the owner school, deriving its country and stage from the year', function (): void {
    $this->actingAs($this->admin);
    $yearId = (int) DB::table('school_years')->where('slug', 'year-10')->value('id');

    Livewire::test(LinksRelationManager::class, adminLinksManager($this->school))
        ->callTableAction('create', data: [
            'grade_level_id' => $this->link->grade_level_id,
            'school_year_id' => $yearId,
            'title' => 'مراجعات العاشر',
            'original_url' => 'https://example.com/year-10',
            'shows' => LinkShows::Original->value,
        ])
        ->assertHasNoTableActionErrors();

    $created = SchoolLink::query()->where('original_url', 'https://example.com/year-10')->sole();

    expect($created->school_id)->toBe((int) $this->school->getKey())
        ->and($created->country)->toBe('ZZ')
        ->and($created->school_year_id)->toBe($yearId)
        ->and($created->grade_level_id)->toBe((int) $this->link->grade_level_id);
});

it('moves a link with a track to a year without tracks from the edit form', function (): void {
    $this->actingAs($this->admin);
    $science = SchoolYearTrack::query()->where('slug', 'science')->firstOrFail(); // a year-11 track
    $year10 = (int) DB::table('school_years')->where('slug', 'year-10')->value('id');
    $this->link->forceFill([
        'school_year_id' => $science->school_year_id,
        'school_year_track_id' => $science->getKey(),
    ])->save();

    // Year 10 has no tracks, so the track field is hidden and never sent.
    Livewire::test(LinksRelationManager::class, adminLinksManager($this->school))
        ->callTableAction('edit', $this->link, data: ['school_year_id' => $year10])
        ->assertHasNoTableActionErrors();

    expect($this->link->refresh()->school_year_id)->toBe($year10)
        ->and($this->link->school_year_track_id)->toBeNull();
});

it('refuses a year outside the stage and a track outside the year', function (): void {
    $this->actingAs($this->admin);
    $preparatoryYear = (int) DB::table('school_years')
        ->join('grade_levels', 'grade_levels.id', '=', 'school_years.grade_level_id')
        ->where('grade_levels.slug', 'preparatory')
        ->value('school_years.id');
    $year10 = (int) DB::table('school_years')->where('slug', 'year-10')->value('id');
    $science = SchoolYearTrack::query()->where('slug', 'science')->firstOrFail(); // a year-11 track

    expect(fn () => app(SaveSchoolLink::class)->handle($this->admin, [
        'grade_level_id' => $this->link->grade_level_id,
        'school_year_id' => $preparatoryYear,
        'original_url' => 'https://example.com/x',
    ], null, $this->school))->toThrow(DomainException::class);

    expect(fn () => app(SaveSchoolLink::class)->handle($this->admin, [
        'grade_level_id' => $this->link->grade_level_id,
        'school_year_id' => $year10,
        'school_year_track_id' => $science->getKey(),
        'original_url' => 'https://example.com/x',
    ], null, $this->school))->toThrow(DomainException::class);
});

it('closes a link\'s open reports with «تم الحل»', function (): void {
    $this->actingAs($this->admin);
    $reporter = User::factory()->create();
    SchoolLinkReport::factory()->create([
        'school_link_id' => $this->link->getKey(),
        'reporter_user_id' => $reporter->getKey(),
        'open_key' => SchoolLinkReport::OPEN,
    ]);

    Livewire::test(LinksRelationManager::class, adminLinksManager($this->school))
        ->callTableAction('resolveReports', $this->link)
        ->assertHasNoTableActionErrors();

    $report = SchoolLinkReport::query()->where('school_link_id', $this->link->getKey())->sole();

    expect($report->open_key)->toBeNull()
        ->and($report->resolved_by_user_id)->toBe((int) $this->admin->getKey())
        ->and($report->resolved_at)->not->toBeNull();
});

it('writes a general link through the Action — no school, no stage, an upper-case country', function (): void {
    $this->actingAs($this->admin);

    Livewire::test(CreateGeneralLink::class)
        ->fillForm(['country' => 'zz', 'original_url' => 'https://example.com/all-schools', 'shows' => LinkShows::Original->value])
        ->call('create')
        ->assertHasNoFormErrors();

    $general = SchoolLink::query()->where('original_url', 'https://example.com/all-schools')->sole();

    expect($general->school_id)->toBeNull()
        ->and($general->grade_level_id)->toBeNull()
        ->and($general->country)->toBe('ZZ');

    // The general screen lists general links only.
    Livewire::test(ListGeneralLinks::class)
        ->assertCanSeeTableRecords([$general])
        ->assertCanNotSeeTableRecords([$this->link]);
});

// ─── Hiding a school ────────────────────────────────────────────────────────

it('hides a school from signup and keeps it for the students already linked to it', function (): void {
    $student = adminStudentAt($this->school);

    // Read once, so the hide has a cached list to flush — through the Action, not
    // HTTP: a request before `Livewire::test()` leaves the page unable to mount.
    expect(array_column(app(ListSignupSchools::class)->handle()['schools'], 'uuid'))->toContain($this->school->uuid);

    $this->actingAs($this->admin);
    Livewire::test(EditSchool::class, ['record' => $this->school->getRouteKey()])
        ->fillForm(['is_active' => false])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($this->school->refresh()->is_active)->toBeFalse()
        ->and(adminSignupSchoolUuids())->not->toContain($this->school->uuid);

    app()->forgetInstance(WorkspaceContext::class);
    Sanctum::actingAs($student);
    $this->getJson('/api/v1/auth/me')
        ->assertOk()
        ->assertJsonPath('student_profile.school.uuid', $this->school->uuid);

    // And the shelf still shows its links (US2's `GET /books`).
    $this->getJson('/api/v1/books')
        ->assertOk()
        ->assertJsonPath('data.schools.0.uuid', $this->school->uuid);
});

// ─── No delete for a school or a track, even for the super admin ────────────

it('offers no delete of a school or a track, and refuses one even to the super admin', function (): void {
    $this->actingAs($this->admin);
    $track = SchoolYearTrack::query()->where('slug', 'science')->firstOrFail();
    $year = SchoolYear::query()->findOrFail($track->school_year_id);

    // `Gate::before` waves the super admin past the policy; the screen refuses.
    expect(SchoolResource::getDeleteAuthorizationResponse($this->school)->allowed())->toBeFalse()
        ->and(SchoolResource::getDeleteAnyAuthorizationResponse()->allowed())->toBeFalse()
        ->and(SchoolResource::canDelete($this->school))->toBeFalse();

    Livewire::test(EditSchool::class, ['record' => $this->school->getRouteKey()])
        ->assertActionDoesNotExist('delete');

    Livewire::test(ListSchools::class)
        ->assertTableActionDoesNotExist('delete')
        ->assertTableBulkActionDoesNotExist('delete');

    $tracks = Livewire::test(TracksRelationManager::class, ['ownerRecord' => $year, 'pageClass' => EditSchoolYear::class])
        ->assertTableActionDoesNotExist('delete')
        ->assertTableBulkActionDoesNotExist('delete');

    $manager = invade($tracks->instance());
    expect($manager->getDeleteAuthorizationResponse($track)->allowed())->toBeFalse()
        ->and($manager->getDeleteAnyAuthorizationResponse()->allowed())->toBeFalse();

    // Books are deleted one at a time through the Action — never in bulk. Read off
    // the table: the row «حذف» is also named `delete`, and Filament v5's
    // `assertTableBulkActionDoesNotExist('delete')` finds it and fails.
    $books = Livewire::test(BooksRelationManager::class, adminLinksManager($this->school));
    expect($books->instance()->getTable()->getFlatBulkActions())->toBe([]);

    expect(School::query()->whereKey($this->school->getKey())->exists())->toBeTrue()
        ->and(SchoolYearTrack::query()->whereKey($track->getKey())->exists())->toBeTrue();
});

// ─── Translatable names survive an untouched save ───────────────────────────

it('fills and saves a school\'s name as the Arabic string, never [object Object]', function (): void {
    $this->actingAs($this->admin);

    Livewire::test(EditSchool::class, ['record' => $this->school->getRouteKey()])
        ->assertFormSet(['name' => 'مدرسة الاختبار'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($this->school->refresh()->name)->toBe('مدرسة الاختبار')
        ->and($this->school->getTranslations('name'))->toBe(['ar' => 'مدرسة الاختبار']);
});

it('fills and saves a track\'s name as the Arabic string, never [object Object]', function (): void {
    $this->actingAs($this->admin);
    $track = SchoolYearTrack::query()->where('slug', 'science')->firstOrFail();
    $year = SchoolYear::query()->findOrFail($track->school_year_id);
    $name = $track->name;

    expect($name)->toBeString()->not->toBe('');

    Livewire::test(TracksRelationManager::class, ['ownerRecord' => $year, 'pageClass' => EditSchoolYear::class])
        ->mountTableAction('edit', $track)
        ->assertTableActionDataSet(['name' => $name])
        ->callMountedTableAction()
        ->assertHasNoTableActionErrors();

    expect($track->refresh()->name)->toBe($name)
        ->and($track->getTranslations('name'))->toBe(['ar' => $name])
        ->and($track->slug)->toBe('science');
});
