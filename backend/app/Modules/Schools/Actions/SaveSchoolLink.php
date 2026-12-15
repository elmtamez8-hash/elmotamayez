<?php

declare(strict_types=1);

namespace App\Modules\Schools\Actions;

use App\Models\User;
use App\Modules\Marketplace\Models\GradeLevel;
use App\Modules\Marketplace\Models\SchoolYear;
use App\Modules\Marketplace\Models\SchoolYearTrack;
use App\Modules\Schools\Enums\LinkShows;
use App\Modules\Schools\Models\School;
use App\Modules\Schools\Models\SchoolLink;
use App\Shared\Actions\Action;
use DomainException;
use Illuminate\Support\Facades\Gate;

/**
 * Create or change one school link, or one general link (spec 041 · FR-014,
 * FR-014أ, FR-014ب, FR-016 · research A3).
 *
 * ⚠️ THE ONE WRITER OF `school_links` OUTSIDE THE SEEDER. The relation manager's
 * create and edit, every inline column, and the general-links screen all land
 * here — and an inline column above all, because Filament's
 * `updateTableColumnState()` writes with NO policy check of its own
 * (`HasColumns.php:124-160`). So the permission is asked again here, whoever
 * called.
 *
 * ⚠️ THE ROW IS VALIDATED WHOLE, NEVER THE ONE FIELD THAT CHANGED. An inline edit
 * sends one column; the rules span two (`shows = resolved` needs a resolved url,
 * the track needs the year). Checking only the changed field would let an admin
 * clear `resolved_url` under a link that still shows it — a student sent to an
 * empty string. So `$data` is laid over the stored row, and the merge is checked.
 *
 * ⚠️ `https://` IS CHECKED HERE ON THE TRIMMED VALUE, NOT ONLY BY THE FORM'S
 * `->rules()`. A `javascript:` url reaches a student as a link they tap; the
 * form is one of three doors.
 *
 * `country` and `grade_level_id` are DERIVED, never taken: a school link
 * carries its school's country, and a year link carries its year's stage. A
 * general link (`$school` null on create) carries a country and no stage, year
 * or track at all — the shelf reads it by country alone.
 */
class SaveSchoolLink extends Action
{
    public const MAX_URL = 2048;

    public const MAX_TITLE = 80;

    /**
     * @param  array<string, mixed>  $data  any of: title, original_url, resolved_url, shows, sort_order,
     *                                      grade_level_id, school_year_id, school_year_track_id, country (general only)
     */
    public function handle(User $actor, array $data, ?SchoolLink $link = null, ?School $school = null): SchoolLink
    {
        Gate::forUser($actor)->authorize($link === null ? 'create' : 'update', $link ?? SchoolLink::class);

        // An existing link keeps the school it was made under: a payload cannot move it.
        if ($link !== null) {
            $school = $link->school_id === null ? null : School::query()->find($link->school_id);
        }

        $current = $link === null ? [] : [
            'title' => $link->title,
            'original_url' => $link->original_url,
            'resolved_url' => $link->resolved_url,
            'shows' => $link->shows->value,
            'sort_order' => $link->sort_order,
            'grade_level_id' => $link->grade_level_id,
            'school_year_id' => $link->school_year_id,
            'school_year_track_id' => $link->school_year_track_id,
            'country' => $link->country,
        ];
        $row = array_merge($current, $data);

        $attributes = [
            'title' => self::title($row['title'] ?? null),
            'original_url' => self::httpsUrl($row['original_url'] ?? null, required: true),
            'resolved_url' => self::httpsUrl($row['resolved_url'] ?? null, required: false),
            'sort_order' => self::sortOrder($row['sort_order'] ?? 0),
        ];

        $shows = $row['shows'] ?? LinkShows::Original->value;
        $shows = $shows instanceof LinkShows ? $shows : LinkShows::tryFrom((string) $shows);
        if ($shows === null) {
            throw new DomainException('اختر أيّ الرابطين يظهر للطالب.');
        }
        if ($shows === LinkShows::Resolved && $attributes['resolved_url'] === null) {
            throw new DomainException('لا يظهر «الرابط النهائي» إلّا إن كان مكتوباً.');
        }
        $attributes['shows'] = $shows;

        $attributes += $school === null ? self::general($row) : self::placement($school, $row);

        if ($link === null) {
            return SchoolLink::query()->create($attributes);
        }

        $link->fill($attributes)->save();

        return $link;
    }

