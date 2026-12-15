<?php

declare(strict_types=1);

namespace App\Modules\Schools\Database\Seeders;

use App\Modules\Marketplace\Models\GradeLevel;
use App\Modules\Marketplace\Models\SchoolYear;
use App\Modules\Marketplace\Models\SchoolYearTrack;
use App\Modules\Schools\Enums\LinkShows;
use App\Modules\Schools\Models\School;
use App\Modules\Schools\Models\SchoolLink;
use Illuminate\Database\Seeder;
use Illuminate\Support\Collection;
use RuntimeException;

/**
 * The fifteen Qatari schools and their book links the owner sent on 2026-12-15
 * (spec 041 · FR-022, `specs/041-school-books/seed-source.md`, final table).
 *
 * ⚠️ TWO MODES, LIKE EVERY RUNTIME CATALOGUE IN THIS TREE (`database.md`).
 * `run()` overwrites and belongs to `migrate:fresh --seed`. `seedMissing()` is
 * the ONLY mode a deploy may call — every school and link is editable from
 * `/admin`, and an overwrite on release would undo an admin's work.
 *
 * ⚠️ AND `seedMissing()` IS NARROWER THAN `firstOrCreate` ON EVERY ROW, ON
 * PURPOSE. An admin who renamed a school, edited a url, deleted a link or
 * detached a stage must find it that way after the next deploy:
 *  - a school is found by its `slug` and never updated;
 *  - its stages are attached ONLY when the school was created by this very call
 *    (`wasRecentlyCreated`), so a detached stage stays detached;
 *  - its links are written ONLY alongside a school created by this call, and a
 *    `seed_key` that already exists is never touched — so a deleted link is not
 *    revived and an edited one is not reset;
 *  - the general link (no school) is written only into a catalogue that had no
 *    seeded school at all before this call, for the same reason.
 *
 * ⚠️ AN UNKNOWN STAGE, YEAR OR TRACK THROWS rather than being skipped: the
 * backfill runs once, so a skipped row would be missing for the life of the
 * deployment, silently.
 *
 * ⚠️ `shows` IS `original` ON EVERY SEEDED LINK (FR-014أ): the student opens
 * what the owner sent. `resolved_url` is where it led on 2026-12-15 — equal to
 * the original for a direct Drive link, and NULL for the four shorteners that
 * refused an automated request with 403 (`2u.pw`, three `t.ly`). Every
 * `&lpmkr=…` tracking suffix was stripped from the resolved OneDrive urls.
 */
class SchoolsSeeder extends Seeder
{
    private const COUNTRY = 'QA';

    public function run(): void
    {
        $this->write(overwrite: true);
    }

    public function seedMissing(): void
    {
        $this->write(overwrite: false);
    }

