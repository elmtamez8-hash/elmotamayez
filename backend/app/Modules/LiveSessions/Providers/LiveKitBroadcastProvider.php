<?php

declare(strict_types=1);

namespace App\Modules\LiveSessions\Providers;

use Agence104\LiveKit\AccessToken;
use Agence104\LiveKit\AccessTokenOptions;
use Agence104\LiveKit\EgressServiceClient;
use Agence104\LiveKit\RoomCreateOptions;
use Agence104\LiveKit\RoomServiceClient;
use Agence104\LiveKit\VideoGrant;
use Agence104\LiveKit\WebhookReceiver;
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
use App\Modules\LiveSessions\Exceptions\InvalidBroadcastSignature;
use App\Modules\LiveSessions\Exceptions\UnsupportedCapability;
use App\Modules\LiveSessions\Models\ClassSession;
use App\Modules\LiveSessions\Support\SessionSettings;
use Carbon\CarbonImmutable;
use DomainException;
use Google\Protobuf\Internal\GPBType;
use Google\Protobuf\Internal\RepeatedField;
use Livekit\EgressInfo;
use Livekit\EgressStatus;
use Livekit\EncodedFileOutput;
use Livekit\ParticipantInfo;
use Livekit\ParticipantInfo\Kind;
use Livekit\ParticipantPermission;
use Livekit\RoomCompositeEgressRequest;
use Livekit\RoomEgress;
use Livekit\S3Upload;
use Livekit\TrackInfo;
use Livekit\TrackSource;
use Livekit\TrackType;
use Throwable;
use Twirp\Error as TwirpError;
use Twirp\ErrorCode;

/**
 * The one file in the codebase that knows the provider's name (017 FR-002).
 *
 * A thin adapter, deliberately: the library signs the ticket, speaks protobuf
 * and holds the room. What stays ours is everything it cannot know — who may
 * sit, which seat was billed, and how long anyone actually stayed. Attendance
 * never passes through this class at all, exactly as it never passed through
 * NullBroadcastProvider (research §R3).
 *
 * Capabilities are declared false here and flipped one story at a time, each in
 * the same commit that implements the method behind it. The contract test holds
 * a provider to what it claims, so the adapter is honest about itself at every
 * point in its construction rather than only at the end.
 */
final class LiveKitBroadcastProvider implements BroadcastProviderInterface
{
    /**
     * The only participant attributes this product writes: «ارفع يدك» and
     * «لم أفهم».
     *
     * ⚠️ THE SAME KEYS ARE READ IN THE BROWSER (`BroadcastStage` ·
     * `ParticipantsPanel`) and there is no way to share a constant across that
     * boundary — so they are named here once, and a rename is a change in three
     * files that no compiler will pair up. Anything ELSE that turns up in a
     * participant's attributes is somebody's keyboard: they are written by the
     * client that owns them, which is what makes a hand go up with no round trip
     * and exactly why nothing may be rendered from them as text.
     */
    private const SIGNAL_ATTRIBUTES = ['hand', 'confused'];

    public function __construct(
        private readonly SessionSettings $settings,
        private ?RoomServiceClient $rooms = null,
        private ?EgressServiceClient $egress = null,
    ) {}

    public function identifier(): string
    {
        return 'livekit';
    }

    public function capabilities(): BroadcastCapabilities
    {
        return new BroadcastCapabilities(
            // US1: the room carries audio and video, and a participant may share
            // a screen. Flipped in the same change that implements them.
            liveMedia: true,
            screenShare: true,
            // US3: the room records itself into our own bucket.
            recording: true,
            // US2: mute and remove reach the provider; ending never does.
            hostControls: true,
            maxParticipants: $this->settings->maxParticipants(),
        );
    }

