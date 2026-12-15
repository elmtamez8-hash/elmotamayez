<?php

declare(strict_types=1);

namespace App\Modules\Schools\Actions;

use App\Models\User;
use App\Modules\Schools\Enums\SuggestionStatus;
use App\Modules\Schools\Models\SchoolSuggestion;
use App\Modules\Schools\Support\SchoolNameNormalizer;
use App\Shared\Actions\Action;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * A student names a school that is not on the list (spec 041 · FR-008, FR-012).
 *
 * Reached through `SchoolDirectory::suggest()` — Identity calls the contract,
 * never this class (constitution §III).
 *
 * ⚠️ THREE WRITES, ONE TRANSACTION (research A7):
 *  1. the student's pending suggestion goes — one pending row per student, and
 *     the new one replaces it;
 *  2. the new one is written, with `pending_student_user_id` = the student;
 *  3. `student_profiles.school_id` is cleared — the student just said their
 *     school is not on the list, so a school still stored would be a shelf they
 *     told us is not theirs.
 *
 * ⚠️ THE THIRD WRITE IS INTO IDENTITY'S TABLE, AND THAT IS THE DOCUMENTED
 * EXCEPTION (A8): one UPDATE of one column this feature added, inside the
 * transaction that makes it true — going through an Identity Action would split
 * the transaction in two.
 */
class SuggestSchool extends Action
{
    public function handle(User $student, string $name, string $country, string $stageSlug): SchoolSuggestion
    {
        $studentId = (int) $student->getKey();
        $name = trim((string) preg_replace('/\s+/u', ' ', $name));

        try {
            return DB::transaction(function () use ($studentId, $name, $country, $stageSlug): SchoolSuggestion {
                SchoolSuggestion::query()->where('pending_student_user_id', $studentId)->delete();

                $suggestion = SchoolSuggestion::query()->create([
                    'student_user_id' => $studentId,
                    'name' => $name,
                    'normalized_name' => SchoolNameNormalizer::normalize($name),
                    'country' => strtoupper($country),
                    'stage_slug' => $stageSlug,
                    'status' => SuggestionStatus::Pending,
                    'pending_student_user_id' => $studentId,
                ]);

                DB::table('student_profiles')->where('user_id', $studentId)->update(['school_id' => null]);

                return $suggestion;
            });
        } catch (UniqueConstraintViolationException) {
            /*
            | ⚠️ A DOUBLE SUBMIT, AND THE CATCH SITS OUTSIDE THE TRANSACTION ON
            | PURPOSE. Two requests both delete nothing (neither sees the other's
            | uncommitted row) and the second insert meets the unique
            | `pending_student_user_id`. The transaction has rolled back by the
            | time we are here, so the winner's row is the answer — the same
            | suggestion, written once.
            */
            return SchoolSuggestion::query()
                ->where('pending_student_user_id', $studentId)
                ->firstOrFail();
        }
    }
}