    private function write(bool $overwrite): void
    {
        $stages = GradeLevel::query()->pluck('id', 'slug')->all();
        $years = SchoolYear::query()->get(['id', 'slug', 'grade_level_id'])->keyBy('slug');
        $tracks = SchoolYearTrack::query()
            ->join('school_years', 'school_years.id', '=', 'school_year_tracks.school_year_id')
            ->get(['school_year_tracks.id as id', 'school_year_tracks.slug as slug', 'school_years.slug as year_slug'])
            ->mapWithKeys(fn (SchoolYearTrack $track): array => [
                $track->getAttribute('year_slug').':'.$track->slug => (int) $track->id,
            ])
            ->all();

        // Read BEFORE any school is written: «was this catalogue empty?» decides
        // whether the general link may be seeded by `seedMissing()`.
        $freshCatalogue = ! School::query()->whereNotNull('slug')->exists();

        /** @var array<string, School> $writable  slug ⇒ a school whose links may be written now */
        $writable = [];

        foreach (self::SCHOOLS as [$slug, $name, $stageSlugs, $order]) {
            $stageIds = array_map(function (string $stage) use ($stages, $slug): int {
                if (! isset($stages[$stage])) {
                    throw new RuntimeException("SchoolsSeeder: school [{$slug}] names an unknown stage [{$stage}].");
                }

                return (int) $stages[$stage];
            }, $stageSlugs);

            $attributes = [
                'name' => $name,
                'country' => self::COUNTRY,
                'is_active' => true,
                'sort_order' => $order,
            ];

            if ($overwrite) {
                $school = School::query()->updateOrCreate(['slug' => $slug], $attributes);
                $school->stages()->sync($stageIds);
                $writable[$slug] = $school;

                continue;
            }

            $school = School::query()->firstOrCreate(['slug' => $slug], $attributes);

            if ($school->wasRecentlyCreated) {
                $school->stages()->attach($stageIds);
                $writable[$slug] = $school;
            }
        }

        foreach (self::LINKS as [$seedKey, $schoolSlug, $stage, $year, $track, $original, $resolved, $title, $order]) {
            $row = $this->linkRow($seedKey, $schoolSlug, $stage, $year, $track, $stages, $years, $tracks);

            if ($schoolSlug === null) {
                // The general link: only into a catalogue that was empty.
                if (! $overwrite && ! $freshCatalogue) {
                    continue;
                }

                $school = null;
            } elseif (isset($writable[$schoolSlug])) {
                $school = $writable[$schoolSlug];
            } else {
                // `seedMissing()` on a school that already existed: hands off.
                continue;
            }

            $attributes = $row + [
                'school_id' => $school?->getKey(),
                'country' => self::COUNTRY,
                'title' => $title,
                'original_url' => $original,
                'resolved_url' => $resolved,
                'shows' => LinkShows::Original,
                'sort_order' => $order,
            ];

            if ($overwrite) {
                SchoolLink::query()->updateOrCreate(['seed_key' => $seedKey], $attributes);

                continue;
            }

            SchoolLink::query()->firstOrCreate(['seed_key' => $seedKey], $attributes);
        }
    }

    /**
     * The stage, year and track ids of one seeded link, checked against each
     * other — a year outside the link's stage, or a track outside its year, is a
     * bug in this file and stops the deploy.
     *
     * @param  array<string, int|string>  $stages
     * @param  Collection<string, SchoolYear>  $years
     * @param  array<string, int>  $tracks
     * @return array{grade_level_id: int|null, school_year_id: int|null, school_year_track_id: int|null}
     */
    private function linkRow(
        string $seedKey,
        ?string $schoolSlug,
        ?string $stage,
        ?string $year,
        ?string $track,
        array $stages,
        Collection $years,
        array $tracks,
    ): array {
        if ($schoolSlug === null) {
            return ['grade_level_id' => null, 'school_year_id' => null, 'school_year_track_id' => null];
        }

        if ($stage === null || ! isset($stages[$stage])) {
            throw new RuntimeException("SchoolsSeeder: link [{$seedKey}] names an unknown stage [{$stage}].");
        }

        $stageId = (int) $stages[$stage];
        $yearId = null;
        $trackId = null;

        if ($year !== null) {
            $yearRow = $years->get($year);

            if ($yearRow === null || $yearRow->grade_level_id !== $stageId) {
                throw new RuntimeException("SchoolsSeeder: link [{$seedKey}] names a year [{$year}] outside its stage [{$stage}].");
            }

            $yearId = (int) $yearRow->id;
        }

        if ($track !== null) {
            if ($year === null || ! isset($tracks[$year.':'.$track])) {
                throw new RuntimeException("SchoolsSeeder: link [{$seedKey}] names an unknown track [{$track}] of year [{$year}].");
            }

            $trackId = $tracks[$year.':'.$track];
        }

        return ['grade_level_id' => $stageId, 'school_year_id' => $yearId, 'school_year_track_id' => $trackId];
    }