    public function createRoom(ClassSession $session): RoomHandle
    {
        $name = $this->roomName($session);

        // Idempotent, and cheaper than idempotent: a session already carrying a
        // room keeps it without a call at all, so a retried job cannot strand
        // the room half the class is already sitting in.
        if ($session->broadcast_room_id === null) {
            $lifetime = $this->roomLifetimeSeconds($session);

            /*
             * ⚠️ THE PROVIDER BEING DOWN IS AN ANSWER, AND IT USED TO BE A 500.
             *
             * `TwirpError` escaped this call uncaught — a transport failure as
             * much as a protocol one — so the teacher's screen carried
             * «cURL error 6: Could not resolve host …» naming our internal host,
             * and in production, with `APP_DEBUG` off, carried nothing at all.
             * The quickstart calls this step the most important and the least
             * noticed, for the reason it is: a provider outage is the one failure
             * nobody is accountable for, so nobody checks that it is SAID.
             *
             * Translated here because this is the one file allowed to know the
             * vendor's name (`FR-002`), and into a type of its own rather than
             * the module's uniform refusal — see BroadcastProviderUnavailable for
             * why an outage may be named while an entitlement may not.
             */
            try {
                $this->rooms()->createRoom(
                    (new RoomCreateOptions)
                        ->setName($name)
                    // FR-003: the ceiling is PASSED to the provider, not merely
                    // declared to our own callers.
                        ->setMaxParticipants($this->settings->maxParticipants())
                    // Both timeouts are derived from this session's length. A
                    // constant would close a three-hour lesson's room in the
                    // middle of it (research §R5).
                        ->setEmptyTimeout($lifetime)
                        ->setDepartureTimeout($lifetime)
                        ->setEgress($this->automaticEgress($name))
                );
            } catch (TwirpError $e) {
                throw new BroadcastProviderUnavailable(
                    'تعذّر فتحُ غرفةِ البثّ الآن — خدمةُ البثِّ لا تستجيب. لم يُحتسَب على أحدٍ شيء، وأعِد المحاولةَ بعد قليل.',
                    previous: $e,
                );
            }
        }

        return new RoomHandle(
            providerRoomId: $session->broadcast_room_id ?? $name,
            joinBaseUrl: (string) config('sessions.livekit.url'),
        );
    }

    /**
     * Mint a ticket. Purely local arithmetic — NO network call. Ever.
     *
     * BroadcastController::presence() re-runs IssueJoinTicket on every heartbeat,
     * per participant, every 30 seconds. One provider call in here and a LiveKit
     * outage answers 403 to every ping — which marks the entire class absent
     * (research §R3 · FR-015). The room does not need to exist for a token to be
     * valid, so there is nothing to check anyway.
     */
    public function issueTicket(ClassSession $session, User $user, ParticipantRole $role, PublishRights $rights): JoinTicket
    {
        $ttlMinutes = $this->settings->ticketTtlMinutes();
        $expiresAt = CarbonImmutable::now()->addMinutes($ttlMinutes);

        $isHost = $role === ParticipantRole::Host;

        $grant = (new VideoGrant)
            ->setRoomJoin()
            // This room and no other. The grant is the whole door.
            ->setRoomName($this->roomName($session))
            /*
             * ⚠️ `canPublish` STAYS TRUE FOR EVERYONE, AND NARROWING HAPPENS IN
             * THE SOURCE LIST. Setting it false to mute a student would take
             * her camera too. The sources are what the host decides.
             */
            ->setCanPublish(true)
            ->setCanSubscribe(true)
            /*
             * A raised hand, and nothing else, is what this permits.
             *
             * Attributes are synced by the provider to everyone in the room and
             * REPLAYED to whoever joins later, which a data message is not — so a
             * hand raised before the teacher opened their laptop is still up when
             * they arrive. That is the whole reason it is an attribute.
             *
             * ⚠️ AND IT IS CLIENT-WRITTEN BY DEFINITION, so nothing may render it
             * as text. The screen reads one key as a boolean and draws an icon; a
             * participant who writes a sentence into their own attributes has
             * written it to a value nobody prints. The role is NOT here — it
             * lives in the signed grant above, where its holder cannot reach it.
             *
             * ⚠️ FALSE FOR A HOST (2026-09-30): the teacher has no hand to raise
             * and no «لم أفهم» to press, and clearing a student's signals is an
             * admin call from the server, not the host's own grant.
             */
            ->setCanUpdateOwnMetadata($rights->updateOwnSignals)
            // FR-010: the role lives INSIDE the ticket, so its holder cannot
            // promote themselves by editing anything they can reach.
            ->setRoomAdmin($isHost);

        if (! $isHost) {
            /*
             * ⚠️ AN EMPTY LIST MEANS «EVERY SOURCE», in the grant and in the
             * permission update alike — so a student's list always names the
             * camera, and the host's is left unset (null is dropped from the
             * token) rather than written as `[]`.
             *
             * And no data channel for a student: an open one is an unmoderated
             * chat beside the moderated one. The HOST keeps it — the live poll
             * (frontend/src/lib/live-poll.ts) is sent that way, and this line is
             * what lets a student's screen trust that a poll came from a host.
             */
            $grant->setCanPublishSources($this->grantSources($rights))
                ->setCanPublishData(false);
        }

        $token = (new AccessToken(
            (string) config('sessions.livekit.key'),
            (string) config('sessions.livekit.secret'),
            (new AccessTokenOptions)
                // FR-006: the uuid, never the person's name. The identity is
                // echoed to every other participant in the room.
                ->setIdentity($user->uuid)
                // FR-007. The library's own default is SIX HOURS: a forgotten
                // setTtl() ships green and opens the room long after the lesson.
                ->setTtl($ttlMinutes * 60)
        ))->setGrant($grant)->toJwt();

        return new JoinTicket(
            roomUrl: (string) config('sessions.livekit.url'),
            token: $token,
            expiresAt: $expiresAt,
            role: $role->value,
        );
    }

