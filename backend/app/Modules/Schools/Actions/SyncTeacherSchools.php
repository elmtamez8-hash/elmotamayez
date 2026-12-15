<?php

declare(strict_types=1);

namespace App\Modules\Schools\Actions;

use App\Models\User;
use App\Modules\Schools\Models\School;
use App\Modules\Schools\Support\BookShelf;
use App\Shared\Actions\Action;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * «مدارسي» — the teacher names the schools they teach at (spec 041 · US7 · T065).
 *
 * The list REPLACES the stored one (an empty list clears it). Each uuid must be
 * a VISIBLE school, or a hidden one this teacher is ALREADY linked to — hiding a
 * school stops new picks, never strips an existing teacher of it (the same rule
 * a linked student keeps, US5-2).
 *
 * ⚠️ NOT LOCKED UNDER REVIEW: the profile is read through
 * `BookShelf::teacherProfileOf(..., approvedOnly: false)`, so an applicant
 * names their schools before approval. The SHELF still asks for approval.
 *
 * ⚠️ NO `MarketplaceCache::flush()`: nothing public reads this table — the
 * schools are kind (أ), never on the public teacher page.
 */
class SyncTeacherSchools extends Action
{
    public function __construct(private readonly BookShelf $shelf) {}

    /**
     * @param  list<string>  $schoolUuids
     * @return list<array{uuid: string, name: string, is_active: bool}>
     */
    public function handle(User $teacher, array $schoolUuids): array
    {
        $profile = $this->shelf->teacherProfileOf($teacher, approvedOnly: false)
            ?? throw new AccessDeniedHttpException('لا يوجد ملف مدرّس لهذا الحساب.');

        $profileId = (int) $profile->getKey();
        $wanted = array_values(array_unique($schoolUuids));

        return DB::transaction(function () use ($profileId, $wanted): array {
            $linked = DB::table('school_teacher')->where('teacher_profile_id', $profileId)->pluck('school_id')->all();

            $ids = $wanted === [] ? [] : School::query()
                ->whereIn('uuid', $wanted)
                ->where(fn ($visible) => $visible->where('is_active', true)->orWhereIn('id', $linked))
                ->pluck('id')
                ->map(fn ($id): int => (int) $id)
                ->all();

            if (count($ids) !== count($wanted)) {
                throw ValidationException::withMessages([
                    'school_uuids' => 'اختر مدارسك من القائمة.',
                ]);
            }

            DB::table('school_teacher')->where('teacher_profile_id', $profileId)->whereNotIn('school_id', $ids)->delete();
            DB::table('school_teacher')->insertOrIgnore(array_map(
                fn (int $id): array => ['teacher_profile_id' => $profileId, 'school_id' => $id],
                $ids,
            ));

            return self::listFor($profileId);
        });
    }

    /**
     * The teacher's schools as `GET /teacher/schools` answers them.
     *
     * @return list<array{uuid: string, name: string, is_active: bool}>
     */
    public static function listFor(int $profileId): array
    {
        return array_values(School::query()
            ->whereIn('id', DB::table('school_teacher')->where('teacher_profile_id', $profileId)->select('school_id'))
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get(['id', 'uuid', 'name', 'is_active'])
            ->map(fn (School $school): array => [
                'uuid' => (string) $school->uuid,
                'name' => (string) $school->name,
                'is_active' => (bool) $school->is_active,
            ])
            ->all());
    }
}