    /**
     * `[slug, name, stages, sort order]` — the final table of seed-source.md.
     *
     * The slug is the seed key and never changes; the name carries no stage
     * («الزبير», not «الزبير الابتدائية») because one name is one school across
     * every stage it serves (owner decision 2026-12-15).
     *
     * @var list<array{0: string, 1: string, 2: list<string>, 3: int}>
     */
    private const SCHOOLS = [
        ['qa-mesaieed', 'مسيعيد', ['primary', 'preparatory', 'secondary'], 10],
        ['qa-andalus-girls', 'الأندلس بنات', ['primary', 'preparatory', 'secondary'], 20],
        ['qa-umm-al-qura', 'أم القرى', ['primary'], 30],
        ['qa-al-zubair', 'الزبير', ['primary'], 40],
        ['qa-jaber-bin-hayyan', 'جابر بن حيان', ['primary'], 50],
        ['qa-ibn-al-haitham', 'ابن الهيثم', ['primary'], 60],
        ['qa-andalus-boys', 'الأندلس بنين', ['primary', 'preparatory'], 70],
        ['qa-al-furqan', 'الفرقان', ['primary', 'preparatory', 'secondary'], 80],
        ['qa-khalid-bin-ahmed', 'خالد بن أحمد', ['preparatory'], 90],
        ['qa-abu-bakr', 'أبو بكر الصديق', ['preparatory'], 100],
        ['qa-osama-bin-zaid', 'أسامة بن زيد', ['preparatory'], 110],
        ['qa-salah-al-din', 'صلاح الدين', ['preparatory'], 120],
        ['qa-al-shahaniya', 'الشحانية', ['preparatory', 'secondary'], 130],
        ['qa-jassim-bin-hamad', 'جاسم بن حمد', ['secondary'], 140],
        ['qa-ahmed-bin-mohammed', 'أحمد بن محمد', ['secondary'], 150],
    ];

    private const DRIVE = 'https://drive.google.com/drive/folders/';

    private const MESAIEED = 'https://qatareducation-my.sharepoint.com/personal/s_mohammed2811_education_qa/_layouts/15/guestaccess.aspx?share=cgosAzIsvVWTTaqt8EEs_pdeEgUD9bXz-Q844P_uWl42JgPEKw&fallback=1';

    private const ZUBAIR = 'https://qatareducation-my.sharepoint.com/personal/e_abdulmaguid0904_education_qa/_layouts/15/onedrive.aspx?id=%2Fpersonal%2Fe%5Fabdulmaguid0904%5Feducation%5Fqa%2FDocuments%2F%D9%85%D9%84%D9%81%D8%A7%D8%AA%20%D8%A3%D9%88%D9%84%D9%8A%D8%A7%D8%A1%20%D8%A7%D9%84%D8%A3%D9%85%D9%88%D8%B126%2D27%2F%D8%A7%D9%84%D8%AA%D8%AF%D8%B1%D9%8A%D8%A8%D8%A7%D8%AA%20%D8%A7%D9%84%D8%A5%D8%AB%D8%B1%D8%A7%D8%A6%D9%8A%D8%A9%20%2D%20%D8%A5%D8%AC%D8%A7%D8%A8%D8%A7%D8%AA%20%D9%85%D8%B5%D8%AF%D8%B1%20%D8%A7%D9%84%D8%AA%D8%B9%D9%84%D9%85&ga=1&share=cgqqS6AG9V75Sodmjnaxh_HLEgUDXBn2Pyro5jdNaWrtK_ETfg';

    private const JABER = 'https://qatareducation-my.sharepoint.com/personal/i_mohamed1710_education_qa/_layouts/15/onedrive.aspx?id=%2Fpersonal%2Fi%5Fmohamed1710%5Feducation%5Fqa%2FDocuments%2F%D9%85%D8%AF%D8%B1%D8%B3%D8%A9%20%D8%AC%D8%A7%D8%A8%D8%B1%20%D8%A8%D9%86%20%D8%AD%D9%8A%D8%A7%D9%86%2F%D8%B4%D8%A6%D9%88%D9%86%20%D8%A7%D9%84%D8%B7%D9%84%D8%A7%D8%A8%20%2D%20%D9%88%D8%A7%D9%84%D8%AA%D8%B3%D8%AC%D9%8A%D9%84%2F%D8%AA%D9%82%D8%B3%D9%8A%D9%85%20%D8%A7%D9%84%D9%84%D8%AC%D8%A7%D9%86%2F2026%2D2027%2F%D9%86%20%D9%81%20%D8%A7%D9%84%D8%A7%D9%88%D9%84%202026%2D2027%2F%D8%A7%D9%84%D8%AF%D8%B1%D9%88%D8%B3%20%D8%A7%D9%84%D9%85%D9%82%D8%B1%D8%B1%D8%A9%20%2D%20%D8%A7%D9%84%D8%AA%D8%AF%D8%B1%D9%8A%D8%A8%D8%A7%D8%AA%20%D8%A7%D9%84%D8%A7%D8%AB%D8%B1%D8%A7%D8%A6%D9%8A%D8%A9&ga=1&share=cgoVbB1KSOskSqcgULDk4pn0EgUDM0w12I8kslwajQiISynTUw';