    /** @return list<string> */
    public function hostAction(ClassSession $session, HostAction $action, ?User $target = null, ?User $actor = null, array $studentIdentities = []): array
    {
        // ⚠️ ENDING IS OURS, AND THERE IS DELIBERATELY NO BRANCH FOR IT.
        //
        // PerformHostAction turns End into CloseBroadcastRoom before it ever
        // reaches this interface, because `room_closed_at` is what refuses
        // re-entry — not the provider. A branch here would be a second way to
        // close one room, and the two would drift the first time either changed.
        if ($action === HostAction::End) {
            return [];
        }

        $room = $this->roomName($session);

        if ($action->isBulk()) {
            return $this->applyToWholeRoom($room, $action, $actor?->uuid, $studentIdentities);
        }

        if ($target === null) {
            return [];
        }

        $identity = $target->uuid;

        /*
         * ⚠️ «THEY ARE NOT IN THE ROOM» IS AN ANSWER, NOT A CRASH — AND IT WAS A 500.
         *
         * A teacher presses mute on the participant list; the student closed
         * their laptop a second earlier. LiveKit answers `TwirpError: participant
         * does not exist`, which nothing caught: `BroadcastController::host()`
         * handles `UnsupportedCapability` and `DomainException` and neither is
         * this, so the teacher read «حدث خطأ» — with `APP_DEBUG` on, a stack
         * trace — over the most ordinary event in a live lesson. Measured against
         * a real LiveKit project on 2026-08-26 (`T051` step ٧); no test could see
         * it, because a fake provider has no participants to be missing.
         *
         * It is translated HERE and not in the controller: this is the one file
         * that may know the provider's name (FR-002), and a `TwirpError` caught
         * upstairs would put the vendor's vocabulary in a controller. NotFound
         * alone becomes a sentence — every other code is still a real failure and
         * must keep travelling, exactly as `closeRoom()` decided for itself.
         */
        try {
            match ($action) {
                HostAction::Remove => $this->rooms()->removeParticipant($room, $identity),
                // Unreachable: `End`, every bulk form and every publish-rights
                // action (mute included — it is `applyPublishRights()` now) never
                // come here. The arm makes anything else a NO-OP rather than an
                // UnhandledMatchError mid-lesson — and a no-op can never end a
                // lesson or disconnect anyone, which a fallthrough to «remove»
                // or «end» would.
                default => null,
            };
        } catch (TwirpError $e) {
            throw $this->translate($e, 'هذا المشارك لم يعد في الغرفة.');
        }

        return [$identity];
    }

