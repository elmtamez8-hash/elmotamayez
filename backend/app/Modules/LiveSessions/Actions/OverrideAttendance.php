<?php

declare(strict_types=1);

namespace App\Modules\LiveSessions\Actions;

use App\Models\User;
use App\Modules\LiveSessions\Enums\AttendanceSource;
use App\Modules\LiveSessions\Enums\AttendanceStatus;
use App\Modules\LiveSessions\Events\AttendanceOverridden;
use App\Modules\LiveSessions\Exceptions\ReversalNotYoursException;
use App\Modules\LiveSessions\Models\Attendance;
use App\Modules\LiveSessions\Models\ClassSession;
use App\Modules\LiveSessions\Support\SessionSettings;
use App\Modules\Tenancy\Support\Permissions;
use App\Shared\Actions\Action;
use App\Shared\Contracts\SessionSeatCharges;
use App\Shared\Contracts\SessionUnitReversal;
use DomainException;
use Illuminate\Support\Facades\DB;

/**
 * A teacher marking a student by hand.
 *
 * The exception, not the source (FR-022). Three things make it one:
 *
 *  - `auto_status` is untouched, so the register always shows what the system
 *    concluded next to what a person decided (FR-025). A record that hides
 *    having been edited gets trusted more than it has earned.
 *  - who, when and why are all stored. "Present" with no author is a claim
 *    nobody owns.
 *  - it expires. Past the edit window this refuses and needs a higher
 *    administrative permission (FR-022ب) — a register that stays editable
 *    forever is not a record of anything.
 *
 * ⛔ AND SINCE 035 IT HAS A FINANCIAL ARM, WITH ONE DIRECTION. The owner's
 * decision of 2026-09-13: an excuse accepted before the room closes EXEMPTS
 * (`ExcuseBooking`), and one accepted inside this window REVERSES. Marking
 * somebody `Excused` after their seat was charged gives the credit back.
 *
 * ⚠️ THE RULE IS THE DIRECTION, AND IT IS WRITTEN WHERE IT IS READ: a mark made
 * here EXEMPTS AND REVERSES, and never CHARGES. A teacher marking somebody
 * `Present` after the fact must not create a debt — that would be a person
 * typing a number that decides their own pay, which is the whole reason
 * `credit_verdict_at` is frozen from the stay rather than from `status`. This
 * is an explicit amendment to 014 · FR-004, written into `spec.md` in the same
 * change.
 */
class OverrideAttendance extends Action
{
    public function __construct(
        private readonly SessionSettings $settings,
        private readonly SessionSeatCharges $charges,
        private readonly SessionUnitReversal $units,
    ) {}

