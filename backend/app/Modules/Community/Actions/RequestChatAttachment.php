<?php

declare(strict_types=1);

namespace App\Modules\Community\Actions;

use App\Models\User;
use App\Modules\Community\Models\Conversation;
use App\Modules\Community\Support\CommunitySettings;
use App\Modules\Community\Support\ConversationSides;
use App\Modules\Community\Support\ProspectAllowance;
use App\Modules\Media\Data\UploadTicket;
use App\Modules\Media\Enums\MediaAssetStatus;
use App\Modules\Media\Enums\MediaKind;
use App\Modules\Media\Enums\MediaRole;
use App\Modules\Media\Models\MediaAsset;
use App\Modules\Media\Support\MediaLimits;
use App\Modules\Media\Support\MediaProviderResolver;
use App\Modules\Tenancy\Support\PlatformSettings;
use App\Shared\Actions\Action;
use App\Shared\Support\CountedNoun;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Gate;

/**
 * Somewhere to put a picture or a voice note before it becomes a message
 * (`FR-060`).
 *
 * ⚠️ A SIBLING OF `RequestUploadTicket`, NOT A CALL INTO IT. That Action takes a
 * `Lesson` and enforces three rules that belong to one: the item's type must
 * match the file's kind, a primary asset may not be replaced, and the ceilings
 * are the lesson ceilings. None of the three means anything for a chat, and
 * widening its signature to accept «a lesson or a conversation» would put a
 * `match` on the owner type in the middle of the one Action every lesson upload
 * on the platform goes through.
 *
 * What IS shared is the part worth sharing: `MediaProviderResolver::forKind()`
 * decides who takes the bytes, the asset row records who took them, and the
 * upload ticket is the provider's own. So a chat attachment inherits the
 * provider switch, the retention sweep and the deletion path with no second
 * pipeline behind it.
 *
 * ⚠️ AND THE ASSET IS OWNED BY THE CONVERSATION, NOT BY THE MESSAGE. The message
 * does not exist yet — it is composed after the upload finishes — so an asset
 * keyed to it could only be created by writing the message first, which would put
 * an empty bubble in the thread while the bytes were still moving. The
 * conversation is the durable owner; the message points AT the asset.
 *
 * ⚠️ AND THE GUARD IS `post`, NOT `view`. Uploading is writing: a reader whose
 * enrolment ended keeps the archive and must not be able to add to it, and a
 * banned sender must be refused here exactly as they are refused at the message —
 * otherwise the ban costs them their words and not their pictures.
 */
class RequestChatAttachment extends Action
{
    public function __construct(
        private readonly MediaProviderResolver $providers,
        private readonly ConversationSides $sides,
        private readonly ProspectAllowance $allowance,
    ) {}

    /** @return array{asset: MediaAsset, ticket: UploadTicket} */
    public function handle(
        User $sender,
        Conversation $conversation,
        string $kind,
        string $originalFilename,
        ?int $declaredSizeBytes = null,
        ?int $declaredDurationSeconds = null,
    ): array {
        if (Gate::forUser($sender)->denies('post', $conversation)) {
            throw new AuthorizationException('لا يمكنك الإرسال في هذه المحادثة.');
        }

        /*
        | ⛔ THE PROSPECT CAP GUARDS THE TICKET TOO (security review of #276). A
        | capped prospect is refused at the message, but a ticket reserves storage
        | at the provider — without this a stranger with no messages left could
        | still fill a teacher's bucket with uploads that can never be sent. A
        | display-grade read is enough here: the message that would carry the
        | file is counted again under the row lock.
        */
        if ($this->sides->speaksForStudent($sender, $conversation) && $this->allowance->remaining($conversation) === 0) {
            throw new DomainException(ProspectAllowance::refusal(CommunitySettings::prospectMessageCap()));
        }

        /*
        | ⚠️ TWO CHAT KINDS MAPPED ONTO THE PIPELINE'S OWN, RATHER THAN A NEW
        | `MediaKind`. `document` already accepts `image/png` and `image/jpeg`,
        | and `audio` is what a voice note is — adding an `Image` case would mean
        | a new arm in every exhaustive `match` in `Media` (limits, durations,
        | mime lists, rejection text, provider capabilities) to express something
        | the existing values already carry. The narrower CEILINGS are what the
        | chat actually needs, and those live below.
        */
        $mediaKind = match ($kind) {
            'image' => MediaKind::Document,
            'voice' => MediaKind::Audio,
            default => throw new DomainException('نوع المرفق غير مدعوم.'),
        };

        $this->assertWithinChatLimits($kind, $declaredSizeBytes, $declaredDurationSeconds);

        $this->assertRoomForUpload($sender, $conversation, $declaredSizeBytes);

        $provider = $this->providers->forKind($mediaKind);

        $asset = new MediaAsset([
            'workspace_id' => $conversation->workspace_id,
            'owner_type' => Conversation::class,
            'owner_id' => $conversation->getKey(),
            // ⚠️ THE CONVERSATION HAS TWO ENDS, SO THE OWNER DOES NOT SAY WHOSE
            // FILE THIS IS. `CompleteChatAttachment` asks this column, never «may
            // they post here», before it settles the upload.
            'uploaded_by_user_id' => $sender->getKey(),
            // Stamped from whoever actually took it, never from the config —
            // `MediaProviderResolver::for()` reads this column back later, and a
            // row recording the CONFIGURED provider is a lie the day a kind is
            // routed elsewhere.
            'provider' => $provider->identifier(),
            'kind' => $mediaKind,
            // Never `Primary`: that role means «the lesson's own file» and is what
            // `PublishReadiness` counts. A chat attachment is an attachment.
            'role' => MediaRole::Attachment,
            // A chat picture is displayed, not handed over as a file. Stated
            // explicitly because a model built with `new` carries no column
            // default and the cast would otherwise return null.
            'is_downloadable' => false,
            'status' => MediaAssetStatus::Pending,
            'original_filename' => $originalFilename,
            'size_bytes' => $declaredSizeBytes,
            'duration_seconds' => $declaredDurationSeconds,
        ]);

        $asset->save();

        return [
            'asset' => $asset,
            'ticket' => $provider->createUploadTicket($asset),
        ];
    }

