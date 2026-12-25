<?php

declare(strict_types=1);

namespace App\Modules\Community\Actions;

use App\Models\User;
use App\Modules\Community\Enums\ConversationKind;
use App\Modules\Community\Http\Resources\ConversationResource;
use App\Modules\Community\Models\Conversation;
use App\Modules\Community\Models\ConversationParticipant;
use App\Modules\Community\Support\BanReader;
use App\Modules\Community\Support\RoomCourses;
use App\Modules\Community\Support\ThreadStaff;
use App\Modules\Tenancy\Support\Permissions;
use App\Shared\Actions\Action;
use App\Shared\Contracts\AssistantScopeDirectory;
use App\Shared\Contracts\GuardianDirectory;
use App\Shared\Support\GuardianPermission;
use App\Shared\Support\WorkspaceContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;

/**
 * Every conversation this person is in, newest activity first.
 *
 * ⚠️ THE STUDENT'S HALF FILTERS ON `conversation_participants` EXPLICITLY, and
 * nothing else does the job. A student is a member of no workspace, so
 * `WorkspaceContext::id()` is null and `WorkspaceScope::apply()` returns adding no
 * condition at all — a query without this filter answers 200 with every private
 * conversation on the platform in it, and no refusal anywhere to notice.
 *
 * ⚠️ AND THE TEACHER'S HALF IS DERIVED FROM THE AUTHORISER'S OWN PREDICATE, not
 * assembled beside it. The nearest convenient list — the participant rows — is
 * the wrong one for them: the teacher's side has none by design. So the branch
 * asks the same two questions the door asks, membership and
 * `mayActOnStudent()`, which is what keeps the screen and the endpoint from
 * disagreeing (the `ListLeaderboardScopes` lesson).
 */
class ListConversations extends Action
{
    /** How many threads one screen shows. Beyond this, search is the answer. */
    private const LIMIT = 200;

    public function __construct(
        private readonly AssistantScopeDirectory $assistants,
        private readonly BanReader $bans,
        private readonly GuardianDirectory $guardians,
        private readonly RoomCourses $roomCourses,
        private readonly ThreadStaff $threadStaff,
    ) {}

