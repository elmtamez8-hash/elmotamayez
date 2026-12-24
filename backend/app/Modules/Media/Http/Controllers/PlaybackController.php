<?php

declare(strict_types=1);

namespace App\Modules\Media\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Courses\Models\Lesson;
use App\Modules\Identity\Models\AuthSession;
use App\Modules\Learning\Models\LessonProgress;
use App\Modules\Media\Actions\IssuePlaybackGrant;
use App\Modules\Media\Actions\RecordPlayedRanges;
use App\Modules\Media\Actions\RenewPlaybackGrant;
use App\Modules\Media\Data\PlaybackContext;
use App\Modules\Media\Enums\MediaKind;
use App\Modules\Media\Events\AssetDownloaded;
use App\Modules\Media\Exceptions\AccessWithheldException;
use App\Modules\Media\Http\Resources\PlaybackGrantResource;
use App\Modules\Media\Models\MediaAsset;
use App\Modules\Media\Models\PlaybackGrant;
use App\Modules\Media\Providers\LocalMediaProvider;
use App\Modules\Media\Support\MediaProviderResolver;
use App\Modules\Media\Support\PlaybackGuard;
use App\Shared\Scopes\WorkspaceScope;
use DomainException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class PlaybackController extends Controller
{
    /**
     * A grant for one named file on the item — an attachment, or its own file.
     *
     * Same entitlement, same expiry, same guard on every range request. The only
     * difference from `issue()` is which asset it points at, which is why they
     * share everything below the first line.
     */
    public function issueForAsset(
        Request $request,
        string $lesson,
        string $asset,
        IssuePlaybackGrant $action,
    ): JsonResponse {
        $model = MediaAsset::query()->withoutWorkspaceScope()->where('uuid', $asset)->first();

        abort_if($model === null, 404);

        return $this->issue($request, $lesson, $action, $model);
    }

    public function issue(
        Request $request,
        string $lesson,
        IssuePlaybackGrant $action,
        ?MediaAsset $asset = null,
    ): JsonResponse {
        $user = $this->currentUser($request);

        $model = Lesson::query()->withoutWorkspaceScope()->where('uuid', $lesson)->first();

        // 404 rather than 403 for a lesson the viewer may not see at all: that a
        // particular lesson exists is itself information.
        abort_if($model === null, 404);

        $session = $this->currentSession($request);
        abort_if($session === null, 401);

        try {
            $grant = $action->handle(
                $model,
                $user,
                $session,
                $request->ip() === null ? null : hash('sha256', $request->ip()),
                $asset,
            );
        } catch (DomainException $e) {
            // Entitled, but the video is not ready. Distinct from a refusal so
            // the screen can say "قيد التجهيز" instead of showing an error.
            return response()->json([
                'message' => 'الفيديو قيد التجهيز، حاول بعد قليل.',
                // `code` for the client to branch on, `status` for the screen to
                // say which stage. A client that matched on the message text
                // would break the day the wording improved.
                'code' => 'asset_not_ready',
                'status' => $e->getMessage(),
            ], 409);
        } catch (AccessWithheldException $e) {
            // BEFORE the generic RuntimeException below, which it extends —
            // Laravel walks catch blocks in order and the wider one would flatten
            // this into the sentence written for a stranger.
            //
            // 402 rather than 403: the viewer is entitled and their sessions are
            // open; what is missing is a payment. A distinct status lets the
            // player branch without matching on message text, and `code` lets it
            // branch without hardcoding the status either.
            return response()->json([
                'message' => $e->getMessage(),
                'code' => 'access_withheld',
                'credits_needed' => $e->creditsNeeded,
                // The way out travels with the refusal, so the screen does not
                // have to know which course the file belonged to.
                'course' => $e->courseUuid,
            ], 402);
        } catch (QueryException $e) {
            // It extends RuntimeException, and its message is the SQL and the host.
            throw $e;
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 403);
        }

        // Merged by hand rather than with `->additional()`: additional data is
        // attached by the resource's *response*, and `->resolve()` drops it, so
        // the resume position never reached the player and FR-036 was dead on
        // arrival. Going through the response instead would answer 201 here,
        // because the grant was just created.
        return response()->json([
            ...PlaybackGrantResource::make($grant)->resolve(),
            'resume_at_seconds' => $this->resumePosition($user->getKey(), (int) $model->getKey()),
            // Spec 042 — what a student who missed the session still has to watch.
            'make_up' => app(RecordPlayedRanges::class)->handle($grant),
        ]);
    }

    /**
     * Serve the bytes, or send the browser to the provider.
     *
     * Deliberately unauthenticated: a <video> element cannot attach a bearer
     * token. The guard is the grant row, re-checked here on every range request —
     * which is what stops playback mid-file when the session is ended elsewhere
     * or the watermark stops renewing.
     */
    public function stream(Request $request, string $grant, MediaProviderResolver $providers): Response|StreamedResponse
    {
        $model = PlaybackGuard::resolve($grant);

        // One refusal for every failure mode, revealing nothing about the asset,
        // its filename or where it is stored.
        abort_if($model === null, 403, 'لا تملك صلاحية لهذا الإجراء.');

        $model->forceFill(['last_seen_at' => now()])->saveQuietly();

        // The asset's own provider, never the configured one: a recording made
        // before the switch lives where it was put, and asking today's provider
        // for it answers 404 on a lesson that is perfectly intact.
        $provider = $providers->for($model->asset);

        $manifest = $provider->manifest(new PlaybackContext(
            asset: $model->asset,
            grant: $model,
            viewerIpHash: $request->ip() === null ? null : hash('sha256', $request->ip()),
        ));

        if ($manifest->isRedirect) {
            // A commercial provider signs its own URL and the browser pulls
            // segments straight from the CDN — no video passes through PHP, and
            // no provider identifier appears in any JSON we emit.
            $this->announceDownload($request, $model);

            return redirect()->away($manifest->url, 302);
        }

        // Only the local provider serves bytes itself, and only it knows where
        // they are — hence the concrete type here rather than the interface.
        abort_unless($provider instanceof LocalMediaProvider, 500);

        $path = $model->asset->provider_asset_id;
        abort_if($path === null, 404);

        $disk = $provider->disk();
        abort_unless($disk->exists($path), 404);

        $this->announceDownload($request, $model);

        // Range support is not a detail: it is what makes each further chunk a
        // fresh trip through the guard above.
        //
        // The disposition is decided HERE, from the stored switch — not by a
        // button the frontend chooses to render. Hiding a download control is
        // not preventing a download; a viewer who knows the URL asks for the
        // bytes directly, and the only place that can refuse is the place that
        // serves them. `attachment` also carries the original filename, so a
        // downloadable worksheet arrives named as the teacher named it rather
        // than as a uuid.
        $asset = $model->asset;

        return $disk->response(
            $path,
            $asset->is_downloadable ? $asset->original_filename : null,
            [
                'Accept-Ranges' => 'bytes',
                'Cache-Control' => 'no-store, private',
                'Content-Type' => $asset->mime_type ?? 'video/mp4',
            ],
            $asset->is_downloadable ? 'attachment' : 'inline',
        );
    }

    /**
     * Extend the grant, save the position, and surface a dead session.
     *
     * Called by the watermark component once a minute. Three jobs on one call
     * because it already happens at that cadence, and a second endpoint on the
     * same clock would double the traffic for nothing.
     */
    public function renew(Request $request, string $grant, RenewPlaybackGrant $action, RecordPlayedRanges $played): JsonResponse
    {
        $model = PlaybackGuard::resolve($grant);

        abort_if($model === null, 403, 'انتهت صلاحية التشغيل.');
        abort_if($model->user_id !== $this->currentUser($request)->getKey(), 403);

        $position = $request->integer('position_seconds');

        try {
            $model = $action->handle($model, $position > 0 ? $position : null);
        } catch (DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 403);
        }

        return response()->json([
            'expires_at' => $model->expires_at->toIso8601String(),
            'manifest_url' => url("/api/v1/playback/{$model->uuid}/stream"),
            // Unvalidated on purpose: a malformed report is ignored, never a
            // refused renewal — the renewal is what keeps the video playing.
            'make_up' => $played->handle($model, $request->input('played') ?? []),
        ]);
    }

    /**
     * Spec 042 — `?download=1` is added by the button a person presses, so the
     * viewer's own frame opening the file is not a download. The teacher's switch
     * still decides: a view-only file announces nothing whatever the address says.
     */
    private function announceDownload(Request $request, PlaybackGrant $grant): void
    {
        $asset = $grant->asset;

        if (! $request->boolean('download') || ! $asset->is_downloadable || $asset->kind !== MediaKind::Document) {
            return;
        }

        try {
            AssetDownloaded::dispatch((int) $asset->getKey(), (int) $grant->user_id, now());
        } catch (Throwable $e) {
            // The file is theirs whether or not the register hears about it.
            report($e);
        }
    }

    private function currentSession(Request $request): ?AuthSession
    {
        $tokenId = $this->currentTokenId($request);

        if ($tokenId === null) {
            return null;
        }

        return AuthSession::query()->active()->where('token_id', $tokenId)->first();
    }

    private function resumePosition(int $userId, int $lessonId): int
    {
        $progress = LessonProgress::withoutWorkspaceScope()
            ->where('lesson_id', $lessonId)
            ->whereHas('enrollment', fn (Builder $query) => $query
                ->withoutGlobalScope(WorkspaceScope::class)
                ->where('student_user_id', $userId))
            ->first();

        return (int) ($progress->last_position_seconds ?? 0);
    }
}
