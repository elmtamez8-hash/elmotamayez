<?php

declare(strict_types=1);

namespace App\Modules\Payments\Actions;

use App\Models\User;
use App\Modules\Notifications\Actions\DispatchNotification;
use App\Modules\Notifications\Data\NotificationRequest;
use App\Modules\Notifications\Support\NotificationType;
use App\Modules\Payments\Enums\ConsentDocument;
use App\Modules\Payments\Events\ProcessingConsentGranted;
use App\Modules\Payments\Models\TermsConsent;
use App\Modules\Payments\Support\BillingSettings;
use App\Modules\Payments\Support\ConsentRegistry;
use App\Modules\Payments\Support\CreditAccounts;
use App\Shared\Actions\Action;
use App\Shared\Contracts\GuardianDirectory;
use App\Shared\Support\GuardianPermission;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Someone agrees, and the record of it is the whole point (FR-049 · SC-014).
 *
 * What is stored is not "yes": it is WHO said it, ABOUT WHOM, WHEN, FROM WHERE,
 * and TO WHICH VERSION of the text. A boolean column would answer the only
 * question nobody asks in a dispute.
 *
 * ⚠️ THE AUTHORISATION IS PROVED BEFORE THE WRITE, and it is not the ordinary
 * "is this my child". A guardian may sign for their student only with
 * `GuardianPermission::Payments` — the guardian entitled to attendance news has
 * no business committing that child to a debt. Without the check any account
 * could sign a legal document in someone else's name, and the response would
 * confirm the identifier belongs to a real person.
 *
 * ⚠️ THE VERSION IS READ FROM THE REGISTRY, NEVER TAKEN FROM THE REQUEST. A
 * client that chooses its own version number could accept superseded terms for
 * ever, which is FR-049 inverted with extra steps.
 *
 * ⚠️ AND THE OPENING CEILING IS GRANTED HERE, ONCE — on the FIRST acceptance of
 * the deferred-payment terms and never on a re-acceptance of a new version. A
 * grant that ran on every signature would restore the ceiling of a student FR-040
 * had demoted, the next time the terms were republished. Their way back is the
 * earning ladder or the platform's own hand, both of which leave a record.
 */
class RecordTermsConsent extends Action
{
    public function __construct(
        private readonly ConsentRegistry $consent,
        private readonly GuardianDirectory $guardians,
        private readonly CreditAccounts $accounts,
        private readonly BillingSettings $settings,
        private readonly SetCreditLimit $limits,
        private readonly DispatchNotification $notifications,
    ) {}

    /**
     * @param  list<string>|null  $categories  the COMPLETE set, never a diff — a
     *                                         diff applied to state read a second
     *                                         ago is the lost update, and this
     *                                         table decides whether a child's data
     *                                         may be processed at all
     */
    public function handle(
        User $signer,
        User $student,
        ConsentDocument $document,
        ?string $ipAddress = null,
        ?string $userAgent = null,
        ?array $categories = null,
        bool $granted = true,
    ): TermsConsent {
        if (! $this->maySignFor($signer, $student, $document)) {
            // RuntimeException, which the controller answers as 403 — the same
            // answer it gives for a student uuid that matches nobody. Two
            // different refusals with one response, so the endpoint cannot be
            // used to discover who exists.
            throw new RuntimeException('لا يحقّ لك التوقيع نيابةً عن هذا الطالب.');
        }

        // Asked BEFORE the row is written, or the answer is always "yes" and the
        // opening grant never fires. And asked with `everAccepted`, not the
        // version-aware `has`: under that one every republish is a first
        // acceptance, and the ceiling FR-040 took away comes back with the next
        // version of the text.
        $isFirst = ! $this->consent->everAccepted($student, $document);

        $consent = TermsConsent::query()->create([
            'user_id' => $signer->getKey(),
            'student_user_id' => $student->getKey(),
            'document' => $document->value,
            'version' => $this->consent->currentVersion($document),
            'ip_address' => $ipAddress,
            'user_agent' => $userAgent === null ? null : mb_substr($userAgent, 0, 255),
            'consented_at' => now(),
            'categories' => $categories,
            'decision' => $granted ? 'granted' : 'refused',
        ]);

        // ⚠️ A REFUSAL GRANTS NOTHING. It is recorded — the table is a log of
        // decisions and a refusal is one — but it must not be mistaken for a first
        // acceptance and open a credit ceiling.
        /*
        | ⚠️ ANNOUNCED FOR A GRANT ONLY. A refusal is a legitimate row in the same
        | table written by this same call, and announcing it here would make every
        | listener responsible for checking which kind it was — the first one to
        | forget activates an account whose guardian said no.
        |
        | `afterCommit` for the reason the ceiling grant below uses it: a caller
        | who wraps this in a transaction must announce nothing that could still
        | roll back.
        */
        if ($granted && $document === ConsentDocument::DataProcessing) {
            DB::afterCommit(fn () => ProcessingConsentGranted::dispatch($student, $signer, $consent));
        }

        if ($document === ConsentDocument::DataProcessing && $signer->getKey() !== $student->getKey()) {
            DB::afterCommit(fn () => $this->announceConflict($signer, $student, $consent));
        }

        if ($granted && $isFirst && $document === ConsentDocument::DeferredPaymentTerms) {
            // `afterCommit` so that a caller who wraps this in a transaction
            // announces nothing that could still roll back. With no transaction
            // open — which is the HTTP path — Laravel runs the callback inline,
            // and that is the behaviour the endpoint returns its state from.
            DB::afterCommit(fn () => $this->grantOpeningLimit($student));
        }

        return $consent;
    }