    private const HAITHAM = 'https://qatareducation-my.sharepoint.com/personal/m_allozy2508_education_qa/_layouts/15/onedrive.aspx?id=%2Fpersonal%2Fm%5Fallozy2508%5Feducation%5Fqa%2FDocuments%2F00%2D%D9%85%D8%AF%D8%B1%D8%B3%D8%A9%20%D8%A7%D8%A8%D9%86%20%D8%A7%D9%84%D9%87%D9%8A%D8%AB%D9%85%20%D8%A7%D9%84%D8%A7%D8%A8%D8%AA%D8%AF%D8%A7%D8%A6%D9%8A%D8%A9%20%D9%84%D9%84%D8%A8%D9%86%D9%8A%D9%86%2F04%20%D9%83%D9%84%20%D9%85%D8%A7%20%D9%8A%D8%AA%D8%B9%D9%84%D9%82%20%D8%A8%D8%A7%D9%84%D8%A7%D8%AE%D8%AA%D8%A8%D8%A7%D8%B1%D8%A7%D8%AA%2F02%20%D9%86%D9%87%D8%A7%D9%8A%D8%A9%20%D8%A7%D9%84%D9%81%D8%B5%D9%84%20%D8%A7%D9%84%D8%A3%D9%88%D9%84&ga=1&share=cgqUg_Y0hJ1xQrzYY_CkMJqKEgUD5oUQhgdAyPIX8oJW7-XRgg';

    private const KHALID = 'https://qatareducation-my.sharepoint.com/personal/e_alkhateib0812_education_qa/_layouts/15/onedrive.aspx?id=%2Fpersonal%2Fe%5Falkhateib0812%5Feducation%5Fqa%2FDocuments%2FKBA%2F2026%2D2027%2F%D9%85%D8%B1%D8%A7%D8%AC%D8%B9%D8%A7%D8%AA%20%D9%86%D9%87%D8%A7%D9%8A%D8%A9%20%D8%A7%D9%84%D9%81%D8%B5%D9%84%20%D8%A7%D9%84%D8%A7%D9%88%D9%84&ga=1&share=cgp0fjyTrq0bQJESOcM-T__lEgUDk_cEwR45eg1MULgjsK2ESg';

    private const ABU_BAKR = 'https://qatareducation-my.sharepoint.com/personal/m_farag_education_qa/_layouts/15/onedrive.aspx?id=%2Fpersonal%2Fm%5Ffarag%5Feducation%5Fqa%2FDocuments%2F2026%2D2027%2F06%2D%D9%85%D8%B1%D8%A7%D8%AC%D8%B9%D8%A7%D8%AA%20%D9%86%D9%87%D8%A7%D9%8A%D8%A9%20%D8%A7%D9%84%D9%81%D8%B5%D9%84%20%D8%A7%D9%84%D8%AF%D8%B1%D8%A7%D8%B3%D9%8A%20%D8%A7%D9%84%D8%A3%D9%88%D9%84%20%2D%20%20%D8%A7%D9%84%D8%B7%D9%84%D8%A7%D8%A8%20%202026%2D2027&ga=1&share=cgqDNOP78z2dSowq__CpUBmNEgUD4BLjdPfiJINTSu5xysvSFQ';

    private const OSAMA = 'https://qatareducation-my.sharepoint.com/personal/a_hamza1007_education_qa/_layouts/15/onedrive.aspx?id=%2Fpersonal%2Fa%5Fhamza1007%5Feducation%5Fqa%2FDocuments%2F%D9%85%D8%AF%D8%B1%D8%B3%D8%A9%20%D8%A3%D8%B3%D8%A7%D9%85%D8%A9%20%D8%A8%D9%86%20%D8%B2%D9%8A%D8%AF%202024%2F%D9%85%D8%AF%D8%B1%D8%B3%D8%A9%20%D8%A3%D8%B3%D8%A7%D9%85%D8%A9%2026%2D27%2F%D8%A7%D9%84%D9%85%D9%86%D8%B3%D9%82%2F%D9%85%D8%B1%D8%A7%D8%AC%D8%B9%D8%A7%D8%AA%20%D9%86%D9%87%D8%A7%D9%8A%D8%A9%20%D8%A7%D9%84%D9%81%D8%B5%D9%84%20%D8%A7%D9%84%D8%A3%D9%88%D9%84&ga=1&share=cgr3fx9Tyg4cQ5-16fTg1pYFEgUDldArCffhU-qmAupu_8nSlw';

