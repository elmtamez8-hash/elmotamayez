<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Models\User;
use App\Modules\LiveSessions\Contracts\BroadcastProviderInterface;
use App\Modules\LiveSessions\Data\BroadcastCapabilities;
use App\Modules\LiveSessions\Data\JoinTicket;
use App\Modules\LiveSessions\Data\PublishRights;
use App\Modules\LiveSessions\Data\RecordingArtifact;
use App\Modules\LiveSessions\Data\RoomHandle;
use App\Modules\LiveSessions\Enums\HostAction;
use App\Modules\LiveSessions\Enums\ParticipantRole;
use App\Modules\LiveSessions\Exceptions\BroadcastProviderUnavailable;
use App\Modules\LiveSessions\Models\ClassSession;
use Carbon\CarbonImmutable;
use Closure;
use Throwable;

/**
 * A provider that claims everything and does it in memory.
 *
 * NFR-009 forbids a real network call in the suite, so a fake has to exist
 * whatever provider is eventually signed. Declaring every capability true is
 * what makes user story 4 — the recording becoming a lesson — testable end to
 * end before any contract exists.
 *
 * What that does NOT prove is written down rather than assumed: see the
 * Deferred Verification table in the feature plan. "Tested against a fake" and
 * "proved in production" are different claims, and a green gate must not be read
 * as the second one.
 */
class FakeBroadcastProvider implements BroadcastProviderInterface
{
    /** @var list<array{action: string, target: int|null, actor: int|null}> */
    public array $hostActions = [];

    /**
     * Who this fake believes is in the room.
     *
     * Only a test that needs a BULK action to name somebody sets it — the single
     * forms name their own target, and everywhere else the room is empty because
     * nothing in the suite ever connects to a provider.
     *
     * @var list<string>
     */
    public array $roomIdentities = [];

    public bool $roomClosed = false;

    /** Set by a test that wants the recording to be ready. */
    public ?RecordingArtifact $pendingRecording = null;

    /**
     * Whether this provider records at all.
     *
     * A real one declares it once and for ever; a fake needs to be BOTH, because
     * the sweep now asks the question before deciding whether a session that was
     * never written to is worth re-dispatching.
     */
    public bool $records = true;

    /**
     * An outage to raise from `recording()`.
     *
     * The real one reaches the network there, so "the provider is unreachable" is
     * a state the ingest job has to survive — and it did not, because the call
     * stood outside the `try`.
     */
    public ?Throwable $recordingError = null;

    /**
     * Run at the moment `recording()` is asked.
     *
     * The one seam a single-threaded test has for the interleaving that matters:
     * the ingest job reads `media_asset_id` BEFORE this call and claims it AFTER,
     * so a callback here is another runner winning inside that window.
     */
    public ?Closure $onRecording = null;

    /**
     * An outage to raise from `hostAction()`.
     *
     * The real adapter translates the vendor's error INSIDE itself, so what the
     * controller must survive is our own `BroadcastProviderUnavailable` — the
     * type a test can raise without importing the vendor's, which is the point of
     * the translation existing at all.
     */
    public ?Throwable $failWith = null;

    /**
     * Run at the moment `createRoom()` is asked.
     *
     * The same seam `onRecording` opens, for the same reason: `OpenBroadcastRoom`
     * reads `broadcast_room_id` as null, calls the provider, and claims the row
     * AFTER — so a callback here IS the other runner winning inside exactly that
     * window. Without it a sequential test can never reach the claim, because the
     * early return one line above catches every second call.
     */
    public ?Closure $onCreateRoom = null;

    /**
     * The rights each person's LAST ticket carried, by uuid — what a reload
     * would hand them. This is how a test proves a mute outlives a refresh.
     *
     * @var array<string, PublishRights>
     */
    public array $issuedRights = [];

    /**
     * Every live permission change, in order: `[identity => PublishRights]` per
     * call. A test that asserts «the host was never touched» reads this.
     *
     * @var list<array<string, PublishRights>>
     */
    public array $appliedRights = [];