    /**
     * One press, the whole room.
     *
     * ⚠️ THE RECORDER IS A PARTICIPANT, AND «إخراج الجميع» WOULD HAVE EVICTED IT.
     * The egress joins the room as a participant of its own — `EG_…`, seen in the
     * live participant list on 2026-08-26 — so a loop over everyone removes the
     * recording mid-lesson and mutes a track that belongs to a robot. Only
     * `STANDARD` participants are people; anything else is infrastructure and is
     * skipped. Nothing in a fake provider could have shown this.
     *
     * ⚠️ AND SOMEBODY LEAVING MID-LOOP MUST NOT ABORT THE REST. The list is a
     * snapshot; by the time the fourth student is reached the second may have
     * closed their laptop, and `NotFound` there means the action already
     * happened. It is skipped per participant rather than raised, because the
     * teacher asked about the ROOM, not about that person — the single-target
     * form still answers «هذا المشارك لم يعد في الغرفة», where it is the answer.
     *
     * @param  list<string>  $studentIdentities  the only identities this may touch
     * @return list<string> the identities actually acted on — what the caller
     *                      stamps, so a removal outlives the disconnect
     */
    private function applyToWholeRoom(string $room, HostAction $action, ?string $exceptIdentity, array $studentIdentities): array
    {
        $students = array_flip($studentIdentities);
        $touched = [];

        try {
            // ⚠️ INSIDE THE `try`, AND IT STOOD OUTSIDE ONE ENTIRELY. This is a
            // live HTTP call: a LiveKit blip while the teacher pressed «اكتم
            // الجميع» threw a raw TwirpError past a controller that catches
            // neither it nor anything it extends — a 500 carrying the vendor's
            // transport vocabulary, which is the exact defect `createRoom()` was
            // fixed for one method above.
            $participants = $this->rooms()->listParticipants($room)->getParticipants();
        } catch (TwirpError $e) {
            throw $this->translate($e);
        }

        foreach ($participants as $participant) {
            if (! $participant instanceof ParticipantInfo || $participant->getKind() !== Kind::STANDARD) {
                continue;
            }

            $identity = (string) $participant->getIdentity();

            // ⚠️ THE SEAT HOLDERS AND NOBODY ELSE (2026-09-30). The actor is
            // skipped as before, and so is every OTHER host: a co-teacher or an
            // assistant host is not in the list the caller built.
            if ($identity === $exceptIdentity || ! isset($students[$identity])) {
                continue;
            }

            try {
                match ($action) {
                    HostAction::RemoveAll => $this->rooms()->removeParticipant($room, $identity),
                    HostAction::LowerHands => $this->clearSignals($room, $participant),
                    default => null,
                };
                $touched[] = $identity;
            } catch (TwirpError $e) {
                if ($e->getErrorCode() !== ErrorCode::NotFound) {
                    throw $this->translate($e);
                }
            }
        }

        return $touched;
    }

    /**
     * Clear one person's raised hand and «لم أفهم», if either is set.
     *
     * ⚠️ ONE BUTTON FOR BOTH, WHICH IS WHY IT READS «امسح الإشارات». A teacher
     * who has just re-explained the point wants the room quiet again; clearing
     * the hands and leaving four «لم أفهم» behind would make the count on their
     * screen a number about a moment that has passed.
     *
     * An empty value DELETES the attribute rather than storing `""` — the SDK
     * says so, and the student's own control writes the same empty string, so
     * «lowered» has one spelling. Skipped when neither key is set, so clearing a
     * room with two hands up costs two calls and not twenty.
     */
    private function clearSignals(string $room, ParticipantInfo $participant): void
    {
        $attributes = $participant->getAttributes();
        $clear = [];

        foreach (self::SIGNAL_ATTRIBUTES as $key) {
            if (($attributes[$key] ?? '') !== '') {
                $clear[$key] = '';
            }
        }

        if ($clear === []) {
            return;
        }

        $this->rooms()->updateParticipant($room, $participant->getIdentity(), attributes: $clear);
    }

