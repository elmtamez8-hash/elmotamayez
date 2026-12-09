<?php

declare(strict_types=1);

use App\Modules\Media\Actions\DeleteMediaAsset;
use App\Modules\Media\Enums\MediaAssetStatus;
use App\Modules\Media\Enums\MediaKind;
use App\Modules\Media\Models\MediaAsset;
use App\Modules\Tenancy\Support\PlatformSettings;
use App\Modules\Tenancy\Support\Roles;
use App\Modules\Whiteboard\Actions\CompleteBoardFile;
use App\Modules\Whiteboard\Jobs\PruneBoardFilesJob;
use App\Modules\Whiteboard\Models\Board;
use App\Modules\Whiteboard\Models\BoardPage;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\PermissionRegistrar;

/*
| Spec 039 · US3 — a board's pictures: reserved by the lock holder, settled on the
| bytes, and read back only when READY, an image, and this board's.
*/

beforeEach(function (): void {
    Storage::fake((string) config('media.disk'));

    [$this->workspace, $this->owner] = $this->createWorkspaceWithOwner();
    $this->setCurrentWorkspace($this->workspace, $this->owner);
    app(PermissionRegistrar::class)->setPermissionsTeamId($this->workspace->getKey());
    $this->teacher = $this->addWorkspaceMember($this->workspace, Roles::TEACHER);
    $this->setCurrentWorkspace($this->workspace, $this->owner);

    $this->board = Board::factory()->withPages(1)->create([
        'workspace_id' => $this->workspace->getKey(), 'owner_user_id' => $this->teacher->getKey(),
    ]);
    $this->tab = (string) Str::uuid();

    $this->setCurrentWorkspace($this->workspace, $this->teacher);
    app()->forgetScopedInstances();
    Sanctum::actingAs($this->teacher);
});

function wbPicture(Board $board, array $state = []): MediaAsset
{
    $path = 'media/'.Str::uuid().'.png';
    Storage::disk((string) config('media.disk'))->put($path, 'png-bytes');

    return MediaAsset::factory()->create([
        'workspace_id' => $board->workspace_id, 'owner_type' => Board::class, 'owner_id' => $board->getKey(),
        'kind' => MediaKind::Document, 'mime_type' => 'image/png', 'original_filename' => 'a.png',
        'provider_asset_id' => $path, ...$state,
    ]);
}

it('serves a ready picture of this board, private and never sniffed', function (): void {
    $file = wbPicture($this->board);

    $response = $this->get('/api/v1/boards/'.$this->board->uuid.'/files/'.$file->uuid)->assertOk();

    expect($response->headers->get('Content-Type'))->toBe('image/png')
        ->and($response->headers->get('X-Content-Type-Options'))->toBe('nosniff')
        ->and((string) $response->headers->get('Cache-Control'))->toContain('private')
        ->and((string) $response->headers->get('Cache-Control'))->toContain('max-age=86400');
});

it('answers 404 for another board\'s picture, an upload still pending, and a type the board never takes', function (): void {
    $other = Board::factory()->withPages(1)->create([
        'workspace_id' => $this->workspace->getKey(), 'owner_user_id' => $this->teacher->getKey(),
    ]);
    $files = [
        wbPicture($other),
        wbPicture($this->board, ['status' => MediaAssetStatus::Pending, 'ready_at' => null]),
        wbPicture($this->board, ['mime_type' => 'application/zip']),
    ];

    foreach ($files as $file) {
        $this->getJson('/api/v1/boards/'.$this->board->uuid.'/files/'.$file->uuid)->assertNotFound();
    }
    $this->postJson('/api/v1/boards/'.$this->board->uuid.'/files/'.$files[0]->uuid.'/complete')->assertNotFound();
});

