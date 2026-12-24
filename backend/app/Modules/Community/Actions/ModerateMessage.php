<?php

declare(strict_types=1);

namespace App\Modules\Community\Actions;

use App\Models\User;
use App\Modules\Community\Data\ModerationActionData;
use App\Modules\Community\Enums\ModerationVerdict;
use App\Modules\Community\Models\Conversation;
use App\Modules\Community\Models\Message;
use App\Modules\Community\Models\ModerationAction;
use App\Shared\Actions\Action;
use App\Shared\Support\WorkspaceContext;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Gate;

/**
 * Hiding a message, banning a participant, and lifting a ban (`FR-021`).
 *
 * ⚠️ ALL THREE ARE ROWS IN ONE TABLE, and there is deliberately no
 * `DELETE /moderation/bans/{ban}`. The table IS the record the requirement asks
 * for — who acted, on whom, why — so a lift that deleted the ban row would erase
 * the fact that somebody was banned and the reason given, on the day they were
 * forgiven. `ModerationAction` refuses `update` and `delete` on the model for the
 * same reason: an Action is one caller, a model is every caller.
 */
class ModerateMessage extends Action
{
    public function handle(User $actor, ModerationActionData $data): ModerationAction
    {
        [$workspaceId, $subjectId] = $this->resolveSubject($data);

        // The permission is workspace-shaped, so it is asked about the workspace
        // the SUBJECT lives in — never about whichever one the moderator's
        // context happens to be pointing at.
        Gate::forUser($actor)->authorize('moderate', [ModerationAction::class, $workspaceId]);

        /*
        | ⛔ A MESSAGE IS ALSO ASKED ABOUT ITS THREAD (spec 010 · FR-005): the
        | workspace-shaped check above let a confined assistant hide a line in the
        | room of any session, lesson or group in the workspace. `moderate` on the
        | conversation is the one spelling of «may you moderate this room» — the
        | lock and the write-bans ask it too.
        |
        | ⛔ AND A PERSON IS ASKED ABOUT THEMSELVES. The workspace ban has no thread
        | to ask, so a confined assistant bans only a student of their own courses
        | — `ModerationActionPolicy::banPerson()` — and lifts only the bans they
        | placed — `liftBan()`.
        */
        if ($data->subjectType === ModerationAction::SUBJECT_USER) {
            Gate::forUser($actor)->authorize(
                $data->verdict === ModerationVerdict::Unbanned ? 'liftBan' : 'banPerson',
                [ModerationAction::class, $workspaceId, $subjectId],
            );
        }

        if ($data->subjectType === ModerationAction::SUBJECT_MESSAGE) {
            $conversation = Conversation::query()
                ->withoutWorkspaceScope()
                ->whereKey(Message::query()->withoutWorkspaceScope()->whereKey($subjectId)->value('conversation_id'))
                ->first();

            if (! $conversation instanceof Conversation) {
                throw new ModelNotFoundException('لم نجد هذه الرسالة.');
            }

            Gate::forUser($actor)->authorize('moderate', $conversation);
        }

        // A verdict belongs to one kind of subject: «hidden» on a person would hide the
        // message that happens to share their id.
        $forPerson = in_array($data->verdict, [ModerationVerdict::Banned, ModerationVerdict::Unbanned], true);

        if ($forPerson !== ($data->subjectType === ModerationAction::SUBJECT_USER)) {
            throw new DomainException('هذا الإجراء لا يناسب ما اخترته.');
        }

        $action = ModerationAction::query()->create([
            'workspace_id' => $workspaceId,
            'actor_user_id' => $actor->getKey(),
            'subject_type' => $data->subjectType,
            'subject_id' => $subjectId,
            'verdict' => $data->verdict,
            'reason' => $data->reason,
            // Null is permanent. `BanReader` reads it with a grouped predicate,
            // because `NULL > now()` is NULL and would end it immediately.
            'expires_at' => $data->expiresAt === null ? null : CarbonImmutable::parse($data->expiresAt),
        ]);

        if ($data->verdict === ModerationVerdict::Hidden) {
            // Claimed, not assigned: a second verdict on the same message must
            // not restamp the moment its words stopped being readable.
            Message::query()
                ->withoutWorkspaceScope()
                ->whereKey($subjectId)
                ->whereNull('hidden_at')
                ->update(['hidden_at' => now()]);
        }

        return $action;
    }

    /**
     * @return array{0: int, 1: int} the workspace the decision belongs to, and the subject's id
     */
    private function resolveSubject(ModerationActionData $data): array
    {
        if ($data->subjectType === ModerationAction::SUBJECT_MESSAGE) {
            $message = Message::query()
                ->withoutWorkspaceScope()
                ->where('uuid', $data->subjectUuid)
                ->first();

            if (! $message instanceof Message) {
                throw new ModelNotFoundException('لم نجد هذه الرسالة.');
            }

            return [(int) $message->workspace_id, (int) $message->getKey()];
        }

        if ($data->subjectType !== ModerationAction::SUBJECT_USER) {
            throw new DomainException('نوع غير معروف لموضوع الإجراء.');
        }

        $subject = User::query()->where('uuid', $data->subjectUuid)->first();

        if (! $subject instanceof User) {
            throw new ModelNotFoundException('لم نجد هذا الحساب.');
        }

        /*
        | ⚠️ THE WORKSPACE COMES FROM THE MODERATOR'S CONTEXT FOR A PERSON, because
        | a person belongs to no one workspace — a student studies with several.
        | It is the only input here that is not derived from the subject, and the
        | policy is asked about it immediately afterwards, so a moderator cannot
        | ban somebody out of a workspace they do not moderate.
        */
        $workspaceId = app(WorkspaceContext::class)->id();

        if ($workspaceId === null) {
            throw new DomainException('تعذّر تحديد مكان عملك لتنفيذ هذا الإجراء.');
        }

        return [$workspaceId, (int) $subject->getKey()];
    }
}