    /**
     * A student's microphone and screen, as PERMISSIONS — applied now.
     *
     * ⚠️ ONE LIST CALL, THEN ONE UPDATE PER PERSON IN THE ROOM. The list is also
     * what tells us who is actually here: somebody in the map who is not is
     * skipped, because the caller stored the decision and their next ticket
     * carries it. The same `NotFound` race as the bulk forms is skipped per
     * participant for the same reason.
     *
     * ⚠️ AND ONLY `STANDARD` PARTICIPANTS WHOSE IDENTITY THE CALLER NAMED. The
     * recorder is a participant (`EG_…`) and every host is outside the map, so
     * neither can be muted by «اكتم الجميع».
     *
     * @param  array<string, PublishRights>  $rights
     * @return list<string>
     */
    public function applyPublishRights(ClassSession $session, array $rights): array
    {
        if ($rights === []) {
            return [];
        }

        $room = $this->roomName($session);
        $applied = [];

        try {
            $participants = $this->rooms()->listParticipants($room)->getParticipants();
        } catch (TwirpError $e) {
            // No room yet is «nobody to apply it to», not an outage: the host
            // may decide before anyone has joined, and the tickets carry it.
            if ($e->getErrorCode() === ErrorCode::NotFound) {
                return [];
            }

            throw $this->translate($e);
        }

        foreach ($participants as $participant) {
            if (! $participant instanceof ParticipantInfo || $participant->getKind() !== Kind::STANDARD) {
                continue;
            }

            $identity = (string) $participant->getIdentity();
            $wanted = $rights[$identity] ?? null;

            if ($wanted === null) {
                continue;
            }

            try {
                /*
                 * ⚠️ THE BELT FIRST: mute what is live before narrowing. The
                 * provider documents unpublishing on a revoked `canPublish`, not
                 * on a narrowed source list, so an open microphone is closed by
                 * hand — and the permission then stops her opening it again.
                 */
                $this->muteRevokedTracks($room, $participant, $wanted);

                $this->rooms()->updateParticipant($room, $identity, permission: $this->permissionFor($wanted));
                $applied[] = $identity;
            } catch (TwirpError $e) {
                if ($e->getErrorCode() !== ErrorCode::NotFound) {
                    throw $this->translate($e);
                }
            }
        }

        return $applied;
    }

    /**
     * The WHOLE permission set, because the update replaces it.
     *
     * ⚠️ EVERY FIELD IS WRITTEN, AND A PROTOBUF FIELD LEFT OUT IS `false`. A
     * permission carrying only the source list would ship `can_subscribe =
     * false` — the student stops seeing and hearing the lesson — and
     * `can_publish = false`, which takes her camera. That is a «mute» that
     * behaves like a removal, and `LiveKitAdapterTest` asserts each field.
     */
    private function permissionFor(PublishRights $rights): ParticipantPermission
    {
        return new ParticipantPermission([
            'can_subscribe' => true,
            'can_publish' => true,
            'can_publish_data' => false,
            'can_publish_sources' => $this->permissionSources($rights),
            'hidden' => false,
            'recorder' => false,
            'can_update_metadata' => $rights->updateOwnSignals,
            'agent' => false,
            'can_subscribe_metrics' => false,
        ]);
    }

    /**
     * The grant spells a source as a string; the permission update as a number.
     * Both vocabularies live here and nowhere else.
     *
     * @return list<string>
     */
    private function grantSources(PublishRights $rights): array
    {
        $sources = ['camera'];

        if ($rights->microphone) {
            $sources[] = 'microphone';
        }

        if ($rights->screenShare) {
            $sources[] = 'screen_share';
            $sources[] = 'screen_share_audio';
        }

        return $sources;
    }

    /** @return list<int> */
    private function permissionSources(PublishRights $rights): array
    {
        $sources = [TrackSource::CAMERA];

        if ($rights->microphone) {
            $sources[] = TrackSource::MICROPHONE;
        }

        if ($rights->screenShare) {
            $sources[] = TrackSource::SCREEN_SHARE;
            $sources[] = TrackSource::SCREEN_SHARE_AUDIO;
        }

        return $sources;
    }

