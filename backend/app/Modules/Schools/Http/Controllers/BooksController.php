<?php

declare(strict_types=1);

namespace App\Modules\Schools\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Schools\Actions\ReportBrokenLink;
use App\Modules\Schools\Http\Requests\ChildShelfRequest;
use App\Modules\Schools\Http\Resources\ShelfResource;
use App\Modules\Schools\Models\SchoolBook;
use App\Modules\Schools\Models\SchoolLink;
use App\Modules\Schools\Support\BookShelf;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * «كتبي» (spec 041 · US2): the shelf, a book's bytes, and a broken-link report.
 *
 * ⚠️ EVERY REFUSAL ON THE TWO DOORS IS ONE 404 (research A11), the
 * `BoardFileController` shape: missing, not yours, hidden — the same answer, so
 * the door never confirms which uuids are books or links. That is why the uuid
 * arrives as a STRING and is looked up here: route-model binding answers its own
 * 404 with a message naming the model, a second shape beside `abort(404)`.
 */
class BooksController extends Controller
{
    public function index(Request $request, BookShelf $shelf): JsonResponse
    {
        // 200 with an empty shelf for anybody it is not offered to — never 403:
        // the dashboard card reads this, and a refusal would read as a fault.
        // ⚠️ `data` WRAPPED BY HAND: resources are unwrapped app-wide, and the
        // contract (and every reader in `frontend/src`) reads `data`.
        return response()->json([
            'data' => (new ShelfResource($shelf->forStudent($this->currentUser($request))))->resolve($request),
        ]);
    }

    /**
     * One child's shelf, for their guardian (US6 · T060) — the same payload the
     * child reads at `/books`. Every refusal is `BookShelf::forChild()`'s one 404.
     */
    public function child(ChildShelfRequest $request, BookShelf $shelf): JsonResponse
    {
        return response()->json([
            'data' => (new ShelfResource($shelf->forChild($this->currentUser($request), $request->studentUuid())))->resolve($request),
        ]);
    }

    /**
     * The PDF's bytes, for PDF.js (research A1).
     *
     * ⚠️ `response()->file()`, A `BinaryFileResponse`, AND NEVER
     * `Storage::response()`. The binary response answers `Range` with 206, so
     * PdfBookViewer (`{url, httpHeaders}`) draws page one before a 50 MB book
     * has arrived; a `StreamedResponse` ignores `Range` and sends all of it.
     *
     * ⚠️ NO `Content-Security-Policy: sandbox` (A1): PDF.js reads these bytes
     * with `fetch`, and nothing renders them as a document of this origin.
     */
    public function file(Request $request, string $book): BinaryFileResponse
    {
        $user = $this->currentUser($request);
        $record = SchoolBook::query()->where('uuid', $book)->first();

        abort_if($record === null || Gate::forUser($user)->denies('view', $record), 404);

        $disk = Storage::disk('local');
        abort_unless($disk->exists($record->file_path), 404);

        $response = response()->file($disk->path($record->file_path), [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.$record->uuid.'.pdf"',
            'X-Content-Type-Options' => 'nosniff',
        ]);

        // A `BinaryFileResponse` is built PUBLIC; a book is one reader's, and a
        // replaced file must not be served from a shared cache under its old name.
        $response->setPrivate();
        $response->headers->addCacheControlDirective('no-cache');
        // The file name changes with every replacement (`school-books/{ulid}.pdf`).
        $response->setEtag(pathinfo($record->file_path, PATHINFO_FILENAME));

        return $response;
    }

    public function report(Request $request, string $link, ReportBrokenLink $action): JsonResponse
    {
        $record = SchoolLink::query()->where('uuid', $link)->first();
        $opened = $action->handle($this->currentUser($request), $record);

        return response()->json(['reported' => true], $opened ? 201 : 200);
    }
}
