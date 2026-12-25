<?php

declare(strict_types=1);

namespace App\Modules\Community\Http\Resources;

use App\Modules\Community\Models\Conversation;
use App\Modules\Community\Models\Message;
use App\Modules\Identity\Support\AccountPhoto;
use App\Modules\Media\Models\MediaAsset;
use App\Modules\Tenancy\Support\Permissions;
use App\Shared\Contracts\AssistantScopeDirectory;
use App\Shared\Contracts\SessionAttendanceDirectory;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

/**
 * One thread on the list screen.
 *
 * ⚠️ THE COUNTERPART IS A NAME, NEVER AN EMAIL OR A PHONE NUMBER. This payload
 * reaches a student, and it names the other people in their teacher's workspace;
 * a contact detail here would be a directory of the teacher's staff handed to
 * everyone who ever asked a question.
 *
 * @mixin Conversation
 */
class ConversationResource extends JsonResource
{
    /** How much of the newest message the list previews (a one-line sidebar row). */
    private const PREVIEW_LENGTH = 140;

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        // Asked once per row: it feeds two keys, and on a single-row answer for a
        // confined assistant it is a policy call.
        $mayModerate = $this->readerMayModerate($request);

        return [
            'uuid' => $this->uuid,
            'kind' => $this->kind->value,

            /*
            | ⚠️ A BOOLEAN, NOT THE TIMESTAMP. The moment a teacher closed the
            | discussion is a moderation record and belongs in the panel; on the
            | screen it answers one question — may I write — and a time beside a
            | shut composer is an invitation to work out how long they have been
            | ignoring the room.
            */
            'is_locked' => $this->locked_at !== null,
            'student_name' => $this->whenLoaded('student', fn () => $this->student?->name),
            // The subject a ban is written against (`FR-064`). A uuid and no
            // contact detail: this payload reaches the student too, and the rule
            // in this class's docblock is that it carries names and nothing that
            // could be used to reach a person outside the product.
            'student_uuid' => $this->whenLoaded('student', fn () => $this->student?->uuid),

            /*
            | ⚠️ «WHO AM I TALKING TO» HAS TWO ANSWERS, AND THE LIST USED TO SEND
            | ONLY THE TEACHER'S. `student_name` is the counterpart for the
            | teacher's side and the reader's OWN name for the student's — so
            | every row on a student's screen was titled with their own name, on
            | a list whose entire purpose is telling threads apart. It shipped
            | because every fixture that exercised the list was a teacher's.
            |
            | The student's counterpart is the WORKSPACE, not a user: the thread
            | carries no teacher column, the teacher's side being derived from
            | membership, and an assistant may be the one who actually replies.
            | The workspace name is also the name the student chose the teacher by
            | in the marketplace, which is the one they will recognise.
            */
            // Another teacher's thread, read by whoever runs the academy: never the
            // one «راسِل» on the student's row should open.
            'with_teacher' => $this->otherTeacher($request),
            'counterparty_name' => $this->counterpartyName($request),
            'counterparty_avatar_url' => $this->counterpartyAvatarUrl($request),

            /*
            | Whether THIS reader may hide a message or ban the sender here: the
            | permission AND the assistant scope (spec 010 · FR-005), so a confined
            | assistant is not shown buttons that answer 403 in a room outside
            | their courses. Neither costs a query per row — spatie caches the
            | permission set, the list stamps the scope in bulk
            | (`ListConversations::stampStaffScope()`), and anyone not confined is
            | answered from the directory's per-request memo.
            */
            'can_moderate' => $mayModerate,

            /*
            | Whether the student is banned right now, so the control can offer
            | the action NOT yet taken. Stamped in bulk by `ListConversations`;
            | false for anyone who may not moderate, which is also the value a
            | student's own payload carries — one person's standing is not
            | another's business.
            */
            'student_banned' => $mayModerate && $this->studentBanned,
            'last_message' => $this->whenLoaded(
                'lastMessage',
                fn () => $this->lastMessage === null
                    ? null
                    : [
                        'uuid' => $this->lastMessage->uuid,
                        /*
                        | ⚠️ A PREVIEW, NOT THE BODY — because `body` is nullable
                        | now. A thread whose newest message is a photograph or a
                        | voice note would otherwise preview as an empty line, and
                        | the row would look like a conversation nobody has written
                        | in since the last text message.
                        |
                        | The words are built here rather than in the browser for
                        | the same reason role labels are: the client would need a
                        | second copy of them, and it would drift.
                        */
                        'body' => $this->messagePreview($this->lastMessage),
                        'sender_name' => $this->lastMessage->hidden_at === null && $this->lastMessage->relationLoaded('sender')
                            ? $this->lastMessage->sender?->name
                            : null,
                        'created_at' => $this->lastMessage->created_at?->toIso8601String(),
                    ],
            ),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }

    /**
     * One line describing the newest message, whatever it is made of.
     *
     * Text wins when there is text: a picture sent WITH a caption is best
     * previewed by the caption, which is what the sender chose to say about it.
     */
    private function messagePreview(Message $message): string
    {
        // Hiding leaves `last_message_id` on the hidden row, and the thread itself
        // drops it — this was the one read that still said its words.
        if ($message->hidden_at !== null) {
            return 'رسالة محذوفة';
        }

        $body = (string) ($message->body ?? '');

        if ($body !== '') {
            /*
            | ⚠️ A PREVIEW IS A LINE, NOT THE MESSAGE. The sidebar draws it on one
            | truncated line, for up to two hundred rows, re-read on every frame —
            | and a body may be 4000 characters. The thread's own read serves
            | every character; nothing on the client reads more than this.
            */
            return Str::limit($body, self::PREVIEW_LENGTH, '…');
        }

        if ($message->media_asset_id === null) {
            // Nothing was ever attached, and the body is empty — which the Action
            // refuses to write. A thread whose newest row is like that is a row
            // from before the rule existed, not a state the product can produce.
            return '…';
        }

        /*
         * ⚠️ THE LOCAL AND THE `instanceof` ARE BOTH LOAD-BEARING. Larastan types
         * this relation as non-nullable from its `BelongsTo<MediaAsset, $this>`
         * signature, so `?->` is reported as redundant — but at RUNTIME it really
         * can be null: 013's retention sweep archives and deletes assets while
         * `media_asset_id` stays on the message, and the relation then resolves to
         * nothing. Trusting the analyser here would be a fatal on the list screen
         * the first time an attachment aged out.
         */
        $asset = $message->mediaAsset;
        $mime = $asset instanceof MediaAsset ? (string) ($asset->mime_type ?? '') : '';

        if ($mime === '') {
            // The asset row is gone — archived by the retention sweep, or
            // deleted — or the relation was not eager-loaded. The thread is still
            // real and still opens.
            return 'مرفق';
        }

        return str_starts_with($mime, 'audio/') ? '🎤 رسالة صوتية' : '📷 صورة';
    }

    /**
     * The name of the OTHER side, from this reader's position.
     *
     * A public room has no counterpart at all — it is a class, not a person — so
     * it answers null and the screen falls back to the room's own heading.
     */
    private function counterpartyName(Request $request): ?string
    {
        if ($this->kind->isPublic()) {
            return null;
        }

        $reader = $request->user();

        if ($reader !== null && (int) $this->student_user_id === (int) $reader->getKey()) {
            return $this->relationLoaded('workspace') ? $this->resource->nameForStudent() : null;
        }

        /*
        | A guardian writes AS the child, so the other side is the teacher — and a
        | parent of two needs to know WHICH child's thread this is.
        */
        if ($this->readByGuardian && $this->relationLoaded('workspace') && $this->relationLoaded('student')) {
            return $this->resource->nameForStudent().' — عن '.trim((string) $this->student?->name);
        }

        if (! $this->relationLoaded('student') || $this->student === null) {
            return null;
        }

        $other = $this->otherTeacher($request);

        return $this->student->name.($other === null ? '' : ' — مع '.$other);
    }