    /**
     * @param  string|null  $includeUuid  the thread the reader is opening, which is
     *                                    listed even while it holds no message
     * @param  bool  $counterpartsOnly  the SAME rows, loaded with nothing but who is
     *                                  at the other end of each (`ListOnlineCounterparts`):
     *                                  no last line, no photos, no stamps. The
     *                                  predicate and the confinement filter are
     *                                  untouched — two spellings of «whose threads
     *                                  are these» is the defect this Action exists
     *                                  to prevent.
     * @return Collection<int, Conversation>
     */
    public function handle(User $user, ?string $includeUuid = null, bool $counterpartsOnly = false): Collection
    {
        $workspaceId = app(WorkspaceContext::class)->id();

        $participantIds = ConversationParticipant::query()
            ->where('user_id', $user->getKey())
            ->pluck('conversation_id')
            ->all();

        $teacherSide = $workspaceId !== null
            && $user->hasPermissionTo(Permissions::CHAT_REPLY)
            && $user->workspaces()->withoutGlobalScopes()->whereKey($workspaceId)->exists();

        /*
        | ⚠️ A GUARDIAN'S THREADS ARE THEIR CHILDREN'S, DERIVED FROM THE SAME
        | PREDICATE THE DOOR ASKS (2026-09-28). A guardian has no participant row
        | — the thread is the child's, and a row of their own would outlive a
        | revoked relation — so their list is «private threads whose student is a
        | child of mine under `messages`», which is exactly what
        | `ConversationPolicy::view()` admits them on.
        */
        $childIds = $this->guardians
            ->childrenOf($user, GuardianPermission::Messages)
            ->map(fn (User $child): int => (int) $child->getKey())
            ->values()
            ->all();

        if ($participantIds === [] && ! $teacherSide && $childIds === []) {
            return collect();
        }

        // In the query, not after it: the page is cut at a fixed length.
        $listedTeacher = $teacherSide ? $this->threadStaff->listedTeacher($user, $workspaceId) : null;

        $rows = Conversation::query()
            ->withoutWorkspaceScope()
            // `workspace` is what titles the row for the STUDENT — see
            // `ConversationResource::counterpartyName()`. Eager-loaded rather than
            // read per row: a `whenLoaded` key that is simply absent makes the
            // page one query cheaper and the list nameless, which a budget test
            // reads as an improvement.
            ->with($counterpartsOnly
                ? ['student:id,uuid', 'workspace:id,owner_user_id', 'teacher:id,uuid']
                : ['lastMessage.sender', 'lastMessage.mediaAsset', ...ConversationResource::counterpartyLoads()])
            ->where(function (Builder $query) use ($participantIds, $teacherSide, $workspaceId, $childIds, $listedTeacher): void {
                // Skipped rather than compiled to `0 = 1` when empty — the same
                // predicate, but a constant arm keeps the planner from answering
                // the OR one index per arm, and a guardian has no participant
                // rows at all. (A leading `or` in a group is dropped by Laravel.)
                if ($participantIds !== []) {
                    $query->whereIn('id', $participantIds);
                }

                if ($childIds !== []) {
                    $query->orWhere(function (Builder $children) use ($childIds): void {
                        $children->whereIn('student_user_id', $childIds)
                            ->where('kind', ConversationKind::Private->value);
                    });
                }

                if ($teacherSide) {
                    $query->orWhere(function (Builder $mine) use ($workspaceId, $listedTeacher): void {
                        $mine->where('workspace_id', $workspaceId)
                            ->where('kind', ConversationKind::Private->value)
                            ->when($listedTeacher !== null, fn (Builder $query) => $query->where('teacher_user_id', $listedTeacher));
                    });
                }
            })
            /*
            | ⛔ A THREAD WITH NOTHING IN IT IS NOT LISTED (owner decision
            | 2026-09-28). Threads are born with their first message now, but the
            | rows opened empty before that stay in the table, and a list full of
            | conversations nobody wrote in is what the owner reported. The one
            | exception is the thread being opened, so its heading still resolves.
            */
            ->where(function (Builder $query) use ($includeUuid): void {
                $query->whereNotNull('last_message_id');

                if ($includeUuid !== null && $includeUuid !== '') {
                    $query->orWhere('uuid', $includeUuid);
                }
            })
            /*
            | The thread being opened first, whatever its pointer: an EMPTY one
            | sorts after every other row (NULLs last on MySQL), and past the
            | limit it would vanish from the one screen that asked for it.
            */
            ->when(
                $includeUuid !== null && $includeUuid !== '',
                fn (Builder $query) => $query->orderByRaw('CASE WHEN uuid = ? THEN 0 ELSE 1 END', [$includeUuid]),
            )
            ->orderByDesc('last_message_id')
            ->limit(self::LIMIT)
            ->get();

        foreach ($rows as $conversation) {
            $conversation->readByGuardian = $conversation->kind === ConversationKind::Private
                && in_array((int) $conversation->student_user_id, $childIds, true)
                && ! in_array($conversation->getKey(), $participantIds, true);
        }

        /*
        | ⛔ SPEC 010 · FR-005 — THE CONFINEMENT, READ ONCE FOR THE WHOLE SCREEN.
        | `null` is «not confined» (a teacher, an owner, an unconfined assistant,
        | a student), and then nothing below costs a query or changes a row.
        | Asked only of somebody who could be staff here, so a student's list
        | pays nothing for it.
        */
        $confinedTo = $workspaceId !== null && ($teacherSide || $user->hasPermissionTo(Permissions::CHAT_MODERATE))
            ? $this->assistants->scopedCourseIdsFor($user, $workspaceId)
            : null;

        /*
        | Filtered in memory, and the ceiling is one page. The students inside
        | the reader's scope are read ONCE PER WORKSPACE through
        | `scopedStudentIdsFor()` — the list form of `mayActOnStudent()`, on the
        | same enrolment predicate — so a CONFINED assistant pays one read per
        | scoped course instead of two per student (the sidebar re-reads this on
        | every message). Keyed by the THREAD's workspace, never the current one.
        | ⚠️ `null` is «not confined» → every student; `[]` is «confined to
        | nobody» → no student. Shared by the filter and the `can_moderate` stamp.
        */
        $studentsInScope = [];
        $mayActOnStudent = function (Conversation $conversation) use ($user, &$studentsInScope): bool {
            $workspace = (int) $conversation->workspace_id;

            if (! array_key_exists($workspace, $studentsInScope)) {
                $ids = $this->assistants->scopedStudentIdsFor($user, $workspace);
                $studentsInScope[$workspace] = $ids === null ? null : array_flip($ids);
            }

            $inScope = $studentsInScope[$workspace];

            return $this->assistants->mayActOnSession($user, $workspace, null, $conversation->threadTeacherId())
                || ($this->assistants->linkedTeacherOf($user, $workspace) === $conversation->threadTeacherId()
                    && ($inScope === null || isset($inScope[(int) $conversation->student_user_id])));
        };

        $roomCourses = $confinedTo === null
            ? []
            : $this->roomCourses->forMany($rows->filter(
                fn (Conversation $conversation): bool => $conversation->kind->isPublic()
                    && (int) $conversation->workspace_id === $workspaceId,
            ));

        $mine = $rows->filter(function (Conversation $conversation) use ($user, $participantIds, $teacherSide, $confinedTo, $roomCourses, $mayActOnStudent): bool {
            if ($conversation->kind->isPublic()) {
                /*
                | ⛔ A ROOM OUTSIDE A CONFINED ASSISTANT'S COURSES IS LISTED ONLY
                | IF THEY MAY READ IT — as a student, through #287's fall-through
                | (a seat, an enrolment, a group). A room reaches this list only
                | through a participant row, which nothing in the product writes
                | for a room today, so the policy call is paid for a set that is
                | empty in production; a room of their own courses is decided from
                | the batched course map, with no query at all.
                */
                if ($confinedTo === null || ! array_key_exists((int) $conversation->getKey(), $roomCourses)) {
                    return true;
                }

                $courseId = $roomCourses[(int) $conversation->getKey()];

                return ($courseId !== null && in_array($courseId, $confinedTo, true))
                    || Gate::forUser($user)->allows('view', $conversation);
            }

            if (! $teacherSide || in_array($conversation->getKey(), $participantIds, true) || $conversation->readByGuardian) {
                return true;
            }

            return $mayActOnStudent($conversation);
        })->values();

        if ($counterpartsOnly) {
            return $mine;
        }

        $this->stampStaffScope($mine, $user, $workspaceId, $confinedTo, $roomCourses, $mayActOnStudent);

        if (! $teacherSide) {
            return $mine;
        }

        return $this->stampBans($mine, (int) $workspaceId);
    }

