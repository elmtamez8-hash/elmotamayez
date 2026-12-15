<?php

declare(strict_types=1);

namespace App\Modules\Schools\Actions;

use App\Models\User;
use App\Modules\Marketplace\Models\SchoolYear;
use App\Modules\Marketplace\Models\SchoolYearTrack;
use App\Modules\Marketplace\Models\Subject;
use App\Modules\Schools\Models\School;
use App\Modules\Schools\Models\SchoolBook;
use App\Modules\Schools\Support\SchoolBookFiles;
use App\Shared\Actions\Action;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Throwable;

/**
 * Upload a new PDF book for one school year (spec 041 · FR-015 · research A2).
 *
 * The file is checked (a `TemporaryUploadedFile`, `%PDF-`, ≤ 50 MB), copied to
 * a fresh name on the private disk, and only then is the row written — inside a
 * transaction whose failure deletes the copy, so no file is left with no row
 * (SC-007).
 *
 * ⚠️ THE SCHOOL COMES FROM THE CALLER'S OWNER RECORD, NEVER FROM THE FORM. The
 * relation manager's `->using()` replaces Filament's `$relationship->save()`,
 * so nothing else would set it.
 */
class StoreSchoolBook extends Action
{
    /** @param  array<string, mixed>  $data  title, school_year_id, school_year_track_id, subject_id, is_active, sort_order */
    public function handle(User $actor, School $school, array $data, mixed $pdf): SchoolBook
    {
        Gate::forUser($actor)->authorize('create', SchoolBook::class);

        $details = self::details($school, $data);
        $file = SchoolBookFiles::accept($pdf);
        ['path' => $path, 'size' => $size] = SchoolBookFiles::write($file);

        try {
            $book = DB::transaction(fn (): SchoolBook => SchoolBook::query()->create([
                ...$details,
                'school_id' => $school->getKey(),
                'file_path' => $path,
                'size_bytes' => $size,
            ]));
        } catch (Throwable $e) {
            SchoolBookFiles::discard($path);

            throw $e;
        }

        SchoolBookFiles::forget($file);

        return $book;
    }

    /**
     * A book's fields, checked against its school (shared with `UpdateSchoolBook`).
     *
     * ⚠️ THE YEAR MUST SIT IN ONE OF THE SCHOOL'S STAGES. The shelf counts a
     * school for a student only when it serves the student's stage, so a book
     * filed under a year the school does not teach is a book nobody can ever see.
     *
     * @param  array<string, mixed>  $data
     * @return array{title: string, school_year_id: int, school_year_track_id: int|null, subject_id: int|null, is_active: bool, sort_order: int}
     */
    public static function details(School $school, array $data): array
    {
        $title = trim((string) ($data['title'] ?? ''));
        if ($title === '' || mb_strlen($title) > 160) {
            throw new DomainException('اكتب عنوان الكتاب (160 حرفاً على الأكثر).');
        }

        $yearId = is_numeric($data['school_year_id'] ?? null) ? (int) $data['school_year_id'] : 0;
        $year = $yearId > 0 ? SchoolYear::query()->find($yearId, ['id', 'grade_level_id']) : null;
        if ($year === null) {
            throw new DomainException('اختر صفّ الكتاب.');
        }
        if (! $school->stages()->whereKey($year->grade_level_id)->exists()) {
            throw new DomainException('الصف المختار ليس من مراحل هذه المدرسة.');
        }

        $trackId = is_numeric($data['school_year_track_id'] ?? null) ? (int) $data['school_year_track_id'] : null;
        if ($trackId !== null
            && (int) SchoolYearTrack::query()->whereKey($trackId)->value('school_year_id') !== $yearId) {
            throw new DomainException('المسار المختار ليس من الصف المختار.');
        }

        $subjectId = is_numeric($data['subject_id'] ?? null) ? (int) $data['subject_id'] : null;
        // Required (owner decision 2026-12-16): a book with no subject named none on
        // the shelf, and served every teacher of every subject.
        if ($subjectId === null) {
            throw new DomainException('اختر مادة الكتاب.');
        }
        if (! Subject::query()->whereKey($subjectId)->exists()) {
            throw new DomainException('المادة المختارة غير موجودة.');
        }

        $sort = $data['sort_order'] ?? 0;
        $sort = is_numeric($sort) ? (int) $sort : 0;
        if ($sort < 0 || $sort > 65535) {
            throw new DomainException('الترتيب رقم صحيح من 0 إلى 65535.');
        }

        return [
            'title' => $title,
            'school_year_id' => $yearId,
            'school_year_track_id' => $trackId,
            'subject_id' => $subjectId,
            'is_active' => (bool) ($data['is_active'] ?? true),
            'sort_order' => $sort,
        ];
    }
}