    private function otherTeacher(Request $request): ?string
    {
        $reader = $request->user();

        if ($reader === null || $this->kind->isPublic() || $this->readByGuardian
            || (int) $this->student_user_id === (int) $reader->getKey()) {
            return null;
        }

        $theirs = app(AssistantScopeDirectory::class)->linkedTeacherOf($reader, (int) $this->workspace_id)
            ?? (int) $reader->getKey();

        return $this->teacher_user_id === null || (int) $this->teacher_user_id === $theirs || ! $this->relationLoaded('teacher')
            ? null
            : $this->teacher?->name;
    }

    /**
     * The face beside `counterparty_name`, from the same side of the same rule.
     *
     * The student is shown the TEACHER — the workspace owner, whose name the
     * workspace carries — and everybody on the teaching side is shown the
     * student. Null in a public room, and null when the relations were not
     * eager-loaded: a lookup here would be a query per row of the list
     * (`ListConversations` loads them through `AccountPhoto::eagerLoads()`).
     */
    private function counterpartyAvatarUrl(Request $request): ?string
    {
        if ($this->kind->isPublic()) {
            return null;
        }

        $reader = $request->user();

        $person = $reader !== null && (int) $this->student_user_id === (int) $reader->getKey()
            ? ($this->relationLoaded('teacher') ? $this->teacher : null)
            : ($this->relationLoaded('student') ? $this->student : null);

        // ⚠️ ONLY FROM LOADED PROFILES. Read otherwise, `teacherProfile` lazy-loads
        // under whatever workspace scope the reader is in — one query per row, and
        // an empty answer for a reader signed into another workspace.
        if ($person === null || ! $person->relationLoaded('teacherProfile') || ! $person->relationLoaded('studentProfile')) {
            return null;
        }

        return AccountPhoto::url($person);
    }

    /**
     * What a caller loads so `counterparty_name` and `counterparty_avatar_url`
     * are answered from memory — for the list and for a single thread alike.
     *
     * @return array<int|string, mixed>
     */
    public static function counterpartyLoads(): array
    {
        return [
            'student',
            'workspace',
            'teacher',
            ...AccountPhoto::eagerLoads('student'),
            ...AccountPhoto::eagerLoads('teacher'),
        ];
    }

    private function readerMayModerate(Request $request): bool
    {
        $reader = $request->user();

        if ($reader === null) {
            return false;
        }

        // The student is never a moderator of their own thread, and asking spatie
        // for them is asking about a person with no team id and therefore no
        // roles — a false that costs a lookup to reach.
        if ((int) $this->student_user_id === (int) $reader->getKey()) {
            return false;
        }

        if (! $reader->hasPermissionTo(Permissions::CHAT_MODERATE)) {
            /*
            | ⚠️ THE HOST OF THIS SESSION'S ROOM MODERATES IT WITHOUT THE
            | PERMISSION (2026-09-30) — `ConversationPolicy::moderate()`'s first
            | branch, asked through the same contract method so the lock button
            | and the door agree. Only a session room reaches the question, and a reader
            | without `sessions.host` stops at a cached permission check.
            */
            return $this->class_session_id !== null
                && app(SessionAttendanceDirectory::class)->hostsSession($reader, (int) $this->class_session_id);
        }

        // Stamped in bulk by the list — a whole screen answered from memory.
        if ($this->readerInStaffScope !== null) {
            return $this->readerInStaffScope;
        }

        // Whole-academy staff: the permission is the whole answer (spec 043).
        if (app(AssistantScopeDirectory::class)->actsForWholeAcademy($reader, (int) $this->workspace_id)) {
            return true;
        }

        /*
        | A confined assistant on a SINGLE-ROW answer (the room they opened, the
        | lock they toggled, the thread they started): the door itself, once.
        | Never reached per row of a list — `ListConversations` stamps every row
        | a confined reader can see.
        */
        return Gate::forUser($reader)->allows('moderate', $this->resource);
    }
}
