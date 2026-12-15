<?php

declare(strict_types=1);

use App\Modules\Marketplace\Models\GradeLevel;
use App\Modules\Marketplace\Models\SchoolYear;
use App\Modules\Marketplace\Models\SchoolYearTrack;
use App\Modules\Schools\Database\Seeders\SchoolsSeeder;
use App\Modules\Schools\Enums\LinkShows;
use App\Modules\Schools\Models\School;
use App\Modules\Schools\Models\SchoolLink;

/*
| Spec 041 · T015/T016 — the owner's fifteen schools, and the backfill that may
| run on every deploy without undoing an admin's work.
|
| ⚠️ THE CATALOGUE HERE COMES FROM THE BACKFILL MIGRATION, not from a seeder call
| in this file: `migrate:fresh` runs `2026_12_15_000400` for every test database,
| which is the same path production takes. A test that seeded first would prove
| the seeder and not the deploy.
*/

function schoolsSeederSchool(string $slug): School
{
    return School::query()->where('slug', $slug)->firstOrFail();
}

it('seeds the fifteen Qatari schools of the final table', function (): void {
    $seeded = School::query()->whereNotNull('slug')->get();

    expect($seeded)->toHaveCount(15)
        ->and($seeded->pluck('country')->unique()->all())->toBe(['QA'])
        ->and($seeded->every(fn (School $school): bool => $school->is_active))->toBeTrue()
        ->and(schoolsSeederSchool('qa-al-zubair')->name)->toBe('الزبير');
});

it('gives Al-Furqan three stages and six year links', function (): void {
    $furqan = schoolsSeederSchool('qa-al-furqan');

    expect($furqan->stages->pluck('slug')->sort()->values()->all())
        ->toBe(['preparatory', 'primary', 'secondary']);

    $yearLinks = SchoolLink::query()
        ->where('school_id', $furqan->getKey())
        ->whereNotNull('school_year_id')
        ->get();

    expect($yearLinks)->toHaveCount(6)
        ->and(SchoolLink::query()->where('school_id', $furqan->getKey())->whereNull('school_year_id')->count())->toBe(1);

    // The two year-11 links each carry their own track, of year 11.
    $year11 = SchoolYear::query()->where('slug', 'year-11')->value('id');
    $science = SchoolLink::query()->where('seed_key', 'qa-al-furqan:year-11:science')->firstOrFail();
    $literary = SchoolLink::query()->where('seed_key', 'qa-al-furqan:year-11:literary')->firstOrFail();

    expect($science->school_year_id)->toBe($year11)
        ->and(SchoolYearTrack::query()->find($science->school_year_track_id)?->slug)->toBe('science')
        ->and(SchoolYearTrack::query()->find($literary->school_year_track_id)?->slug)->toBe('literary');
});

it('writes Al-Shahaniya one link per stage', function (): void {
    $links = SchoolLink::query()
        ->where('school_id', schoolsSeederSchool('qa-al-shahaniya')->getKey())
        ->get();

    $stages = GradeLevel::query()->whereIn('id', $links->pluck('grade_level_id'))->pluck('slug')->sort()->values()->all();

    expect($links)->toHaveCount(2)
        ->and($stages)->toBe(['preparatory', 'secondary'])
        ->and($links->pluck('original_url')->unique())->toHaveCount(1);
});

it('keeps both urls, shows the original, and leaves the four refused shorteners unresolved', function (): void {
    $links = SchoolLink::query()->whereNotNull('seed_key')->get();

    expect($links)->toHaveCount(28)
        ->and($links->every(fn (SchoolLink $link): bool => $link->shows === LinkShows::Original))->toBeTrue()
        ->and($links->whereNull('resolved_url')->pluck('seed_key')->sort()->values()->all())->toBe([
            'qa-al-furqan:year-7',
            'qa-al-furqan:year-8',
            'qa-al-furqan:year-9',
            'qa-umm-al-qura:primary',
        ])
        ->and($links->every(fn (SchoolLink $link): bool => str_starts_with($link->original_url, 'https://')))->toBeTrue()
        ->and($links->contains(fn (SchoolLink $link): bool => str_contains((string) $link->resolved_url, 'lpmkr')))->toBeFalse();

    $mesaieed = SchoolLink::query()->where('seed_key', 'qa-mesaieed:primary')->firstOrFail();

    expect($mesaieed->original_url)->toBe('https://url4u.org/lHXa8K')
        ->and($mesaieed->resolved_url)->toStartWith('https://qatareducation-my.sharepoint.com/')
        ->and($mesaieed->url())->toBe('https://url4u.org/lHXa8K');
});

