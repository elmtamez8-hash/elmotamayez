<?php

declare(strict_types=1);

use App\Modules\Community\Actions\RequestChatAttachment;
use App\Modules\Community\Models\Conversation;
use App\Modules\Courses\Models\Lesson;
use App\Modules\Media\Enums\MediaAssetStatus;
use App\Modules\Media\Enums\MediaKind;
use App\Modules\Media\Jobs\PruneUnusedUploadsJob;
use App\Modules\Media\Models\MediaAsset;
use App\Modules\Media\Support\MediaProviderResolver;
use App\Modules\Media\Support\StorageAllowance;
use App\Modules\Store\Models\StoreItem;
use App\Modules\Whiteboard\Actions\DuplicateBoard;
use App\Modules\Whiteboard\Enums\BoardPendingOperation;
use App\Modules\Whiteboard\Models\Board;
use App\Modules\Whiteboard\Support\BoardAllowance;
use App\Modules\Whiteboard\Support\WhiteboardRefusal;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\Support\WithWorkspace;

/*
| Files kept on our own disk are bounded: per workspace for what a teacher keeps,
| per day for what is sent in a chat.
*/

uses(WithWorkspace::class);

beforeEach(function (): void {
    Storage::fake((string) config('media.disk'));
    [$this->workspace, $this->owner] = $this->createWorkspaceWithOwner();
    $this->setCurrentWorkspace($this->workspace, $this->owner);
});

/** @param array<string, mixed> $state */
function storedFile(object $test, array $state = []): MediaAsset
{
    return MediaAsset::factory()->create([
        'workspace_id' => $test->workspace->getKey(),
        'owner_type' => Lesson::class,
        'owner_id' => 1,
        'provider' => 'local',
        'kind' => MediaKind::Document,
        'status' => MediaAssetStatus::Ready,
        'size_bytes' => 100,
        ...$state,
    ]);
}

it('counts what sits on our disk, and neither a failed file, a dead ticket nor a chat picture', function (): void {
    storedFile($this);
    storedFile($this, ['owner_type' => StoreItem::class]);
    storedFile($this, ['owner_type' => Board::class, 'status' => MediaAssetStatus::Pending]);

    storedFile($this, ['status' => MediaAssetStatus::Failed]);
    storedFile($this, ['status' => MediaAssetStatus::Pending, 'created_at' => now()->subDays(2)]);
    storedFile($this, ['owner_type' => Conversation::class]);
    storedFile($this, ['kind' => MediaKind::Video]);

    expect(StorageAllowance::heldBytes($this->workspace->getKey()))->toBe(300);
});

it('gives a workspace with no approved teacher a tenth, and refuses the file that passes it', function (): void {
    config(['media.max_workspace_bytes' => 2000]);
    storedFile($this);

    expect(StorageAllowance::hasRoomFor($this->workspace->getKey(), 100))->toBeTrue()
        ->and(fn () => StorageAllowance::assertRoomFor($this->workspace->getKey(), 101))->toThrow(DomainException::class);
});

it('refuses an upload larger than the size its ticket was asked for', function (): void {
    $asset = storedFile($this, ['status' => MediaAssetStatus::Pending, 'size_bytes' => 10]);
    $url = app(MediaProviderResolver::class)->for($asset)->createUploadTicket($asset)->url;

    $this->call('PUT', $url, [], [], [], [], str_repeat('x', 11))->assertStatus(413);
    $this->call('PUT', $url, [], [], [], [], str_repeat('x', 10))->assertOk();
});

it('bounds boards per workspace, and copies running at once', function (): void {
    Queue::fake();
    config(['whiteboard.max_boards_per_workspace' => 40]);
    $boards = Board::factory()->count(3)->withPages(1)->create([
        'workspace_id' => $this->workspace->getKey(), 'owner_user_id' => $this->owner->getKey(),
    ]);
    BoardAllowance::assertRoomForBoard($this->workspace->getKey());

    $boards->take(2)->each(fn (Board $b) => $b->forceFill(['pending_operation' => BoardPendingOperation::Building])->save());
    expect(fn () => app(DuplicateBoard::class)->handle($boards[2], $this->owner))
        ->toThrow(fn (WhiteboardRefusal $e) => expect($e->reason)->toBe('copies_busy'));

    $boards->take(2)->each(fn (Board $b) => $b->forceFill(['pending_operation' => null])->save());
    app(DuplicateBoard::class)->handle($boards[2], $this->owner);

    expect(fn () => app(DuplicateBoard::class)->handle($boards[1], $this->owner))
        ->toThrow(fn (WhiteboardRefusal $e) => expect($e->reason)->toBe('boards_full'));
});

it('refuses pages past the bytes a workspace may hold in boards', function (): void {
    config(['whiteboard.max_workspace_board_bytes' => 1000]);

    BoardAllowance::assertRoomForPages($this->workspace->getKey(), 100);
    expect(fn () => BoardAllowance::assertRoomForPages($this->workspace->getKey(), 101))->toThrow(WhiteboardRefusal::class);
});

it('stops a person who reached the day\'s chat uploads, until the next day', function (): void {
    config(['media.max_chat_bytes_per_day' => 1000]);
    $chat = Conversation::factory()->create(['workspace_id' => $this->workspace->getKey()]);
    Gate::before(fn () => true);
    $ask = fn () => app(RequestChatAttachment::class)->handle($this->owner, $chat, 'image', 'a.png', 600);

    $ask();
    expect($ask)->toThrow(DomainException::class);

    $this->travel(25)->hours();
    $ask();
    expect(MediaAsset::query()->where('owner_type', Conversation::class)->count())->toBe(2);
});

it('sweeps what nothing uses — a chat file after a day, a product file thirty days after it was replaced', function (): void {
    $this->travelTo('2027-03-10 12:00:00');
    $old = ['created_at' => now()->subDays(2), 'updated_at' => now()->subDays(2)];
    $month = ['created_at' => now()->subDays(40), 'updated_at' => now()->subDays(31)];
    $justReplaced = storedFile($this, ['owner_type' => StoreItem::class, ...$month, 'updated_at' => now()->subDays(29)]);
    $unsent = storedFile($this, ['owner_type' => Conversation::class, ...$old]);
    $replaced = storedFile($this, ['owner_type' => StoreItem::class, ...$month]);
    $sold = storedFile($this, ['owner_type' => StoreItem::class, ...$month]);
    StoreItem::factory()->create(['workspace_id' => $this->workspace->getKey(), 'media_asset_id' => $sold->getKey()]);
    $draft = storedFile($this, ['owner_type' => Conversation::class]);
    $lesson = storedFile($this, $old);
    $before = storedFile($this, ['owner_type' => Conversation::class, 'created_at' => '2026-12-01 00:00:00', 'updated_at' => '2026-12-01 00:00:00']);

    app()->call([new PruneUnusedUploadsJob, 'handle']);

    expect(MediaAsset::query()->pluck('id')->sort()->values()->all())
        ->toBe([$justReplaced->id, $sold->id, $draft->id, $lesson->id, $before->id])
        ->not->toContain($unsent->id, $replaced->id);
});
