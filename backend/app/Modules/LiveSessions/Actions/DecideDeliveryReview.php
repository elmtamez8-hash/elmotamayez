<?php

declare(strict_types=1);

namespace App\Modules\LiveSessions\Actions;

use App\Models\User;
use App\Modules\LiveSessions\Models\ClassSession;
use App\Shared\Actions\Action;
use App\Shared\Support\WorkspaceContext;
use DomainException;

/**
 * The platform's answer about a lesson `CloseClassSession` held back.
 *
 * It writes the answer and lets that Action close the lesson as it closes any
 * other, so accepting charges and pays exactly once and refusing is the ordinary
 * «not taught» road. Should the close itself fail, the hourly
 * `CloseStaleSessionsJob` finds a decided lesson and finishes it.
 */
class DecideDeliveryReview extends Action
{
    public function __construct(
        private readonly CloseClassSession $close,
        private readonly WorkspaceContext $context,
    ) {}

    public function handle(ClassSession $session, User $officer, bool $accepted, ?string $note = null): ClassSession
    {
        $note = trim((string) $note);

        if (! $accepted && $note === '') {
            throw new DomainException('اكتب سبب الرفض.');
        }

        // Nobody decides their own pay, whatever standing they hold here.
        if ((int) $session->teacherProfile()->withoutWorkspaceScope()->value('user_id') === (int) $officer->getKey()) {
            throw new DomainException('لا يمكنك البتّ في حصة أنت مدرّسها.');
        }

        // The predicate is the claim: two officers cannot both answer.
        $claimed = ClassSession::query()
            ->withoutWorkspaceScope()
            ->whereKey($session->getKey())
            ->awaitingDeliveryReview()
            ->toBase()
            ->update([
                'delivery_review_decided_at' => now(),
                'delivery_review_accepted' => $accepted,
                'delivery_review_decided_by' => $officer->getKey(),
                'delivery_review_note' => $note === '' ? null : mb_substr($note, 0, 500),
                'updated_at' => now(),
            ]);

        if ($claimed === 0) {
            throw new DomainException('هذه الحصة مقرَّر فيها سلفاً.');
        }

        return $this->context->forWorkspace(
            (int) $session->workspace_id,
            fn (): ClassSession => $this->close->handle(
                ClassSession::query()->withoutWorkspaceScope()->whereKey($session->getKey())->firstOrFail(),
            ),
        );
    }
}
