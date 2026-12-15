<?php

declare(strict_types=1);

use App\Modules\Identity\Rules\TrackOfYear;
use App\Modules\Marketplace\Models\Region;
use App\Modules\Marketplace\Models\SchoolYearTrack;
use App\Modules\Schools\Enums\SuggestionStatus;
use App\Modules\Schools\Models\School;
use App\Modules\Schools\Models\SchoolSuggestion;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\Support\SchoolShelfFixtures as Shelf;

/*
| Spec 041 · US4 — an existing student picks their school after signup, from
| the dashboard card or the settings (T050). `PATCH /me/student-profile` is
| PARTIAL (research A6): a key that is not sent stays as it is.
|
| `ZZ` is made a required country (`Shelf::requireZz()`), so the fixtures share
| no «schools of this country» read with the fifteen seeded Qatari schools.
*/

beforeEach(function (): void {
    Shelf::requireZz();

    $this->prep = School::factory()->withStages('preparatory')->create();
    $this->secondary = School::factory()->withStages('secondary')->create();
    $this->region = Region::query()->where('is_active', true)->firstOrFail();
});

/** @param  array<string, mixed>  $body */
function patchStudies(array $body): TestResponse
{
    return test()->patchJson('/api/v1/me/student-profile', $body);
}

it('still lets a student change their year and region together', function (): void {
    $student = Shelf::student('year-8', null);
    Sanctum::actingAs($student);

    patchStudies(['school_year_slug' => 'year-9', 'region_slug' => $this->region->slug])
        ->assertOk()
        ->assertJsonPath('student_profile.school_year_slug', 'year-9')
        ->assertJsonPath('student_profile.region_slug', $this->region->slug);
});

it('lets a student in a required country with no school change only their region', function (): void {
    $student = Shelf::student('year-8', null);
    Sanctum::actingAs($student);

    patchStudies(['region_slug' => $this->region->slug])->assertOk();

    $profile = $student->studentProfile()->firstOrFail();

    expect($profile->region_id)->toBe($this->region->getKey())
        ->and($profile->school_year_slug)->toBe('year-8')
        ->and($profile->school_id)->toBeNull();
});

it('stores a school picked from the card, sent alone', function (): void {
    $student = Shelf::student('year-8', null);
    Sanctum::actingAs($student);

    patchStudies(['school_uuid' => $this->prep->uuid])
        ->assertOk()
        ->assertJsonPath('student_profile.school.uuid', $this->prep->uuid);

    expect(test()->getJson('/api/v1/books')->json('data.state'))->toBe('ready');
});

it('refuses a school of another stage', function (): void {
    Sanctum::actingAs(Shelf::student('year-8', null));

    patchStudies(['school_uuid' => $this->secondary->uuid])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['school_uuid' => 'اختر مدرستك من القائمة.']);
});

it('refuses a school key sent with neither a school nor a name', function (): void {
    Sanctum::actingAs(Shelf::student('year-8', null));

    patchStudies(['school_uuid' => null])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['school_uuid' => 'اختر مدرستك أو اكتب اسمها.']);
});

it('accepts the school the student already holds, resent after it was hidden', function (): void {
    $student = Shelf::student('year-8', $this->prep);
    $this->prep->forceFill(['is_active' => false])->save();
    Sanctum::actingAs($student);

    patchStudies([
        'school_year_slug' => 'year-8',
        'region_slug' => $this->region->slug,
        'school_uuid' => $this->prep->uuid,
    ])->assertOk();

    expect($student->studentProfile()->firstOrFail()->school_id)->toBe($this->prep->getKey());

    // Another hidden school is still refused.
    $other = School::factory()->withStages('preparatory')->hidden()->create();

    patchStudies(['school_uuid' => $other->uuid])->assertStatus(422)->assertJsonValidationErrors('school_uuid');
});

it('clears a track of another year when the year changes', function (): void {
    $science = SchoolYearTrack::query()
        ->where('school_year_id', Shelf::yearId('year-11'))
        ->where('slug', TrackOfYear::slugsFor('year-11')[0])
        ->firstOrFail();
    $student = Shelf::student('year-11', $this->secondary, $science->id);
    Sanctum::actingAs($student);

    patchStudies(['school_year_slug' => 'year-12'])->assertOk();

    expect($student->studentProfile()->firstOrFail()->school_year_track_id)->toBeNull();
});

it('asks for the track when the year changes to one that has tracks, and refuses another year\'s', function (): void {
    $student = Shelf::student('year-10', $this->secondary);
    Sanctum::actingAs($student);

    patchStudies(['school_year_slug' => 'year-11'])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['school_year_track_slug' => 'اختر المسار.']);

    $foreign = SchoolYearTrack::factory()->create(['school_year_id' => Shelf::yearId('year-12')]);

    patchStudies(['school_year_slug' => 'year-11', 'school_year_track_slug' => $foreign->slug])
        ->assertStatus(422)
        ->assertJsonValidationErrors('school_year_track_slug');

    $slug = TrackOfYear::slugsFor('year-11')[0];

    patchStudies(['school_year_slug' => 'year-11', 'school_year_track_slug' => $slug])
        ->assertOk()
        ->assertJsonPath('student_profile.school_year_track.slug', $slug);
});

it('keeps the school when the year moves to a stage it does not serve, and the shelf asks for a school', function (): void {
    $student = Shelf::student('year-9', $this->prep);
    Sanctum::actingAs($student);

    patchStudies(['school_year_slug' => 'year-10'])->assertOk();

    expect($student->studentProfile()->firstOrFail()->school_id)->toBe($this->prep->getKey())
        ->and(test()->getJson('/api/v1/books')->json('data.state'))->toBe('needs_school');
});

it('drops the pending suggestion when the student picks a school', function (): void {
    $student = Shelf::student('year-8', null);
    Sanctum::actingAs($student);

    patchStudies(['school_name' => 'مدرسة الوكرة'])->assertOk();

    expect(SchoolSuggestion::query()->where('pending_student_user_id', $student->getKey())->value('status'))
        ->toBe(SuggestionStatus::Pending);

    patchStudies(['school_uuid' => $this->prep->uuid])->assertOk();

    expect(SchoolSuggestion::query()->where('student_user_id', $student->getKey())->exists())->toBeFalse()
        ->and($student->studentProfile()->firstOrFail()->school_id)->toBe($this->prep->getKey());
});

it('asks a student with no year for the year before a school', function (): void {
    // A very old account: a stage and no year (US4-3).
    $student = Shelf::student(null, null, stageSlug: 'preparatory');
    Sanctum::actingAs($student);

    patchStudies(['school_uuid' => $this->prep->uuid])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['school_year_slug' => 'اختر صفك الدراسي أولاً.']);

    patchStudies(['school_year_slug' => 'year-8', 'school_uuid' => $this->prep->uuid])->assertOk();

    expect($student->studentProfile()->firstOrFail()->school_id)->toBe($this->prep->getKey());
});

it('ignores the school fields in a country where the school is not required', function (): void {
    $student = Shelf::student('year-8', null, country: 'EG');
    Sanctum::actingAs($student);

    patchStudies(['school_uuid' => $this->prep->uuid, 'school_name' => 'مدرسة'])->assertOk();

    expect($student->studentProfile()->firstOrFail()->school_id)->toBeNull()
        ->and(SchoolSuggestion::query()->where('student_user_id', $student->getKey())->exists())->toBeFalse();
});