    /**
     * Whether the signer is the student, or a guardian authorised for payments.
     *
     * Guardianship is asked through the directory rather than by querying
     * `parent_student_relations` — Payments does not know that table exists
     * (Constitution III), and the relation is platform-owned with no workspace
     * scope to fall back on if it did.
     */
    private function maySignFor(User $signer, User $student, ConsentDocument $document): bool
    {
        if ($signer->getKey() === $student->getKey()) {
            return true;
        }

        /*
        | ⚠️ THE PERMISSION DEPENDS ON THE DOCUMENT, and until spec 013 it could
        | not: `GuardianPermission` had five values and not one of them was about
        | data. So a guardian could only consent to the PROCESSING OF THEIR OWN
        | CHILD'S DATA if they had also been granted authority over the money — a
        | coupling with no meaning, and it made R6's rule ("an authorised guardian
        | grants, an unauthorised one does not") impossible to express, because
        | there was nothing to be authorised FOR.
        */
        $permission = $document === ConsentDocument::DataProcessing
            ? GuardianPermission::DataRights
            : GuardianPermission::Payments;

        // The debt these terms open is the student's own, so an adult agrees to it
        // (owner decision 2026-12-24). Paying and buying for them stay with the
        // `Payments` permission; so does whatever was signed before the birthday.
        if ($document === ConsentDocument::DeferredPaymentTerms && $this->guardians->signsForThemselves($student)) {
            return false;
        }

        return $this->guardians->isAuthorised($signer, $student, $permission);
    }

    /**
     * Two authorised guardians disagree about a child's data (spec 013 · R6).
     *
     * ⚠️ THIS TYPE HAD A TEMPLATE, A SPEC ROW AND A TEST OF WHAT IT MUST NOT SAY
     * — and nothing sent it, so that test was asserting over zero rows.
     *
     * Both parties hear it: the guardian who just decided, and every OTHER
     * guardian whose own latest decision on the current version points the other
     * way. The message names the child and nobody else — the two may be in a
     * custody dispute, and «your co-guardian refused» is personal data about a
     * third party written by us (the template carries `student_name` alone).
     * The student's own decision is not a guardian's and never counts as a side.
     */
    private function announceConflict(User $signer, User $student, TermsConsent $consent): void
    {
        $others = TermsConsent::query()
            ->where('student_user_id', $student->getKey())
            ->where('document', ConsentDocument::DataProcessing->value)
            ->where('version', $consent->version)
            ->whereNotIn('user_id', [$signer->getKey(), $student->getKey()])
            ->orderByDesc('consented_at')
            ->orderByDesc('id')
            ->get(['user_id', 'decision']);

        $opposed = [];

        foreach ($others as $row) {
            $id = (int) $row->user_id;

            // The latest decision per guardian is the one that stands; an
            // earlier one they have since changed is not a conflict.
            if (array_key_exists($id, $opposed)) {
                continue;
            }

            $opposed[$id] = $row->decision !== $consent->decision;
        }

        $opposedIds = array_keys(array_filter($opposed));

        if ($opposedIds === []) {
            return;
        }

        $recipients = User::query()->whereIn('id', [...$opposedIds, $signer->getKey()])->get();

        foreach ($recipients as $recipient) {
            $this->notifications->handle(new NotificationRequest(
                recipient: $recipient,
                type: NotificationType::GuardianConsentConflict,
                variables: ['student_name' => $student->name],
                actionUrl: '/family',
            ));
        }
    }

    /**
     * Q-9's ١: every balance this student already holds opens its ceiling.
     *
     * Per balance rather than one number for the person: the ceiling is bounded
     * by the WORKSPACE's cadence and mode, so a student studying with a prepaid
     * teacher and a deferring one gets zero from the first and one from the
     * second — the same rule the floor applies, applied where the balance is.
     *
     * Through `SetCreditLimit`, so the audit line and the "you are no longer
     * blocked" message come from the one place they come from for every other
     * writer.
     */
    private function grantOpeningLimit(User $student): void
    {
        foreach ($this->accounts->balancesFor($student)->unique('course_id')->load('workspace') as $balance) {
            // Already carries a ceiling: leave it alone. Overwriting one would
            // make this a recompute, and the value it would overwrite is the one
            // FR-040's demotion wrote.
            if ($balance->credit_limit_credits !== 0) {
                continue;
            }

            $opening = $this->settings->initialLimitFor($balance->workspace);

            if ($opening > 0) {
                $this->limits->handle($balance, $opening, 'موافقة موثّقة على شروط الدفع المؤجَّل.');
            }
        }
    }
}
