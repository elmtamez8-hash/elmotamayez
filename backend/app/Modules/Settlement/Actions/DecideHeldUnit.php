<?php

declare(strict_types=1);

namespace App\Modules\Settlement\Actions;

use App\Models\User;
use App\Modules\Settlement\Enums\TeachingUnitStatus;
use App\Modules\Settlement\Models\TeachingUnit;
use App\Modules\Tenancy\Support\Permissions;
use App\Shared\Actions\Action;
use App\Shared\Traits\LogsActivity;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

/**
 * An officer answers a held seat ({@see AccrueTeachingUnits}).
 *
 * Accepted, it goes to `PendingPackage` and not straight to an earning: the
 * quarter-hour sweep already knows how to release a unit with its ledger line,
 * and a second road to the ledger is how an hour gets paid twice. Refused, it
 * is worth nothing and keeps the sentence the teacher reads.
 */
class DecideHeldUnit extends Action
{
    use LogsActivity;

    /** @return bool false when somebody else answered it first */
    public function handle(TeachingUnit $unit, User $officer, bool $accepted, ?string $note = null): bool
    {
        if (! $officer->can(Permissions::SETTLEMENT_PAYOUT_EXECUTE)) {
            throw new AuthorizationException('مراجعة أجور الحصص قرار المنصّة.');
        }

        return DB::transaction(function () use ($unit, $accepted, $note): bool {
            if (! $accepted) {
                return $this->refuse($unit, (string) $note);
            }

            if (! $this->claim($unit, ['status' => TeachingUnitStatus::PendingPackage->value, 'pending_reason' => null])) {
                return false;
            }

            $this->logActivity('settlement.unit.hold_accepted', $unit, ['amount_minor' => $unit->amount_minor]);

            return true;
        });
    }

    /** The refusal alone: a seat corrected while it is still held ends here too. */
    public function refuse(TeachingUnit $unit, string $reason): bool
    {
        $claimed = $this->claim($unit, [
            'status' => TeachingUnitStatus::Accrued->value,
            'amount_minor' => 0,
            'accrued_at' => now(),
            'pending_reason' => mb_substr('لم يُعتمد أجر هذا المقعد: '.$reason, 0, 191),
        ]);

        if ($claimed) {
            $this->logActivity('settlement.unit.hold_refused', $unit, [
                'amount_minor' => $unit->amount_minor,
                'reason' => $reason,
            ]);
        }

        return $claimed;
    }

    /** @param  array<string, mixed>  $values */
    private function claim(TeachingUnit $unit, array $values): bool
    {
        return TeachingUnit::query()
            ->withoutWorkspaceScope()
            ->whereKey($unit->getKey())
            ->where('status', TeachingUnitStatus::Disputed->value)
            ->update([...$values, 'needs_review' => false]) === 1;
    }
}