    /**
     * Mute every live track of a source the new rights no longer allow.
     *
     * ⚠️ THE TRACK ID IS RESOLVED IN HERE, from the participant the list call
     * already returned — no second read. Widening the interface to take a
     * `trackSid` would put the provider's vocabulary into the contract that
     * exists to keep it out (research §R8). Every track, not the first: someone
     * with two microphones is exactly the case a single track would miss.
     */
    private function muteRevokedTracks(string $room, ParticipantInfo $participant, PublishRights $rights): void
    {
        foreach ($participant->getTracks() as $track) {
            if (! $track instanceof TrackInfo || $track->getMuted()) {
                continue;
            }

            $source = $track->getSource();
            $revoked = match (true) {
                $source === TrackSource::MICROPHONE,
                $source === TrackSource::UNKNOWN && $track->getType() === TrackType::AUDIO => ! $rights->microphone,
                $source === TrackSource::SCREEN_SHARE,
                $source === TrackSource::SCREEN_SHARE_AUDIO => ! $rights->screenShare,
                default => false,
            };

            if ($revoked) {
                $this->rooms()->mutePublishedTrack($room, (string) $participant->getIdentity(), $track->getSid(), true);
            }
        }
    }

    public function isInRoom(ClassSession $session, User $user): bool
    {
        try {
            $participants = $this->rooms()->listParticipants($this->roomName($session))->getParticipants();
        } catch (TwirpError $e) {
            if ($e->getErrorCode() === ErrorCode::NotFound) {
                return false;
            }

            throw $this->translate($e);
        }

        foreach ($participants as $participant) {
            if ($participant instanceof ParticipantInfo
                && $participant->getKind() === Kind::STANDARD
                && (string) $participant->getIdentity() === (string) $user->uuid) {
                return true;
            }
        }

        return false;
    }

    public function closeRoom(ClassSession $session): void
    {
        try {
            // Disconnects everyone still in it and stops the egress with it.
            $this->rooms()->deleteRoom($this->roomName($session));
        } catch (TwirpError $e) {
            // Only "there is no such room" is swallowed — closing twice must be
            // free. Swallowing everything would turn a provider outage into a
            // session that looks cleanly closed and never was.
            if ($e->getErrorCode() !== ErrorCode::NotFound) {
                throw $this->translate($e);
            }
        }
    }

    /**
     * The vendor's answer, in our own vocabulary.
     *
     * ⚠️ THE TRANSLATION LIVES HERE BECAUSE THIS IS THE ONE FILE ALLOWED TO KNOW
     * THE VENDOR'S NAME (`FR-002`). A `TwirpError` caught in a controller would
     * put the provider's transport wording in front of a teacher — and it did:
     * three of the five methods rethrew raw, so every code except `NotFound`
     * arrived as a 500 with a stack trace behind it.
     *
     * Two answers, and they are different questions. `NotFound` is an ordinary
     * event in a live lesson — somebody closed their laptop a second before the
     * button was pressed — so it is a `DomainException` and a sentence, when the
     * caller has one to give. Everything else is the service failing, which is
     * `BroadcastProviderUnavailable` ⇒ 503: naming an outage leaks nothing,
     * because unlike entitlement it does not vary with who is asking.
     */
    private function translate(TwirpError $e, ?string $notFoundMessage = null): Throwable
    {
        if ($e->getErrorCode() === ErrorCode::NotFound && $notFoundMessage !== null) {
            return new DomainException($notFoundMessage);
        }

        return new BroadcastProviderUnavailable(
            'خدمةُ البثِّ لا تستجيب الآن. لم يتغيّر شيءٌ في الحصّة، وأعِد المحاولةَ بعد قليل.',
            previous: $e,
        );
    }