    public function identifier(): string
    {
        return 'fake';
    }

    public function capabilities(): BroadcastCapabilities
    {
        return new BroadcastCapabilities(
            liveMedia: true,
            screenShare: true,
            recording: $this->records,
            hostControls: true,
            maxParticipants: 50,
        );
    }

    public function createRoom(ClassSession $session): RoomHandle
    {
        if ($this->onCreateRoom !== null) {
            ($this->onCreateRoom)($session);
        }

        return new RoomHandle(
            providerRoomId: $session->broadcast_room_id ?? 'fake-room-'.$session->getKey(),
            joinBaseUrl: 'https://fake.test/rooms',
        );
    }

    public function issueTicket(ClassSession $session, User $user, ParticipantRole $role, PublishRights $rights): JoinTicket
    {
        $this->issuedRights[(string) $user->uuid] = $rights;

        return new JoinTicket(
            roomUrl: 'https://fake.test/rooms/'.$session->uuid,
            token: 'fake-token-'.$user->getKey().'-'.$role->value,
            expiresAt: CarbonImmutable::now()->addMinutes(10),
            role: $role->value,
        );
    }

    /** @return list<string> */
    public function hostAction(ClassSession $session, HostAction $action, ?User $target = null, ?User $actor = null, array $studentIdentities = []): array
    {
        if ($this->failWith !== null) {
            throw $this->failWith;
        }

        $this->hostActions[] = [
            'action' => $action->value,
            'target' => $target?->getKey() === null ? null : (int) $target->getKey(),
            // Recorded because it is the whole of what a bulk action must get
            // right: «الجميع» excludes the host, and the actor is how it knows
            // which participant that is.
            'actor' => $actor?->getKey() === null ? null : (int) $actor->getKey(),
            // The seat holders a bulk form may touch — every host is outside it.
            'students' => $studentIdentities,
        ];

        /*
         * The real adapter answers with whoever it found in the room. Here the
         * room is a list nobody joined, so a single action names its target and
         * a bulk one names whatever the test put in `roomIdentities` — set by a
         * test that needs a removal to be RECORDED, and empty everywhere else.
         */
        if ($action->isBulk()) {
            return array_values(array_filter(
                $this->roomIdentities,
                fn (string $identity): bool => $identity !== $actor?->uuid
                    && in_array($identity, $studentIdentities, true),
            ));
        }

        return $action === HostAction::Remove && $target !== null ? [(string) $target->uuid] : [];
    }

    /**
     * Records the change and answers with whoever of the map is «in the room»
     * (`$roomIdentities`) — the real adapter's contract.
     */
    public function applyPublishRights(ClassSession $session, array $rights): array
    {
        if ($this->failWith !== null) {
            throw $this->failWith;
        }

        $this->appliedRights[] = $rights;

        return array_values(array_filter(
            array_keys($rights),
            fn (string $identity): bool => in_array($identity, $this->roomIdentities, true),
        ));
    }

    /** Whether whoever is asked about is connected; null is an outage. */
    public ?bool $inRoom = true;

    public int $inRoomAsked = 0;

    public function isInRoom(ClassSession $session, User $user): bool
    {
        $this->inRoomAsked++;

        return $this->inRoom ?? throw new BroadcastProviderUnavailable('خدمة البث لا تستجيب.');
    }

    public function closeRoom(ClassSession $session): void
    {
        $this->roomClosed = true;
    }

    /** What the next webhook reads as a join; null for «nothing to act on». */
    public ?array $joined = null;

    public function participantJoined(string $body, ?string $signature): ?array
    {
        return $this->joined;
    }

    public function recording(ClassSession $session): ?RecordingArtifact
    {
        if ($this->onRecording !== null) {
            ($this->onRecording)($session);
        }

        if ($this->recordingError !== null) {
            throw $this->recordingError;
        }

        return $this->pendingRecording;
    }
}
