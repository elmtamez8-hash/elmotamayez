<?php

declare(strict_types=1);

namespace App\Modules\Community\Events;

use App\Modules\Community\Models\Message;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * A message was written.
 *
 * ⚠️ THE BROADCAST PAYLOAD IS TWO IDENTIFIERS AND NOTHING ELSE (`NFR-008`), and
 * that carries a DOUBLE LOAD. The first reason is the obvious one: a socket frame
 * is not an authorised response, and putting the body on the wire makes the
 * channel the access control for the words themselves.
 *
 * ⚠️ THE SECOND REASON IS REVOCATION, AND IT IS THE ONE A LATER READER WILL
 * «SIMPLIFY» AWAY. A channel is authorised ONCE, at subscribe, and the protocol
 * has no revocation call — so an assistant whose permission is withdrawn while
 * they are still connected keeps receiving every event on a channel they were
 * admitted to. With an identifier alone that is harmless: the fetch it provokes
 * goes through the authenticated route and is refused there, on the request after
 * the withdrawal, exactly as `SC-003` promises. Add the body to this payload and
 * the same withdrawal takes effect only when they close the tab.
 *
 * Two channels, because two screens listen: the open thread, and the list.
 *
 * ⚠️ IT CARRIES THE MESSAGE'S SCALARS, NOT THE MODEL. The event crosses the queue
 * twice per line (the broadcast job, then `NotifyOfflineRecipient`), and a model
 * on it is a `SELECT` on `messages` in each job only to restore three values.
 * The scalars are a TRANSPORT, not a payload: `broadcastWith()` still sends the
 * two identifiers and nothing else, for both reasons above.
 */
class MessagePosted implements ShouldBroadcast
{
    use Dispatchable;

    public readonly string $messageUuid;

    public readonly int $senderUserId;

    public readonly int $workspaceId;

    /** @param  list<string>  $recipientUuids  everyone whose list should move */
    public function __construct(
        Message $message,
        public readonly string $conversationUuid,
        public readonly array $recipientUuids,
    ) {
        $this->messageUuid = (string) $message->uuid;
        $this->senderUserId = (int) $message->sender_user_id;
        $this->workspaceId = (int) $message->workspace_id;
    }

    /** @return list<PrivateChannel> */
    public function broadcastOn(): array
    {
        $channels = [new PrivateChannel('conversation.'.$this->conversationUuid)];

        foreach ($this->recipientUuids as $uuid) {
            $channels[] = new PrivateChannel('user.'.$uuid);
        }

        return $channels;
    }

    public function broadcastAs(): string
    {
        return 'message.posted';
    }

    /** @return array<string, string> */
    public function broadcastWith(): array
    {
        return [
            'message_uuid' => $this->messageUuid,
            'conversation_uuid' => $this->conversationUuid,
        ];
    }
}