    public function recording(ClassSession $session): ?RecordingArtifact
    {
        $completed = $this->completedEgress($session);

        if ($completed === null) {
            return null;
        }

        /*
         * ⚠️ THE SERVER FILLS THE DEPRECATED SINGULAR FIELD, AND READING ONLY THE
         * PLURAL ONE LOSES EVERY RECORDING SILENTLY.
         *
         * We request `file_outputs`, so `file_results` is the field that should
         * come back — and against LiveKit Cloud on 2026-08-18 it came back ABSENT,
         * with the whole result under the deprecated `file` instead:
         *
         *     "status":"EGRESS_COMPLETE","file":{"size":"15564521",
         *      "location":"https://….r2.cloudflarestorage.com/…/session-….mp4"}
         *
         * An empty `file_results` on a COMPLETE egress reads exactly like "not
         * finished yet", so the sweep would have re-asked until the attempt limit,
         * marked the session failed, and released the teacher's held fee against a
         * file sitting intact in our own bucket. Nothing would have been logged.
         *
         * Both are read, plural first: `file` is deprecated and will disappear,
         * `file_results` is what a newer server sends. The library announces the
         * deprecation on every call already — it fires while PARSING the response,
         * before we touch any accessor — so reaching for it adds noise we cannot
         * avoid and no risk we do not already carry.
         */
        $file = $completed->getFileResults()[0] ?? $completed->getFile();

        if ($file === null) {
            return null;
        }

        return new RecordingArtifact(
            // Points at OUR bucket, which is what makes FR-012 trivial rather
            // than a rule someone has to remember: there is no provider-hosted
            // link in existence to leak.
            downloadUrl: (string) $file->getLocation(),
            sizeBytes: (int) $file->getSize(),
            // The library reports nanoseconds.
            durationSeconds: (int) round(((int) $file->getDuration()) / 1_000_000_000),
            mimeType: 'video/mp4',
        );
    }

    private function completedEgress(ClassSession $session): ?EgressInfo
    {
        foreach ($this->egress()->listEgress($this->roomName($session))->getItems() as $item) {
            // Anything else — starting, active, ending, failed — is "not yet",
            // answered with null rather than an exception (FR-013). "Not
            // finished" is the expected reply to the first call after every
            // single session.
            if ($item instanceof EgressInfo && $item->getStatus() === EgressStatus::EGRESS_COMPLETE) {
                return $item;
            }
        }

        return null;
    }

    /**
     * Recording, attached to the room itself rather than started by hand.
     *
     * ⚠️ THIS IS WHY THERE IS NO `egress_id` COLUMN AND NO START/STOP CALL.
     * Declaring the egress on the room means it begins when the room does and
     * ends when `deleteRoom` does — one lifecycle, not two that can disagree. A
     * manual `startEgress` needs its id stored, its failure handled, and its
     * `stopEgress` guaranteed to run, and the day one of those is missed is the
     * day a lesson records nothing and nobody finds out until a student asks.
     *
     * The destination is an S3-compatible bucket WE own (Cloudflare R2), and the
     * provider carries the write credential. FR-012 then costs nothing: no
     * provider-hosted link exists to leak, because the file was never theirs.
     */
    private function automaticEgress(string $roomName): RoomEgress
    {
        /** @var array<string, string|null> $bucket */
        $bucket = (array) config('sessions.livekit.egress');

        $file = (new EncodedFileOutput)
            // Named after the room, so the ingest job finds it without a lookup
            // table and a re-run overwrites rather than multiplying files.
            ->setFilepath($roomName.'.mp4')
            ->setS3(
                (new S3Upload)
                    ->setBucket((string) ($bucket['bucket'] ?? ''))
                    ->setEndpoint((string) ($bucket['endpoint'] ?? ''))
                    ->setRegion((string) ($bucket['region'] ?? ''))
                    ->setAccessKey((string) ($bucket['key'] ?? ''))
                    ->setSecret((string) ($bucket['secret'] ?? ''))
                    // R2 addresses buckets by path, not by subdomain.
                    ->setForcePathStyle(true)
            );

        // `file_outputs`, not the singular `file`: the latter is deprecated in
        // the proto and emits a deprecation on every room created.
        $outputs = new RepeatedField(GPBType::MESSAGE, EncodedFileOutput::class);
        $outputs[] = $file;

        return (new RoomEgress)->setRoom(
            (new RoomCompositeEgressRequest)
                ->setRoomName($roomName)
                /*
                 * ⚠️ LEFT UNSET, THE RECORDING WASTES MOST OF ITS OWN FRAME.
                 *
                 * The default template starts on `grid` and switches itself to
                 * `speaker` the moment anyone shares a screen — which reserves a
                 * participant sidebar beside the shared content. With the camera
                 * off, that sidebar is empty: the first real recording (2026-08-18)
                 * put a shared screen in the left two-thirds of a 1280×720 frame,
                 * letterboxed, with black filling the rest. On a lesson whose whole
                 * value is readable text, that is most of the resolution spent on
                 * nothing.
                 *
                 * `single-speaker` renders the dominant track alone, full frame —
                 * which for a shared screen is the screen, edge to edge. It also
                 * keeps every OTHER participant's camera out of a file that is then
                 * published to everyone who booked the session: a grid would put a
                 * student's bedroom into a permanent lesson recording, which is a
                 * privacy decision nobody made on purpose.
                 */
                ->setLayout('single-speaker')
                ->setFileOutputs($outputs)
        );
    }