    public function handle(
        Attendance $attendance,
        AttendanceStatus $status,
        User $actor,
        string $reason,
        bool $hasElevatedPermission = false,
    ): Attendance {
        $session = $attendance->classSession;

        if ($session === null) {
            throw new DomainException('الحصة المرتبطة بهذا السجلّ غير موجودة.');
        }

        $window = $this->settings->attendanceEditWindowHours();
        $deadline = $session->ends_at->copy()->addHours($window);

        /*
        | 042 (owner decision 2026-12-20) — a make-up can land on day seven, long
        | after the register closed, and a teacher who may not answer it has no
        | last word. So the window runs again from the make-up, in ONE direction:
        | back to «غائب». Every other mark keeps the session's own deadline.
        */
        if ($status === AttendanceStatus::Absent && $attendance->wasMadeUp() && $attendance->made_up_at !== null) {
            $deadline = $deadline->max($attendance->made_up_at->copy()->addHours($window));
        }

        if (now()->greaterThan($deadline) && ! $hasElevatedPermission) {
            throw new DomainException('انتهت مهلة تعديل الحضور لهذه الحصة.');
        }

        if (trim($reason) === '') {
            throw new DomainException('اذكر سبب التعديل.');
        }

        /*
        | 035 — the reversal arm, and the four conditions on it are all load-bearing.
        |
        |  · `Excused` only. Exempting is the one direction a human mark may move
        |    money in; charging is not, for the reason in the class docblock.
        |  · a seat that was ACTUALLY CHARGED (`credit_verdict_at` stamped).
        |    Null means judged and exempt, and there is nothing to give back.
        |  · elevated permission only. Inside the window an ordinary teacher may
        |    still correct the register; moving a credit back is a different act.
        |  · through the contract, never an import. `ContextIsolationTest` allows
        |    this module exactly one literal mention of the billing namespace,
        |    counted, and comments are stripped before the scan.
        */
        $reversing = $status === AttendanceStatus::Excused
            && $attendance->credit_verdict_at !== null
            && $hasElevatedPermission;

        /*
        | ⛔ WHOSE PAY THE REVERSAL TAKES. The elevated permission is a WORKSPACE
        | one (every owner holds it), and the hour it takes back is the session
        | teacher's. Only that teacher, or the platform, may give it back.
        */
        if ($reversing && ! $this->mayReversePayOf($session, $actor)) {
            throw new ReversalNotYoursException('ردُّ الحصّةِ بعدَ احتسابِها يُخصَمُ من أجرِ مدرّسِها، فيقرّرُه المدرّسُ نفسُه أو إدارةُ المنصّة.');
        }

        $student = $attendance->student;

        if ($reversing && $student === null) {
            /*
            | ⛔ NEVER THE ACTOR IN THE STUDENT'S PLACE, which the first draft
            | wrote as a `?? $actor` fallback. `attendances.student_user_id`
            | carries no foreign key, so a deleted account really does leave the
            | row behind (the `ListStudentBalances` defect) — and substituting
            | the teacher there does not fail, it reverses a charge against the
            | WRONG PERSON'S balance, or silently finds nothing and returns
            | false while the register says the excuse was accepted.
            */
            throw new DomainException('لا يمكن ردُّ حصّةِ سجلٍّ لا يخصُّ حساباً قائماً.');
        }

        /*
        | ⛔ ONE TRANSACTION: THE CREDIT, THE TEACHER'S UNIT AND THE REGISTER
        | (audit 2026-09-27). They were three independent writes. When the second
        | or third failed, the student's credit was already back — and the retry
        | then read «already reversed» from the ledger as «nothing to reverse»,
        | skipped the teacher's side and kept the verdict: refunded AND paid, for
        | good. Now a failure anywhere rolls the credit back with it, and
        | `reverse()` answers true for a reversal that already exists, so even a
        | retry across a committed half reaches the teacher's unit.
        */
        DB::transaction(function () use ($attendance, $status, $actor, $reason, $reversing, $student): void {
            /*
            | 042 — the row as it stands NOW. A make-up may have landed since this
            | model was loaded; against the stale «غائب» a teacher's «غائب» is not
            | dirty, is never written, and the make-up outlives their word.
            */
            $attendance->setRawAttributes(
                Attendance::query()->withoutWorkspaceScope()
                    ->lockForUpdate()
                    ->whereKey($attendance->getKey())
                    ->firstOrFail()
                    ->getAttributes(),
                sync: true,
            );

            $reversed = $reversing
                && $this->charges->reverse(
                    $student,
                    (int) $attendance->class_session_id,
                    $reason,
                );

            /*
            | ⛔ THE CHARGE MAY NOT HAVE RUN YET. `CloseClassSession` stamps the
            | verdict and the charge and the pay follow on a QUEUE, both reading
            | `credit_verdict_at`. An excuse accepted in between found no charge
            | to reverse, left the verdict stamped, and the charge that landed a
            | minute later billed the excused seat anyway. Clearing the verdict
            | here is what makes that later charge (and the later pay) see an
            | exempt seat — and a unit already accrued is reversed below.
            */
            $chargePending = $reversing && ! $reversed && DB::table('class_sessions')
                ->where('id', $attendance->class_session_id)
                ->whereNull('charged_at')
                ->exists();

            /*
            | ⛔ AND THE TEACHER'S SIDE OF THE SAME HOUR, or the platform pays for
            | the excuse out of its own pocket (T031). Two contracts rather than one
            | because they are two contexts with no key between them — the credit
            | lives in billing, the unit in settlement, and `ContextIsolationTest`
            | fails the build over anything that joins them. Idempotent by the
            | unit's own key, so a retry is harmless.
            */
            if ($reversed || $chargePending) {
                $this->units->reverseSeat(
                    (int) $attendance->class_session_id,
                    (int) $attendance->student_user_id,
                    $reason,
                );
            }

            $attendance->forceFill([
                'status' => $status,
                'source' => AttendanceSource::Manual,
                // auto_status deliberately left as it was.
                'overridden_by' => $actor->getKey(),
                'overridden_at' => now(),
                'override_reason' => $reason,
                // Cleared with the reversal, so the content gate and the register
                // give one answer: the seat is no longer charged, so its content is
                // locked again until the student consents to pay for it.
                'credit_verdict_at' => $reversed || $chargePending ? null : $attendance->credit_verdict_at,
            ])->save();
        });

        // After the commit: every listener hears about a correction that holds.
        AttendanceOverridden::dispatch($attendance);

        return $attendance;
    }

    private function mayReversePayOf(ClassSession $session, User $actor): bool
    {
        if ($actor->is_super_admin || $actor->can(Permissions::SETTLEMENT_PERIOD_MANAGE)) {
            return true;
        }

        $teacherUserId = $session->teacherProfile()->withoutGlobalScopes()->value('user_id');

        return $teacherUserId !== null && (int) $teacherUserId === (int) $actor->getKey();
    }
}