it('seeds the general link for every Qatari student, with no school', function (): void {
    $general = SchoolLink::query()->where('seed_key', 'qa-general:end-of-term-reviews')->firstOrFail();

    expect($general->school_id)->toBeNull()
        ->and($general->grade_level_id)->toBeNull()
        ->and($general->country)->toBe('QA')
        ->and($general->original_url)->toContain('1Nl8IVH6QSp50GPbWKH-0fYuJtZlY2fN7');

    // «رابط جميع المدارس 2027» is Al-Andalus boys' primary folder, stored once.
    expect(SchoolLink::query()->where('original_url', 'like', '%1dRRFQu4CPbpn7I6RQDOFqVirxCgA54vd')->count())->toBe(1);
});

it('splits year 11 into science and literary tracks', function (): void {
    $tracks = SchoolYear::query()->where('slug', 'year-11')->firstOrFail()->tracks;

    expect($tracks->pluck('slug')->all())->toBe(['science', 'literary'])
        ->and($tracks->pluck('name')->all())->toBe(['علمي', 'أدبي']);
});

it('keeps what an admin changed when the backfill runs again', function (): void {
    $furqan = schoolsSeederSchool('qa-al-furqan');
    $furqan->update(['name' => 'الفرقان المعدّلة']);

    $edited = SchoolLink::query()->where('seed_key', 'qa-al-zubair:primary')->firstOrFail();
    $edited->update(['original_url' => 'https://example.com/edited-by-admin']);

    SchoolLink::query()->where('seed_key', 'qa-al-furqan:year-7')->delete();
    SchoolLink::query()->where('seed_key', 'qa-general:end-of-term-reviews')->delete();

    $primary = GradeLevel::query()->where('slug', 'primary')->value('id');
    $furqan->stages()->detach($primary);

    (new SchoolsSeeder)->seedMissing();

    $furqan->refresh();

    expect($furqan->name)->toBe('الفرقان المعدّلة')
        ->and($furqan->stages()->pluck('slug')->sort()->values()->all())->toBe(['preparatory', 'secondary'])
        ->and($edited->refresh()->original_url)->toBe('https://example.com/edited-by-admin')
        ->and(SchoolLink::query()->where('seed_key', 'qa-al-furqan:year-7')->exists())->toBeFalse()
        ->and(SchoolLink::query()->where('seed_key', 'qa-general:end-of-term-reviews')->exists())->toBeFalse()
        ->and(School::query()->whereNotNull('slug')->count())->toBe(15);
});

it('brings back a seeded school only when it is missing, with its stages and links', function (): void {
    // The opposite direction: without it, a `seedMissing()` that wrote nothing
    // at all would pass the test above.
    $mesaieed = schoolsSeederSchool('qa-mesaieed');
    SchoolLink::query()->where('school_id', $mesaieed->getKey())->delete();
    $mesaieed->stages()->detach();
    $mesaieed->delete();

    (new SchoolsSeeder)->seedMissing();

    $revived = schoolsSeederSchool('qa-mesaieed');

    expect($revived->stages()->count())->toBe(3)
        ->and(SchoolLink::query()->where('school_id', $revived->getKey())->count())->toBe(3);
});

it('overwrites everything in run(), which is for a fresh database only', function (): void {
    schoolsSeederSchool('qa-al-furqan')->update(['name' => 'اسم مؤقت']);
    SchoolLink::query()->where('seed_key', 'qa-al-zubair:primary')->update(['original_url' => 'https://example.com/x']);

    (new SchoolsSeeder)->run();

    expect(schoolsSeederSchool('qa-al-furqan')->name)->toBe('الفرقان')
        ->and(SchoolLink::query()->where('seed_key', 'qa-al-zubair:primary')->value('original_url'))->toBe('https://tinyurl.com/446hev77')
        ->and(SchoolLink::query()->whereNotNull('seed_key')->count())->toBe(28);
});