    private const SALAH = 'https://qatareducation-my.sharepoint.com/personal/a_zein0308_education_qa/_layouts/15/onedrive.aspx?id=%2Fpersonal%2Fa%5Fzein0308%5Feducation%5Fqa%2FDocuments%2FDesktop%2F%D8%A3%D9%88%D8%B1%D8%A7%D9%82%20%D8%B9%D9%85%D9%84%20%D8%A7%D8%AB%D8%B1%D8%A7%D8%A6%D9%8A%D8%A9%20%D9%86%D9%87%D8%A7%D9%8A%D8%A9%20%D8%A7%D9%84%D9%81%D8%B5%D9%84%20%D8%A7%D9%84%D8%AF%D8%B1%D8%A7%D8%B3%D9%8A%20%D8%A7%D9%84%D8%A7%D9%88%D9%84&ga=1&share=cgoS0Dbp4kBiQ5aa9yWiIwNqEgUDr0EVnF_AWVfWtdXikO2voA';

    private const SHAHANIYA = 'https://qatareducation-my.sharepoint.com/personal/a_ramdan_education_qa/_layouts/15/onedrive.aspx?id=%2Fpersonal%2Fa%5Framdan%5Feducation%5Fqa%2FDocuments%2F%D8%A7%D9%84%D8%AA%D8%B9%D9%84%D9%8A%D9%85%20%D8%A7%D9%84%D8%A7%D9%84%D9%83%D8%AA%D8%B1%D9%88%D9%86%D9%8A%2F2026%2D2027%20%D8%A7%D9%84%D8%AA%D8%B9%D9%84%D9%8A%D9%85%20%D8%A7%D9%84%D8%A7%D9%84%D9%83%D8%AA%D8%B1%D9%88%D9%86%D9%8A%2F%D8%B4%D8%BA%D9%84%20%D8%A7%D9%84%D9%85%D8%AF%D8%B1%D8%B3%D8%A9%2F%D8%A7%D9%88%D8%B1%D8%A7%D9%82%20%D8%A7%D9%84%D8%B9%D9%85%D9%84%20%D9%86%D9%87%D8%A7%D9%8A%D8%A9%20%D8%A7%D9%84%D9%81%D8%B5%D9%84%20%D8%A7%D9%84%D8%A7%D9%88%D9%84%2F%D8%A7%D9%84%D9%86%D8%B5%D9%81%20%D8%A7%D9%84%D8%AB%D8%A7%D9%86%D9%8A%20%D9%85%D9%86%20%D8%A7%D9%84%D9%85%D9%86%D9%87%D8%AC&ga=1&share=cgoHHD9QuGP8RalF7B172shZEgUDzFc6jjnJghZZ16DOpDy9JQ';

    private const JASSIM = 'https://qatareducation-my.sharepoint.com/personal/h_benamara1505_education_qa/_layouts/15/onedrive.aspx?id=%2Fpersonal%2Fh%5Fbenamara1505%5Feducation%5Fqa%2FDocuments%2F%D9%85%D8%B0%D9%83%D8%B1%D8%A7%D8%AA%20%D8%A7%D8%AB%D8%B1%D8%A7%D8%A6%D9%8A%D8%A9%20%D9%88%20%D8%AA%D9%82%D8%A7%D9%88%D9%8A%D9%85%20%D8%A7%D8%AE%D8%AA%D8%A8%D8%A7%D8%B1%D8%A7%D8%AA%20%D9%86%D9%87%D8%A7%D9%8A%D8%A9%20%D8%A7%D9%84%D9%81%D8%B5%D9%84%20%D8%A7%D9%84%D8%A3%D9%88%D9%84%2026%2D27&ga=1&share=cgrBiiJhP5XdRperl-jHD2UoEgUD6KNjZqwiAjgKtF4LAyTpgg';

