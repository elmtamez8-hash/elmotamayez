<?php

declare(strict_types=1);

namespace App\Modules\Payments\Http\Resources;

use App\Modules\Payments\Enums\CreditSessionType;
use App\Modules\Payments\Models\CreditBalance;
use App\Modules\Payments\Support\CourseCredits;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use LogicException;

/**
 * One course's credits, as the student sees them.
 *
 * ⚠️ CREDITS ONLY — not one figure of money anywhere (FR-021د). The price of a
 * credit is built from the teacher's approved settlement rate plus two platform
 * constants, so a student who knows their own price can solve for the constants
 * and then read every other teacher's rate off any published total. Keeping money
 * out of this payload is not modesty about pricing; it is what stops the whole
 * settlement side leaking through arithmetic.
 *
 * `is_withheld` is derived and sent as a boolean rather than as a hold record,
 * because there is no hold record — see CreditLedger.
 *
 * One row per course on the screen, however many types the student holds there
 * (spec 044): `by_type` says what can be booked with it.
 *
 * @property CourseCredits $resource
 */
class CreditBalanceResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $rows = $this->resource->rows;
        /** @var CreditBalance $first */
        $first = $rows->first();
        $withheld = $first->getAttribute('is_withheld');

        // Refused rather than defaulted. `(bool) null` is false, so a caller who
        // forgets WithholdingReader::stamp() would show a withheld student as
        // unblocked — silently, and in the one direction that costs money. The
        // predicate is not recomputed here either: a second copy of it is a copy
        // that drifts (FR-013).
        if (! is_bool($withheld)) {
            throw new LogicException(
                'CreditBalanceResource needs a balance stamped by WithholdingReader::stamp().',
            );
        }

        return [
            'uuid' => $first->uuid,
            'course' => [
                'uuid' => $first->course->uuid,
                'title' => $first->course->title,
                'teacher_name' => $first->workspace->name,
            ],
            'purchased_credits' => (int) $rows->sum('purchased_credits'),
            'consumed_credits' => (int) $rows->sum('consumed_credits'),
            'remaining_credits' => (int) $rows->sum('remaining_credits'),
            /*
            | ٠٣٥ · T064 — OWNED AND AVAILABLE ARE TWO NUMBERS, AND THE STUDENT
            | READS BOTH.
            |
            | `remaining_credits` is what they own; `available_credits` is what
            | they may still commit, and the difference is every seat they have
            | already booked. Sent as a pair rather than as one «balance»: a
            | student who sees «٣ حصص» here and is refused a fourth booking with
            | no explanation reads the product as broken, which is the exact
            | shape FR-013 forbids.
            |
            | ⚠️ AND THEY ARE COUNTS, NEVER MONEY — the rule this whole payload is
            | built on.
            |
            | ⛔ AND THIS IS THE STUDENT'S OWN PAYLOAD ABOUT THEMSELVES.
            | `StudentBalanceAllowlist` is a different question entirely — «the
            | only fields a TEACHER may read about a student's credits» — so
            | adding these two there would be a decision that a teacher may see
            | what their student has frozen with OTHER teachers. That decision is
            | not taken here, and it is not taken by accident.
            */
            'held_credits' => (int) $rows->sum('held_credits'),
            // The better of the two types, never their sum less a debt: «6» made
            // of 8 one-to-one lessons and a debt of 2 group ones books neither 6.
            'available_credits' => $this->resource->availableFor(null),
            'by_type' => [
                'individual' => $this->resource->availableFor(CreditSessionType::Individual),
                'group' => $this->resource->availableFor(CreditSessionType::Group),
            ],
            'credit_limit_credits' => $first->credit_limit_credits,
            'is_withheld' => $withheld,
            /*
            | ⚠️ SENT, NOT LEFT TO THE BROWSER. The client cannot compute this and
            | never could: the deficit is the distance to the EFFECTIVE floor,
            | which depends on the billing mode, an open exam window and a current
            | terms consent — none of which is in this payload, and none of which
            | belongs in it. BalanceSummary.tsx derived it from `remaining` and
            | `credit_limit` alone and was therefore wrong for every indebted
            | student the day new terms are published, and for everyone during an
            | exam window.
            |
            | Zero when nothing is withheld, so the card has no branch to get
            | wrong. It is a count of sessions, like every other number here —
            | there is no money in it to leak.
            */
            'credits_needed' => (int) ($first->getAttribute('credits_needed') ?? 0),
        ];
    }
}