    private function assertRoomForUpload(User $sender, Conversation $conversation, ?int $sizeBytes): void
    {
        $mine = fn () => MediaAsset::query()->withoutWorkspaceScope()
            ->where('owner_type', Conversation::class)
            ->where('uploaded_by_user_id', $sender->getKey())
            ->where('status', '!=', MediaAssetStatus::Failed)
            ->where('created_at', '>', now()->subDay());

        $ceiling = MediaLimits::maxChatAttachmentBytes();
        $today = (int) $mine()->selectRaw('SUM(COALESCE(size_bytes, ?)) as held', [$ceiling])->toBase()->value('held');

        if ($today + ($sizeBytes ?? $ceiling) > (int) PlatformSettings::get('media.max_chat_bytes_per_day')) {
            throw new DomainException('بلغت الحد اليومي لحجم المرفقات في المحادثات. يمكنك الإرسال مرة أخرى غداً.');
        }

        // A file asked for and not sent yet holds one of the messages still allowed.
        // One never uploaded is forgiven after an hour, when its link has expired.
        $remaining = $this->sides->speaksForStudent($sender, $conversation) ? $this->allowance->remaining($conversation) : null;
        $unsent = $remaining === null ? 0 : $mine()
            ->where('owner_id', $conversation->getKey())
            ->where(fn ($query) => $query
                ->where('status', '!=', MediaAssetStatus::Pending)
                ->orWhere('created_at', '>', now()->subHour()))
            ->whereNotExists(fn ($sent) => $sent->from('messages')->whereColumn('messages.media_asset_id', 'media_assets.id'))
            ->count();

        if ($remaining !== null && $unsent >= $remaining) {
            throw new DomainException('لديك مرفقات رفعتها ولم ترسلها. أرسل رسالتك نصاً، أو انتظر ردّ المدرّس.');
        }
    }

    /**
     * The declared numbers, checked before a byte moves.
     *
     * A claim the client can lie about — the real check happens on completion
     * against the file itself — but refusing an oversized upload up front saves a
     * student on a phone watching a transfer that was always going to fail.
     */
    private function assertWithinChatLimits(string $kind, ?int $sizeBytes, ?int $durationSeconds): void
    {
        $maxBytes = MediaLimits::maxChatAttachmentBytes();

        if ($sizeBytes !== null && $sizeBytes > $maxBytes) {
            throw new DomainException(sprintf(
                'حجم المرفق يتجاوز الحد المسموح في المحادثات (%s كحدّ أقصى).',
                MediaLimits::humanBytes($maxBytes),
            ));
        }

        if ($kind !== 'voice' || $durationSeconds === null) {
            return;
        }

        $maxSeconds = MediaLimits::maxVoiceNoteSeconds();

        if ($durationSeconds > $maxSeconds) {
            throw new DomainException(
                'مدة الرسالة الصوتية تتجاوز الحد المسموح ('
                .CountedNoun::of(intdiv($maxSeconds, 60), MediaLimits::MINUTES).' كحدّ أقصى).',
            );
        }
    }
}
