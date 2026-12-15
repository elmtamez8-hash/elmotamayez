<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Marketplace\Models\SchoolYear;
use App\Modules\Marketplace\Models\SchoolYearTrack;
use App\Modules\Schools\Enums\SuggestionStatus;
use App\Modules\Schools\Models\School;
use App\Modules\Schools\Models\SchoolSuggestion;
use App\Shared\Contracts\SchoolDirectory;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;

/*
| Spec 041 · US1 — a Qatari student names their school at signup (T026).
|
| Schools are created `->inCountry('QA')` here because the test is ABOUT Qatar;
| `schools.required_countries` defaults to `['QA']`.
*/

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function schoolSignupPayload(array $overrides = []): array
{
    return [
        'first_name' => 'مريم',
        'last_name' => 'النعيمي',
        'email' => 'maryam@example.com',
        'password' => 'password123',
        'phone' => '+97455512399',
        'country' => 'QA',
        // year-8 → preparatory.
        'school_year_slug' => 'year-8',
        'region_slug' => 'doha',
        'date_of_birth' => '1998-04-12',
        'terms_accepted' => true,
        ...$overrides,
    ];
}

function registerWithSchool(array $overrides = []): TestResponse
{
    return test()->postJson('/api/v1/auth/register/student', schoolSignupPayload($overrides));
}

function registeredProfile(string $email = 'maryam@example.com'): object
{
    $user = User::query()->where('email', $email)->firstOrFail();

    return $user->studentProfile()->firstOrFail();
}

beforeEach(function (): void {
    $this->asGuest();

    $this->school = School::factory()->inCountry('QA')->withStages('preparatory')->create();
});

it('stores the school a Qatari student picked', function (): void {
    registerWithSchool(['school_uuid' => $this->school->uuid])->assertCreated();

    expect(registeredProfile()->school_id)->toBe($this->school->id);
});

it('refuses a Qatari student who names no school', function (): void {
    registerWithSchool()
        ->assertStatus(422)
        ->assertJsonValidationErrors(['school_uuid' => 'اختر مدرستك أو اكتب اسمها.']);

    expect(User::query()->where('email', 'maryam@example.com')->exists())->toBeFalse();
});

it('refuses a school the list would not have offered', function (School $school): void {
    registerWithSchool(['school_uuid' => $school->uuid])
        ->assertStatus(422)
        ->assertJsonValidationErrors('school_uuid');
})->with([
    'hidden' => fn () => School::factory()->inCountry('QA')->withStages('preparatory')->hidden()->create(),
    'another stage' => fn () => School::factory()->inCountry('QA')->withStages('secondary')->create(),
    'another country' => fn () => School::factory()->inCountry('ZZ')->withStages('preparatory')->create(),
]);

it('refuses a school and a typed name together', function (): void {
    registerWithSchool(['school_uuid' => $this->school->uuid, 'school_name' => 'مدرسة أخرى'])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['school_uuid', 'school_name']);
});

it('stores nothing about a school for a student outside a required country', function (): void {
    registerWithSchool([
        'country' => 'EG',
        'phone' => '+201001234567',
        'school_uuid' => $this->school->uuid,
        'school_year_track_slug' => 'science',
    ])->assertCreated();

    $profile = registeredProfile();

    expect($profile->school_id)->toBeNull()
        ->and($profile->school_year_track_id)->toBeNull()
        ->and(SchoolSuggestion::query()->count())->toBe(0);
});

it('requires the track of a year that has tracks, and stores it', function (): void {
    $secondary = School::factory()->inCountry('QA')->withStages('secondary')->create();

    registerWithSchool(['school_year_slug' => 'year-11', 'school_uuid' => $secondary->uuid])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['school_year_track_slug' => 'اختر المسار.']);

    registerWithSchool([
        'school_year_slug' => 'year-11',
        'school_uuid' => $secondary->uuid,
        'school_year_track_slug' => 'science',
    ])->assertCreated();

    $science = SchoolYearTrack::query()
        ->where('slug', 'science')
        ->where('school_year_id', SchoolYear::query()->where('slug', 'year-11')->value('id'))
        ->value('id');

    expect(registeredProfile()->school_year_track_id)->toBe($science);
});