    /** Deterministic, so createRoom needs no stored state to be idempotent. */
    private function roomName(ClassSession $session): string
    {
        return 'session-'.$session->uuid;
    }

    /** Join window, the lesson itself, and the join window again. */
    private function roomLifetimeSeconds(ClassSession $session): int
    {
        return ($session->duration_minutes + (2 * $this->settings->joinWindowMinutes())) * 60;
    }

    /**
     * The same host, over the scheme the SERVER API speaks.
     *
     * ⚠️ ONE CONFIGURED URL SERVES TWO PROTOCOLS, AND HANDING THE RAW VALUE TO
     * THE SERVER CLIENTS BREAKS EVERY ROOM.
     *
     * `LIVEKIT_URL` is `wss://…` because that is what the BROWSER dials, and
     * `issueTicket` sends it on untouched. But `RoomServiceClient` and
     * `EgressServiceClient` speak Twirp over HTTP, and the transport refuses
     * anything else outright: `TwirpError: failed to send request: The scheme
     * 'wss' is not supported`. That surfaced as «تعذّر الدخول» on the room page,
     * with nothing in it naming a URL — the first real room ever opened against
     * a live LiveKit failed, and no test saw it because every test injects a
     * client and never reaches this line.
     *
     * Deriving it rather than adding a second env var: two URLs for one host is
     * two things to keep in step, and the day they disagree the tickets point
     * somewhere the server never provisioned.
     */
    private function apiUrl(): string
    {
        $url = (string) config('sessions.livekit.url');

        return str_starts_with($url, 'ws')
            ? 'http'.substr($url, 2)
            : $url;
    }

    /**
     * LiveKit's webhook: a JWT signed with our own API key and secret whose
     * `sha256` grant names the body. Only `participant_joined` of a STANDARD
     * participant in a `session-{uuid}` room comes back — the recorder joins as
     * `EGRESS` and is nobody's to evict.
     */
    public function participantJoined(string $body, ?string $signature): ?array
    {
        $key = (string) config('sessions.livekit.key');
        $secret = (string) config('sessions.livekit.secret');

        if ($key === '' || $secret === '') {
            throw UnsupportedCapability::for($this->identifier(), 'joinNotifications');
        }

        try {
            $event = (new WebhookReceiver($key, $secret))->receive($body, (string) $signature);
        } catch (Throwable) {
            // No message carried on: it is the caller's input, not ours.
            throw new InvalidBroadcastSignature;
        }

        $participant = $event->getParticipant();
        $room = $event->getRoom();
        $prefix = 'session-';

        if ($event->getEvent() !== 'participant_joined'
            || ! $participant instanceof ParticipantInfo
            || $participant->getKind() !== Kind::STANDARD
            || $room === null
            || ! str_starts_with($room->getName(), $prefix)) {
            return null;
        }

        return [
            'session_uuid' => substr($room->getName(), strlen($prefix)),
            'identity' => (string) $participant->getIdentity(),
        ];
    }

    private function rooms(): RoomServiceClient
    {
        // Built lazily so constructing the adapter — which the contract test and
        // the container both do — never reaches for a credential or a socket.
        return $this->rooms ??= new RoomServiceClient(
            $this->apiUrl(),
            (string) config('sessions.livekit.key'),
            (string) config('sessions.livekit.secret'),
        );
    }

    private function egress(): EgressServiceClient
    {
        return $this->egress ??= new EgressServiceClient(
            $this->apiUrl(),
            (string) config('sessions.livekit.key'),
            (string) config('sessions.livekit.secret'),
        );
    }
}