it('reserves an upload for the lock holder only', function (): void {
    $url = '/api/v1/boards/'.$this->board->uuid.'/files';
    $body = ['tab' => $this->tab, 'filename' => 'photo.png', 'size' => 2048];

    $this->postJson($url, $body)->assertStatus(409)->assertJsonPath('code', 'lock_lost');

    $this->postJson('/api/v1/boards/'.$this->board->uuid.'/lock', ['tab' => $this->tab])->assertOk();
    $reserved = $this->postJson($url, $body)->assertCreated();

    expect(MediaAsset::query()->withoutWorkspaceScope()->where('uuid', $reserved->json('file.uuid'))->first())
        ->owner_type->toBe(Board::class)
        ->owner_id->toBe($this->board->getKey())
        ->status->toBe(MediaAssetStatus::Pending);
});

/** Reserve a file through the API and put real bytes where the ticket points. */
function wbUploadBytes(string $tab, string $filename, string $bytes): MediaAsset
{
    test()->postJson('/api/v1/boards/'.test()->board->uuid.'/lock', ['tab' => $tab])->assertOk();
    $uuid = test()->postJson('/api/v1/boards/'.test()->board->uuid.'/files', [
        'tab' => $tab, 'filename' => $filename, 'size' => strlen($bytes),
    ])->assertCreated()->json('file.uuid');

    $asset = MediaAsset::query()->withoutWorkspaceScope()->where('uuid', $uuid)->firstOrFail();
    $path = $asset->provider_asset_id ?? 'media/'.$asset->uuid;
    $asset->forceFill(['provider_asset_id' => $path])->save();
    Storage::disk((string) config('media.disk'))->put($path, $bytes);

    return $asset;
}

const WB_PDF_BYTES = '%PDF-1.4
1 0 obj
<< /Type /Catalog /Pages 2 0 R >>
endobj
2 0 obj
<< /Type /Pages /Kids [3 0 R] /Count 1 >>
endobj
3 0 obj
<< /Type /Page /Parent 2 0 R /MediaBox [0 0 200 200] >>
endobj
trailer
<< /Root 1 0 R >>
%%EOF
';

it('completes a PDF upload and serves it to the editor', function (): void {
    $asset = wbUploadBytes($this->tab, 'lesson.pdf', WB_PDF_BYTES);

    $this->postJson('/api/v1/boards/'.$this->board->uuid.'/files/'.$asset->uuid.'/complete')
        ->assertOk()->assertJsonPath('status', 'ready');

    $response = $this->get('/api/v1/boards/'.$this->board->uuid.'/files/'.$asset->uuid)->assertOk();
    expect($response->headers->get('Content-Type'))->toBe('application/pdf')
        ->and($response->headers->get('X-Content-Type-Options'))->toBe('nosniff')
        ->and((string) $response->headers->get('Content-Security-Policy'))->toContain('sandbox');
});

it('refuses a PDF past 20 MB on the bytes that arrived, and keeps none of them', function (): void {
    $bytes = WB_PDF_BYTES.str_repeat(' ', CompleteBoardFile::PDF_MAX_BYTES);
    $asset = wbUploadBytes($this->tab, 'big.pdf', $bytes);

    $this->postJson('/api/v1/boards/'.$this->board->uuid.'/files/'.$asset->uuid.'/complete')
        ->assertOk()->assertJsonPath('status', 'failed');

    expect(Storage::disk((string) config('media.disk'))->exists((string) $asset->fresh()?->provider_asset_id))->toBeFalse();
    $this->get('/api/v1/boards/'.$this->board->uuid.'/files/'.$asset->uuid)->assertNotFound();
});

it('refuses a PDF as a picture in the scene', function (): void {
    $asset = wbUploadBytes($this->tab, 'lesson.pdf', WB_PDF_BYTES);
    $this->postJson('/api/v1/boards/'.$this->board->uuid.'/files/'.$asset->uuid.'/complete')->assertOk();

    $page = $this->board->pages()->firstOrFail();
    $scene = (string) json_encode([
        'v' => 1, 'appState' => [], 'fileIds' => [(string) $asset->uuid],
        'elements' => [['id' => 'i', 'type' => 'image', 'fileId' => (string) $asset->uuid]],
    ]);

    $this->putJson('/api/v1/boards/'.$this->board->uuid.'/pages/'.$page->uuid.'/scene', [
        'tab' => $this->tab, 'version' => $page->version, 'client_rev' => 1, 'scene' => $scene,
    ])->assertStatus(422)->assertJsonPath('code', 'unknown_file');
});

