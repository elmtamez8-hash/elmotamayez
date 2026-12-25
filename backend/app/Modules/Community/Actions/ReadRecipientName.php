<?php

declare(strict_types=1);

namespace App\Modules\Community\Actions;

use App\Models\User;
use App\Modules\Community\Data\ThreadTarget;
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

    public function handle(User $actor, string $workspaceUuid, ?string $studentUuid, ThreadTarget $target = new ThreadTarget): ?string
    {
        $workspace = Workspace::query()->where('uuid', $workspaceUuid)->first();
        $student = $studentUuid === null ? $actor : User::query()->where('uuid', $studentUuid)->first();

        if (! $workspace instanceof Workspace || ! $student instanceof User) {
            return null;
        }

        $thread = $this->threads->thread($actor, $workspace, $student, $target);

        return match (true) {
            Gate::forUser($actor)->denies('post', $thread) => null,
            $student->is($actor) => $thread->nameForStudent(),
            $actor->platform_role === PlatformRole::Parent => $thread->nameForStudent().' — عن '.trim($student->name),
            default => $student->name,
        };
    }
}
