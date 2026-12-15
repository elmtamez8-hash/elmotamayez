<?php

declare(strict_types=1);

namespace App\Modules\Identity\Http\Requests;

use App\Models\User;
use App\Modules\Identity\Models\StudentProfile;
use App\Modules\Identity\Rules\OfferedSchool;
use App\Modules\Identity\Rules\TrackOfYear;
use App\Modules\Marketplace\Models\Region;
use App\Modules\Marketplace\Models\SchoolYear;
use App\Modules\Marketplace\Support\SchoolYearDirectory;
use App\Shared\Contracts\SchoolDirectory;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * `PATCH /me/student-profile` — what a student corrects about their studies
 * after signup: the year, the region, and (spec 041 · US4) the school and track.
 *
 * ⚠️ PARTIAL (research A6): a key that is not sent stays as it is. The settings
 * form sends the year and the region; the dashboard card sends the school keys
 * only. Before 041 both year and region were required on every save, which the
 * card could not have honoured.
 *
 * ⚠️ «ONE OF THE TWO» (a school from the list, or the name of one that is not)
 * applies only when the request SENDS a school key. A year that moves to a stage
 * the stored school does not serve keeps that school until the student picks
 * another (spec edge case «عدّى سنة ودخل مرحلة جديدة») — the shelf says
 * `needs_school` meanwhile. Refusing the year change instead would leave the
 * student filed in last year's class until they found their new school.
 *
 * ⛔ The date of birth and the guardian contact are deliberately not here — see
 * `StudentProfileController`.
 */
class UpdateStudentStudiesRequest extends FormRequest
{
    /** The three school keys (spec 041), stripped together outside a required country. */
    private const SCHOOL_KEYS = ['school_uuid', 'school_name', 'school_year_track_slug'];

    /**
     * 403 with a sentence, not 404: the account exists and is signed in, it
     * merely has no student profile. Asked here rather than in the controller
     * because the rules below read the stored profile.
     */
    public function authorize(): bool
    {
        return $this->profile() !== null;
    }

    protected function failedAuthorization(): never
    {
        throw new AuthorizationException('لا يوجد ملف طالب لهذا الحساب.');
    }

    protected function prepareForValidation(): void
    {
        /*
        | Outside a country where the school is required the three keys are not
        | asked, so they are not stored — stripped before any rule runs, the
        | same as at signup. The country is the ACCOUNT's, never the payload's.
        */
        if (! $this->schoolRequired()) {
            $this->replace($this->except(self::SCHOOL_KEYS));
        }
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $profile = $this->profile();

        /*
        | ⚠️ The same predicates signup uses: `activelyOffered()` for the year and
        | `is_active` for the region. A door that trusted one list while the
        | screen showed another is the «two answers to one question» spec 022
        | already paid for.
        |
        | The year turns REQUIRED when a school is sent and none is stored: the
        | school list is narrowed by the stage the year gives (US4-3), so a very
        | old account with no year names it first.
        */
        $yearRequired = $this->sendsSchool() && $profile?->school_year_slug === null;

        return [
            'school_year_slug' => [
                ...($yearRequired ? [] : ['sometimes']),
                'required',
                'string',
                Rule::in(SchoolYear::query()->activelyOffered()->pluck('slug')->all()),
            ],
            'region_slug' => [
                'sometimes',
                'required',
                'string',
                Rule::in(Region::query()->where('is_active', true)->pluck('slug')->all()),
            ],
            'school_uuid' => [
                Rule::requiredIf(fn (): bool => $this->sendsSchool() && $this->blank('school_name')),
                'nullable',
                'string',
                'uuid',
                'prohibits:school_name',
                new OfferedSchool($this->country(), $this->stage(), $this->currentSchoolUuid()),
            ],
            'school_name' => ['sometimes', 'nullable', 'string', 'min:2', 'max:120', 'prohibits:school_uuid'],
            /*
            | FR-023أ — the track is asked when the student names a school or
            | changes their year, and that year has tracks. A year change on its
            | own clears the stored track (the Action), so asking here is what
            | stops the settings form saving a year-11 student with no track.
            */
            'school_year_track_slug' => [
                Rule::requiredIf(fn (): bool => $this->schoolRequired()
                    && ($this->sendsSchool() || $this->yearChanges())
                    && $this->yearTrackSlugs() !== []),
                'nullable',
                'string',
                new TrackOfYear($this->yearTrackSlugs()),
            ],
        ];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return [
            'school_uuid' => 'المدرسة',
            'school_name' => 'اسم المدرسة',
            'school_year_track_slug' => 'المسار',
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'required' => 'هذا الحقل مطلوب.',
            'school_year_slug.required' => 'اختر صفك الدراسي أولاً.',
            'school_year_slug.in' => 'اختر الصف الدراسي من القائمة.',
            'region_slug.in' => 'اختر المنطقة من القائمة.',
            'school_uuid.required' => 'اختر مدرستك أو اكتب اسمها.',
            'school_uuid.uuid' => 'اختر مدرستك من القائمة.',
            'school_uuid.prohibits' => 'اختر مدرستك من القائمة أو اكتب اسمها، لا الاثنين معاً.',
            'school_name.prohibits' => 'اختر مدرستك من القائمة أو اكتب اسمها، لا الاثنين معاً.',
            'school_name.min' => 'اكتب اسم مدرستك كاملاً.',
            'school_name.max' => 'اسم المدرسة أطول من اللازم — ١٢٠ حرفاً على الأكثر.',
            'school_year_track_slug.required' => 'اختر المسار.',
        ];
    }

    private function profile(): ?StudentProfile
    {
        $user = $this->user();

        return $user instanceof User ? $user->studentProfile : null;
    }

    private function country(): string
    {
        $user = $this->user();

        return $user instanceof User ? strtoupper(trim((string) $user->country)) : '';
    }

    private function schoolRequired(): bool
    {
        return app(SchoolDirectory::class)->required($this->country());
    }

    /** Whether this request names a school — a pick or a typed name, even an empty one. */
    private function sendsSchool(): bool
    {
        return $this->has('school_uuid') || $this->has('school_name');
    }

    /** The year this request leaves the student in: the one sent, else the stored one. */
    private function effectiveYear(): ?string
    {
        $sent = $this->input('school_year_slug');

        return is_string($sent) && $sent !== '' ? $sent : $this->profile()?->school_year_slug;
    }

    private function yearChanges(): bool
    {
        $sent = $this->input('school_year_slug');

        return is_string($sent) && $sent !== '' && $sent !== $this->profile()?->school_year_slug;
    }

    /** The broad stage the effective year gives, or null for none or an unknown one. */
    private function stage(): ?string
    {
        return app(SchoolYearDirectory::class)->stageFor($this->effectiveYear());
    }

    private function currentSchoolUuid(): ?string
    {
        $schoolId = $this->profile()?->school_id;

        return $schoolId === null ? null : app(SchoolDirectory::class)->describe($schoolId, null)['school']['uuid'] ?? null;
    }

    private function blank(string $key): bool
    {
        $value = $this->input($key);

        return $value === null || (is_string($value) && trim($value) === '');
    }

    /** @var list<string>|null */
    private ?array $trackSlugs = null;

    /** @return list<string> */
    private function yearTrackSlugs(): array
    {
        return $this->trackSlugs ??= TrackOfYear::slugsFor($this->effectiveYear());
    }
}