it('never serves the PDF to a student', function (): void {
    $asset = wbPicture($this->board, ['mime_type' => 'application/pdf']);

    $student = $this->addWorkspaceMember($this->workspace, Roles::STUDENT);
    $this->setCurrentWorkspace($this->workspace, $student);
    app()->forgetScopedInstances();
    Sanctum::actingAs($student);

    expect($this->getJson('/api/v1/boards/'.$this->board->uuid.'/files/'.$asset->uuid)->status())->toBeIn([403, 404]);
});

it('refuses an upload past the board\'s file allowance, by the size declared and by the bytes that arrived', function (): void {
    PlatformSettings::set('whiteboard.max_board_file_bytes', 1000);
    wbPicture($this->board, ['size_bytes' => 900]);
    wbPicture($this->board, ['size_bytes' => 5000, 'status' => MediaAssetStatus::Failed]); // a failed one takes nothing

    $this->postJson('/api/v1/boards/'.$this->board->uuid.'/lock', ['tab' => $this->tab])->assertOk();
    $this->postJson('/api/v1/boards/'.$this->board->uuid.'/files', ['tab' => $this->tab, 'filename' => 'b.pdf', 'size' => 200])
        ->assertStatus(409)->assertJsonPath('code', 'board_files_full');

    // Room when asked, none when the bytes arrive (the allowance moved, as a size declared too small
    // would): refused on the bytes, and none of them kept.
    PlatformSettings::set('whiteboard.max_board_file_bytes', 1200);
    $asset = wbUploadBytes($this->tab, 'c.pdf', WB_PDF_BYTES);
    PlatformSettings::set('whiteboard.max_board_file_bytes', 1000);
    $this->postJson('/api/v1/boards/'.$this->board->uuid.'/files/'.$asset->uuid.'/complete')
        ->assertOk()->assertJsonPath('status', 'failed');
    expect(Storage::disk((string) config('media.disk'))->exists((string) $asset->provider_asset_id))->toBeFalse();
});

it('sweeps a board\'s files no page names once the board has been idle, and nothing else', function (): void {
    $old = now()->subDays(PruneBoardFilesJob::IDLE_DAYS + 1);
    $page = BoardPage::query()->withoutWorkspaceScope()->where('board_id', $this->board->id)->firstOrFail();

    $named = wbPicture($this->board, ['created_at' => $old]);
    $background = wbPicture($this->board, ['created_at' => $old]);
    $unused = wbPicture($this->board, ['created_at' => $old]);
    $fresh = wbPicture($this->board); // uploaded just now, not placed yet
    $stuck = wbPicture($this->board, ['created_at' => now()->subDays(2), 'status' => MediaAssetStatus::Pending, 'ready_at' => null]);
    DB::table('board_pages')->where('id', $page->id)->update([
        'scene' => json_encode(['v' => 1, 'elements' => [], 'appState' => [], 'fileIds' => [(string) $named->uuid]]),
        'background_asset_id' => $background->id,
    ]);

    $busy = Board::factory()->withPages(1)->create(['workspace_id' => $this->workspace->getKey(), 'owner_user_id' => $this->teacher->getKey()]);
    $busyUnused = wbPicture($busy, ['created_at' => $old]);

    DB::table('boards')->where('id', $this->board->id)->update(['updated_at' => $old]);
    DB::table('boards')->where('id', $busy->id)->update(['updated_at' => now()]);

    (new PruneBoardFilesJob)->handle(app(DeleteMediaAsset::class));

    $left = MediaAsset::query()->withoutWorkspaceScope()->pluck('id')->all();
    expect($left)->toContain($named->id, $background->id, $fresh->id, $busyUnused->id)
        ->not->toContain($unused->id)
        ->not->toContain($stuck->id);
});
