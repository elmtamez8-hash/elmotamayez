<?php

declare(strict_types=1);

namespace App\Modules\Community\Actions;

use App\Models\User;
use App\Modules\Community\Models\Conversation;
use App\Modules\Community\Models\Message;
use App\Modules\Community\Support\ChatRankStamper;
use App\Modules\Community\Support\CommunitySettings;
use App\Modules\Community\Support\SenderFaces;
use App\Shared\Actions\Action;
use App\Shared\Contracts\CohortDirectory;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;

/**
 * One page of a conversation, newest page first, oldest on request.
 *
 * ⚠️ NO `paginate()`. Laravel's paginator runs a full `COUNT(*)` beside every
 * page — one extra query at EVERY size, which the budget test cannot see because
 * it is constant, while `SC-009`'s half-second at ten thousand messages is
 * exactly what a count over ten thousand rows spends. Keyset pagination by `id`
 * is also the only form that cannot skip or repeat a message when one arrives
 * mid-scroll.
 *
 * ⚠️ AND THE CURSOR IS CHECKED AGAINST THIS CONVERSATION BEFORE IT IS USED.
 * `?before={uuid}` resolved globally is an oracle: feed it another workspace's
 * message uuid and the difference between «found» and «not found» reports whether
 * that message exists. Resolved inside the conversation, an outsider's uuid is
 * simply not there.
 */
class ReadMessages extends Action
{
    public function __construct(
        private readonly ChatRankStamper $ranks,
        private readonly CohortDirectory $cohorts,
    ) {}

    /**
     * @return array{0: Conversation, 1: Collection<int, Message>}
     */
    public function handle(User $reader, string $conversationUuid, ?string $before = null): array
    {
        $conversation = Conversation::query()
            ->withoutWorkspaceScope()
            ->where('uuid', $conversationUuid)
            ->first();

        if (! $conversation instanceof Conversation) {
            throw new ModelNotFoundException('لم نجد هذه المحادثة.');
        }

        Gate::forUser($reader)->authorize('view', $conversation);

        /*
        | ⚠️ `workspace_id` NAMED BY HAND, AND NOT FOR ISOLATION. The only index on
        | `messages` is `(workspace_id, conversation_id, id)`, led by the column the
        | global scope adds — and the scope is dropped here (the reader is often a
        | student, whose context is not this workspace). Without the leading
        | column MySQL cannot use that index at all and walks the table backwards
        | by primary key until it has found fifty rows of this conversation. The
        | value is the conversation's own, which is what every message copies
        | (`PostMessage`), so it filters out nothing.
        */
        $query = Message::query()
            ->withoutWorkspaceScope()
            ->where('workspace_id', $conversation->workspace_id)
            ->where('conversation_id', $conversation->getKey())
            ->visible()
            // The sender's name, eager — a Resource runs once per row, so a query
            // inside it is an N+1 by construction.
            // ⚠️ `mediaAsset` TOO, OR `MessageResource::attachment()` IS ONE QUERY
            // PER MESSAGE on a page of fifty. And dropping it produces no N+1 at
            // all — `whenLoaded` makes the key vanish and the page get cheaper,
            // which a budget test measuring queries alone reads as an improvement
            // while every picture in the thread stops rendering.
            ->with(['sender', 'mediaAsset']);

        // A group's room outlives the membership; what is said after it does not
        // belong to somebody who has left.
        if ($conversation->cohort_id !== null
            && ($leftAt = $this->cohorts->leftAt($reader, (int) $conversation->cohort_id)) !== null) {
            $query->where('created_at', '<=', $leftAt);
        }

        if ($before !== null && $before !== '') {
            $cursor = Message::query()
                ->withoutWorkspaceScope()
                ->where('workspace_id', $conversation->workspace_id)
                ->where('conversation_id', $conversation->getKey())
                ->where('uuid', $before)
                ->value('id');

            if ($cursor === null) {
                throw new ModelNotFoundException('لم نجد الرسالة التي تطلب ما قبلها.');
            }

            $query->where('id', '<', $cursor);
        }

        /** @var Collection<int, Message> $page */
        $page = $query->orderByDesc('id')
            ->limit(CommunitySettings::messagePageSize())
            ->get()
            // Read newest-first for the LIMIT, rendered oldest-first for the eye.
            ->reverse()
            ->values();

        /*
        | The rank and the level beside the name (`FR-019`) — public rooms only.
        |
        | ⚠️ ONE CALL FOR THE WHOLE PAGE, not one per row, and not in the Resource:
        | a Resource runs once per message, so a lookup inside it is an N+1 by
        | construction. And NOT in a private conversation: a badge in front of the
        | class is social pride, while the same badge in a one-to-one thread with
        | the teacher is a score attached to a private question.
        */
        if ($conversation->kind->isPublic()) {
            $this->ranks->stamp($page, (int) $conversation->workspace_id);
        }

        // The sender's face — the mirror of the badges: private threads only.
        SenderFaces::stamp($page, $conversation);

        return [$conversation, $page];
    }
}
