<?php

declare(strict_types=1);

namespace App\Modules\Community\Actions;

use App\Models\User;
use App\Modules\Community\Enums\ConversationKind;
use App\Modules\Community\Models\Conversation;
use App\Modules\Identity\Support\PlatformRole;
use App\Modules\Tenancy\Models\Workspace;
use App\Shared\Actions\Action;
use Illuminate\Support\Facades\Gate;

/**
 * Who a first message would go to, by the name the thread itself will carry.
 *
 * The compose page used to print a name out of its own address, so a link could say
 * one person and send to another. ⛔ Null for anybody who may not write there: a name
 * for every uuid would be a directory of students.
 */
class ReadRecipientName extends Action
{
    public function __construct(private readonly StartConversation $threads) {}

    public function handle(User $actor, string $workspaceUuid, ?string $studentUuid): ?string
    {
        $workspace = Workspace::query()->where('uuid', $workspaceUuid)->first();
        $student = $studentUuid === null ? $actor : User::query()->where('uuid', $studentUuid)->first();

        if (! $workspace instanceof Workspace || ! $student instanceof User) {
            return null;
        }

        $thread = $this->threads->find((int) $workspace->getKey(), (int) $student->getKey()) ?? new Conversation([
            'workspace_id' => $workspace->getKey(),
            'kind' => ConversationKind::Private,
            'student_user_id' => $student->getKey(),
        ]);

        return match (true) {
            Gate::forUser($actor)->denies('post', $thread) => null,
            $student->is($actor) => $workspace->name,
            $actor->platform_role === PlatformRole::Parent => trim($workspace->name).' — عن '.trim($student->name),
            default => $student->name,
        };
    }
}
