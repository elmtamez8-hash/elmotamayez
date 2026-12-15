<?php

declare(strict_types=1);

namespace App\Modules\Gamification\Jobs;

use App\Models\User;
use App\Modules\Gamification\Actions\EvaluateBadges;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Badge evaluation, off the path of whatever triggered it (FR-018 · SC-016).
 *
 * Rules count rows in the ledger, so running them inline would add queries to
 * every single award — which is the cost SC-016 measures.
 *
 * ⚠️ IT TAKES AN ID, NOT A MODEL. `SerializesModels` would re-fetch the user on
 * every retry, and a job whose payload is a whole User is a job that fails to
 * deserialize if the account is removed between dispatch and run.
 *
 * ⚠️ UNIQUE UNTIL PROCESSING, NEVER UNTIL DONE. One student event fans into
 * several awards, and each used to queue its own evaluation — but the job reads
 * the ledger when it RUNS, so one copy still waiting covers every award that
 * lands behind it. The lock is released as the worker STARTS the job, so an award
 * committed during or after the run queues a fresh evaluation and none is lost;
 * `ShouldBeUnique` (held until the job finishes) would drop exactly that one.
 * `$uniqueFor` only frees the lock if a queued copy is lost before it runs.
 */
class EvaluateBadgesJob implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $uniqueFor = 3600;

    public function __construct(private readonly int $studentUserId) {}

    public function uniqueId(): string
    {
        return (string) $this->studentUserId;
    }

    public function handle(EvaluateBadges $evaluate): void
    {
        $student = User::query()->find($this->studentUserId);

        if ($student === null) {
            return;
        }

        $evaluate->handle($student);
    }
}