it('refuses a track of another year', function (): void {
    $other = SchoolYearTrack::factory()->create([
        'school_year_id' => SchoolYear::query()->where('slug', 'year-8')->value('id'),
        'slug' => 'arts',
    ]);
    $secondary = School::factory()->inCountry('QA')->withStages('secondary')->create();

    registerWithSchool([
        'school_year_slug' => 'year-11',
        'school_uuid' => $secondary->uuid,
        'school_year_track_slug' => $other->slug,
    ])->assertStatus(422)->assertJsonValidationErrors('school_year_track_slug');

    // …and a year with no tracks of its own accepts none.
    registerWithSchool([
        'school_uuid' => $this->school->uuid,
        'school_year_track_slug' => 'science',
    ])->assertStatus(422)->assertJsonValidationErrors('school_year_track_slug');
});

it('turns a typed school name into a pending suggestion', function (): void {
    registerWithSchool(['school_name' => '  مدرسة   الوكرة الإعدادية '])->assertCreated();

    $user = User::query()->where('email', 'maryam@example.com')->firstOrFail();
    $suggestion = SchoolSuggestion::query()->where('student_user_id', $user->id)->firstOrFail();

    expect($suggestion->name)->toBe('مدرسة الوكرة الإعدادية')
        ->and($suggestion->normalized_name)->toBe('الوكره')
        ->and($suggestion->country)->toBe('QA')
        ->and($suggestion->stage_slug)->toBe('preparatory')
        ->and($suggestion->status)->toBe(SuggestionStatus::Pending)
        ->and($suggestion->pending_student_user_id)->toBe($user->id)
        ->and(registeredProfile()->school_id)->toBeNull();
});

it('rolls the whole account back when the suggestion cannot be written', function (): void {
    /*
    | The directory is the seam the suggestion is written through, so a failure
    | there is a failure inside the signup's transaction: no account may survive
    | it, or a student who named their school would never be linked to it.
    */
    $real = app(SchoolDirectory::class);
    $failing = Mockery::mock(SchoolDirectory::class);
    $failing->shouldReceive('required')->andReturnUsing(fn (?string $country) => $real->required($country));
    $failing->shouldReceive('suggest')->andThrow(new RuntimeException('suggestion store is down'));
    app()->instance(SchoolDirectory::class, $failing);

    $this->withoutExceptionHandling();

    expect(fn () => registerWithSchool(['school_name' => 'مدرسة الوكرة']))
        ->toThrow(RuntimeException::class);

    expect(User::query()->where('email', 'maryam@example.com')->exists())->toBeFalse();
});

it('describes the school on /auth/me', function (): void {
    registerWithSchool(['school_uuid' => $this->school->uuid])->assertCreated();

    Sanctum::actingAs(User::query()->where('email', 'maryam@example.com')->firstOrFail());

    $this->getJson('/api/v1/auth/me')
        ->assertOk()
        ->assertJsonPath('student_profile.school.uuid', $this->school->uuid)
        ->assertJsonPath('student_profile.school.name', $this->school->name)
        ->assertJsonPath('student_profile.school_year_track', null)
        ->assertJsonPath('student_profile.school_required', true)
        ->assertJsonPath('student_profile.school_country', 'QA')
        ->assertJsonPath('student_profile.school_suggestion', null)
        ->assertJsonPath('books_available', true);
});

it('shows a pending suggestion on /auth/me, and nothing for a student outside Qatar', function (): void {
    registerWithSchool(['school_name' => 'مدرسة الوكرة'])->assertCreated();
    // The first signup signed its account in; the second door is for a guest.
    app('auth')->forgetGuards();
    registerWithSchool([
        'email' => 'omar@example.com',
        'country' => 'EG',
        'phone' => '+201001234568',
    ])->assertCreated();

    Sanctum::actingAs(User::query()->where('email', 'maryam@example.com')->firstOrFail());
    $this->getJson('/api/v1/auth/me')
        ->assertOk()
        ->assertJsonPath('student_profile.school', null)
        ->assertJsonPath('student_profile.school_suggestion.name', 'مدرسة الوكرة')
        ->assertJsonPath('student_profile.school_suggestion.status', 'pending');

    Sanctum::actingAs(User::query()->where('email', 'omar@example.com')->firstOrFail());
    $this->getJson('/api/v1/auth/me')
        ->assertOk()
        ->assertJsonPath('student_profile.school_required', false)
        ->assertJsonPath('student_profile.school_country', 'EG')
        ->assertJsonPath('student_profile.school_suggestion', null)
        ->assertJsonPath('books_available', false);
});
