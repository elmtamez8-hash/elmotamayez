<?php

declare(strict_types=1);

namespace App\Modules\Payments\Jobs;

use App\Modules\Payments\Enums\CallbackResult;
use App\Modules\Payments\Models\ProviderCallback;
use App\Shared\Traits\RunsAlone;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;

/**
 * Deletes webhook refusals older than a week.
 *
 * A refused signature is recorded (SC-002) for a caller nobody authenticated, so
 * without this the table only ever grows, at the pace a stranger picks.
 *
 * ⛔ `rejected_signature` ALONE. Every other result is a notification the provider
 * really signed: money history, and the idempotency key of its event.
 *
 * In batches, for the reason written on `PruneExpiredGrantsJob`.
 */
class PruneRefusedCallbacksJob implements ShouldQueue
{
    use Queueable, RunsAlone;

    public const KEEP_DAYS = 7;

    public function __construct(
        private readonly int $batchSize = 5000,
    ) {}

    public function handle(): void
    {
        $cutoff = now()->subDays(self::KEEP_DAYS);
        $deleted = 0;

        do {
            $batch = ProviderCallback::query()
                ->withoutWorkspaceScope()
                ->where('result', CallbackResult::RejectedSignature)
                // Indexed, and stamped at arrival on a refused row.
                ->where('processed_at', '<', $cutoff)
                ->limit($this->batchSize)
                ->delete();

            $deleted += $batch;
        } while ($batch > 0);

        if ($deleted > 0) {
            Log::info('Pruned refused provider callbacks.', ['deleted' => $deleted]);
        }
    }
}