    /**
     * Whether the reader's staff scope covers each thread — for `can_moderate`,
     * never for the door (`ModerateMessage` and `ConversationPolicy::moderate()`
     * ask the scope themselves on the request that acts).
     *
     * ⚠️ STAMPED ONLY FOR A CONFINED READER, AND ONLY FROM MEMORY: a room from
     * the batched course map, a private thread from the `mayActOnStudent()`
     * answer the filter already paid for. Everyone else is left unstamped and the
     * Resource answers from the directory's per-request memo — a teacher's list
     * costs exactly what it did.
     *
     * @param  Collection<int, Conversation>  $rows
     * @param  list<int>|null  $confinedTo
     * @param  array<int, int|null>  $roomCourses
     * @param  callable(Conversation): bool  $mayActOnStudent
     */
    private function stampStaffScope(
        Collection $rows,
        User $user,
        ?int $workspaceId,
        ?array $confinedTo,
        array $roomCourses,
        callable $mayActOnStudent,
    ): void {
        if ($confinedTo === null) {
            return;
        }

        foreach ($rows as $conversation) {
            // Another workspace's thread, or the reader's own as its student: the
            // Resource answers those without the scope, as it always has.
            if ((int) $conversation->workspace_id !== $workspaceId
                || (int) $conversation->student_user_id === (int) $user->getKey()) {
                continue;
            }

            if ($conversation->kind->isPublic()) {
                $courseId = $roomCourses[(int) $conversation->getKey()] ?? null;
                $conversation->readerInStaffScope = $courseId !== null && in_array($courseId, $confinedTo, true);

                continue;
            }

            $conversation->readerInStaffScope = $mayActOnStudent($conversation);
        }
    }

    /**
     * Whether each thread's student is banned right now — for the CONTROL, never
     * for the door.
     *
     * ⚠️ ONE QUERY FOR THE WHOLE SCREEN, AND ONLY ON THE TEACHER'S SIDE. A student
     * has no use for it and reading it for them would be telling one person about
     * another's standing. The property is public on the model rather than an
     * attribute, exactly as `ChatRankStamper` sets the sender's rank: a cast or an
     * accessor would invite a per-row read from inside the Resource, which is the
     * N+1 this method exists to avoid.
     *
     * @param  Collection<int, Conversation>  $rows
     * @return Collection<int, Conversation>
     */
    private function stampBans(Collection $rows, int $workspaceId): Collection
    {
        /** @var list<int> $studentIds */
        $studentIds = array_values(array_unique(
            $rows->pluck('student_user_id')->filter()->map(fn ($id): int => (int) $id)->all(),
        ));

        $banned = $this->bans->bannedAmong($studentIds, $workspaceId);

        foreach ($rows as $conversation) {
            $conversation->studentBanned = $banned[(int) $conversation->student_user_id] ?? false;
        }

        return $rows;
    }
}