    /**
     * A url a student may be sent to: `https://` with a host, or nothing.
     */
    public static function httpsUrl(mixed $value, bool $required): ?string
    {
        $url = is_string($value) ? trim($value) : '';

        if ($url === '') {
            if ($required) {
                throw new DomainException('اكتب الرابط.');
            }

            return null;
        }

        $host = parse_url($url, PHP_URL_HOST);

        if (strlen($url) > self::MAX_URL
            || ! str_starts_with(strtolower($url), 'https://')
            || preg_match('/[\s\x00-\x1F\x7F]/', $url) === 1
            || ! is_string($host) || $host === ''
            || filter_var($url, FILTER_VALIDATE_URL) === false) {
            throw new DomainException('الرابط يجب أن يبدأ بـ https:// وأن يكون صالحاً.');
        }

        return $url;
    }

    private static function title(mixed $value): ?string
    {
        $title = is_string($value) ? trim($value) : '';

        if ($title === '') {
            return null;
        }
        if (mb_strlen($title) > self::MAX_TITLE) {
            throw new DomainException('العنوان '.self::MAX_TITLE.' حرفاً على الأكثر.');
        }

        return $title;
    }

    private static function sortOrder(mixed $value): int
    {
        if ($value === null || $value === '') {
            return 0;
        }
        if (! is_numeric($value) || (int) $value != $value || (int) $value < 0 || (int) $value > 65535) {
            throw new DomainException('الترتيب رقم صحيح من 0 إلى 65535.');
        }

        return (int) $value;
    }

    /**
     * A general link: a country, and no stage, year or track (FR-016).
     *
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private static function general(array $row): array
    {
        $country = strtoupper(trim((string) ($row['country'] ?? '')));

        if (preg_match('/^[A-Z]{2}$/', $country) !== 1) {
            throw new DomainException('اكتب رمز الدولة من حرفين، مثل QA.');
        }

        return [
            'school_id' => null,
            'country' => $country,
            'grade_level_id' => null,
            'school_year_id' => null,
            'school_year_track_id' => null,
        ];
    }

    /**
     * A school link: a stage, optionally a year inside it, optionally a track
     * inside that year. The year decides the stage when both are sent.
     *
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private static function placement(School $school, array $row): array
    {
        $stageId = self::id($row['grade_level_id'] ?? null);
        $yearId = self::id($row['school_year_id'] ?? null);
        $trackId = self::id($row['school_year_track_id'] ?? null);

        if ($yearId !== null) {
            $year = SchoolYear::query()->find($yearId, ['id', 'grade_level_id']);
            if ($year === null) {
                throw new DomainException('الصف المختار غير موجود.');
            }
            if ($stageId !== null && $stageId !== (int) $year->grade_level_id) {
                throw new DomainException('الصف المختار ليس من المرحلة المختارة.');
            }
            $stageId = (int) $year->grade_level_id;
        }

        if ($stageId === null || ! GradeLevel::query()->whereKey($stageId)->exists()) {
            throw new DomainException('اختر مرحلة اللينك.');
        }

        if ($trackId !== null) {
            if ($yearId === null) {
                throw new DomainException('المسار يُختار مع صفّ.');
            }
            $trackYear = SchoolYearTrack::query()->whereKey($trackId)->value('school_year_id');
            if ($trackYear === null || (int) $trackYear !== $yearId) {
                throw new DomainException('المسار المختار ليس من الصف المختار.');
            }
        }

        return [
            'school_id' => (int) $school->getKey(),
            'country' => strtoupper($school->country),
            'grade_level_id' => $stageId,
            'school_year_id' => $yearId,
            'school_year_track_id' => $trackId,
        ];
    }

    private static function id(mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (! is_numeric($value) || (int) $value < 1) {
            throw new DomainException('قيمة غير صالحة.');
        }

        return (int) $value;
    }
}