    private const AHMED = 'https://qatareducation-my.sharepoint.com/personal/a_abdellatif2902_education_qa/_layouts/15/onedrive.aspx?id=%2Fpersonal%2Fa%5Fabdellatif2902%5Feducation%5Fqa%2FDocuments%2F%D8%B1%D9%88%D8%A7%D8%A8%D8%B7%20%D8%B1%D8%B3%D8%A7%D8%A6%D9%84%2F2026%2D2027%2F%D8%A7%D9%84%D8%A3%D9%88%D8%B1%D8%A7%D9%82%20%D8%A7%D9%84%D8%A7%D8%AB%D8%B1%D8%A7%D8%A6%D9%8A%D8%A9%2F%D8%A7%D9%84%D8%A3%D9%88%D8%B1%D8%A7%D9%82%20%D8%A7%D9%84%D8%A7%D8%AB%D8%B1%D8%A7%D8%A6%D9%8A%D8%A9%20%D9%86%D9%87%D8%A7%D9%8A%D8%A9%20%D8%A7%D9%84%D9%81%D8%B5%D9%841&ga=1&share=cgqGEcVqMAwvTI7HlEuLuEYjEgUDs6q2Wv3C6SAm1GDsKsUpwg';

    /**
     * `[seed key, school slug|null, stage, year, track, original url, resolved
     * url|null, title, sort order]`.
     *
     * One row per stage for a school whose one folder serves several (Mesaieed,
     * Al-Andalus girls, Shahaniya): a school link always names a stage, and NULL
     * is the general link's alone. «رابط جميع المدارس 2027» is the same Drive
     * folder as Al-Andalus boys' primary link, so it is stored once, as that.
     *
     * @var list<array{0: string, 1: string|null, 2: string|null, 3: string|null, 4: string|null, 5: string, 6: string|null, 7: string|null, 8: int}>
     */
    private const LINKS = [
        ['qa-mesaieed:primary', 'qa-mesaieed', 'primary', null, null, 'https://url4u.org/lHXa8K', self::MESAIEED, null, 10],
        ['qa-mesaieed:preparatory', 'qa-mesaieed', 'preparatory', null, null, 'https://url4u.org/lHXa8K', self::MESAIEED, null, 20],
        ['qa-mesaieed:secondary', 'qa-mesaieed', 'secondary', null, null, 'https://url4u.org/lHXa8K', self::MESAIEED, null, 30],

        ['qa-andalus-girls:primary', 'qa-andalus-girls', 'primary', null, null, self::DRIVE.'11NKRQOcL1wkBhhBemHKKamvyC58xz2xG', self::DRIVE.'11NKRQOcL1wkBhhBemHKKamvyC58xz2xG', null, 10],
        ['qa-andalus-girls:preparatory', 'qa-andalus-girls', 'preparatory', null, null, self::DRIVE.'11NKRQOcL1wkBhhBemHKKamvyC58xz2xG', self::DRIVE.'11NKRQOcL1wkBhhBemHKKamvyC58xz2xG', null, 20],
        ['qa-andalus-girls:secondary', 'qa-andalus-girls', 'secondary', null, null, self::DRIVE.'11NKRQOcL1wkBhhBemHKKamvyC58xz2xG', self::DRIVE.'11NKRQOcL1wkBhhBemHKKamvyC58xz2xG', null, 30],

        // 403 to an automated request: kept as the owner sent it.
        ['qa-umm-al-qura:primary', 'qa-umm-al-qura', 'primary', null, null, 'https://2u.pw/d5ZFcu', null, null, 10],
        ['qa-al-zubair:primary', 'qa-al-zubair', 'primary', null, null, 'https://tinyurl.com/446hev77', self::ZUBAIR, null, 10],
        ['qa-jaber-bin-hayyan:primary', 'qa-jaber-bin-hayyan', 'primary', null, null, 'https://link.edu.gov.qa/aaGMfM', self::JABER, null, 10],
        ['qa-ibn-al-haitham:primary', 'qa-ibn-al-haitham', 'primary', null, null, 'https://link.edu.gov.qa/v5BABf', self::HAITHAM, null, 10],

        // Also «رابط جميع المدارس 2027» — the same folder (seed-source.md).
        ['qa-andalus-boys:primary', 'qa-andalus-boys', 'primary', null, null, self::DRIVE.'1dRRFQu4CPbpn7I6RQDOFqVirxCgA54vd', self::DRIVE.'1dRRFQu4CPbpn7I6RQDOFqVirxCgA54vd', null, 10],
        ['qa-andalus-boys:preparatory', 'qa-andalus-boys', 'preparatory', null, null, 'https://tinyurl.com/5n9awm8t', self::DRIVE.'1413zQ2iOFnTZtX2CDT1IKd7MZw5-I89s', null, 20],

        ['qa-al-furqan:primary', 'qa-al-furqan', 'primary', null, null, self::DRIVE.'1PH-4dZVuN2g6WXmfbh9zDC1tJbbAFy-h', self::DRIVE.'1PH-4dZVuN2g6WXmfbh9zDC1tJbbAFy-h', null, 10],
        // 403 to an automated request: kept as the owner sent them.
        ['qa-al-furqan:year-7', 'qa-al-furqan', 'preparatory', 'year-7', null, 'https://t.ly/m41ev', null, null, 20],
        ['qa-al-furqan:year-8', 'qa-al-furqan', 'preparatory', 'year-8', null, 'https://t.ly/4IKJQ', null, null, 30],
        ['qa-al-furqan:year-9', 'qa-al-furqan', 'preparatory', 'year-9', null, 'https://t.ly/ZtCBb', null, null, 40],
        ['qa-al-furqan:year-10', 'qa-al-furqan', 'secondary', 'year-10', null, self::DRIVE.'1x0PZ4LWT1agdSzON113SXwYj0sjYfkcl', self::DRIVE.'1x0PZ4LWT1agdSzON113SXwYj0sjYfkcl', null, 50],
        ['qa-al-furqan:year-11:science', 'qa-al-furqan', 'secondary', 'year-11', 'science', self::DRIVE.'1piwaADDtjweilzV4KPc80EFTte3UjME1', self::DRIVE.'1piwaADDtjweilzV4KPc80EFTte3UjME1', null, 60],
        ['qa-al-furqan:year-11:literary', 'qa-al-furqan', 'secondary', 'year-11', 'literary', self::DRIVE.'1ypviDj183Q0A84h1xh8gsmCymCz7p2qT', self::DRIVE.'1ypviDj183Q0A84h1xh8gsmCymCz7p2qT', null, 70],

        ['qa-khalid-bin-ahmed:preparatory', 'qa-khalid-bin-ahmed', 'preparatory', null, null, 'https://lus.qa/J2ovn', self::KHALID, null, 10],
        ['qa-abu-bakr:preparatory', 'qa-abu-bakr', 'preparatory', null, null, 'https://tinyurl.com/4hm3cfyh', self::ABU_BAKR, null, 10],
        ['qa-osama-bin-zaid:preparatory', 'qa-osama-bin-zaid', 'preparatory', null, null, 'https://link.edu.gov.qa/OmGiwy', self::OSAMA, null, 10],
        ['qa-salah-al-din:preparatory', 'qa-salah-al-din', 'preparatory', null, null, 'https://link.edu.gov.qa/LJUgHs', self::SALAH, null, 10],

        // One folder for both stages: written twice, once per stage.
        ['qa-al-shahaniya:preparatory', 'qa-al-shahaniya', 'preparatory', null, null, 'https://link.edu.gov.qa/pG0Tx1', self::SHAHANIYA, null, 10],
        ['qa-al-shahaniya:secondary', 'qa-al-shahaniya', 'secondary', null, null, 'https://link.edu.gov.qa/pG0Tx1', self::SHAHANIYA, null, 20],

        ['qa-jassim-bin-hamad:secondary', 'qa-jassim-bin-hamad', 'secondary', null, null, 'https://8rwj.short.gy/yt6tux', self::JASSIM, null, 10],
        ['qa-ahmed-bin-mohammed:secondary', 'qa-ahmed-bin-mohammed', 'secondary', null, null, 'https://tinyurl.com/mrxv3h9w', self::AHMED, null, 10],

        // The general link: every Qatari student, whatever their school (FR-016).
        ['qa-general:end-of-term-reviews', null, null, null, null, self::DRIVE.'1Nl8IVH6QSp50GPbWKH-0fYuJtZlY2fN7', self::DRIVE.'1Nl8IVH6QSp50GPbWKH-0fYuJtZlY2fN7', 'جميع المدارس والمواد / مراجعات نهاية الفصل', 10],
    ];
}
