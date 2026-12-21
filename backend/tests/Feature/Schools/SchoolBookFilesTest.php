<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Marketplace\Models\Subject;
use App\Modules\Schools\Actions\DeleteSchoolBook;
use App\Modules\Schools\Actions\ReplaceSchoolBookFile;
use App\Modules\Schools\Actions\StoreSchoolBook;
use App\Modules\Schools\Actions\UpdateSchoolBook;
use App\Modules\Schools\Jobs\PruneOrphanSchoolBookFiles;
use App\Modules\Schools\Models\School;
use App\Modules\Schools\Models\SchoolBook;
use App\Modules\Schools\Support\SchoolBookFiles;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;

/*
| Spec 041 · US5 · T057 — a school book's file lifecycle (FR-015أ · SC-007 ·
| research A2).
|
| The invariant under every test: the files in `school-books/` are EXACTLY the
| `file_path`s of the rows — no file without a row, no row without a file.
|
| ⚠️ THE UPLOAD IS A REAL `TemporaryUploadedFile` on the faked `local` disk —
| bytes put at `livewire-tmp/{name}`, exactly where Livewire leaves a panel
| upload — so the Actions read it the way they will in production. An oversize
| file is named `…-size=N.pdf`, which `TemporaryUploadedFile::getSize()` answers
| from under tests instead of writing 50 MB to disk.
*/

beforeEach(function (): void {
    Storage::fake('local');
    $this->seed(RolesAndPermissionsSeeder::class);

    $this->admin = User::factory()->create(['is_super_admin' => true]);
    // `year-10` is a secondary year: the school must serve that stage.
    $this->school = School::factory()->withStages('secondary')->create();
    $this->yearId = (int) DB::table('school_years')->where('slug', 'year-10')->value('id');
});

const BOOK_PDF_BYTES = "%PDF-1.4\n1 0 obj << /Type /Catalog >> endobj\ntrailer << >>\n%%EOF\n";

/** A panel upload waiting in `livewire-tmp/`. */
function bookUpload(string $bytes = BOOK_PDF_BYTES, ?string $name = null): TemporaryUploadedFile
{
    $name ??= Str::lower(Str::random(16)).'.pdf';
    Storage::disk('local')->put('livewire-tmp/'.$name, $bytes);

    return new TemporaryUploadedFile($name, 'local');
}

/** @return array<string, mixed> */
function bookFields(int $yearId, array $overrides = []): array
{
    // The subject is required (owner decision 2026-12-16); one subject serves every book here.
    $subjectId = Subject::query()->value('id') ?? Subject::factory()->create()->getKey();

    return ['title' => 'مراجعة الفيزياء', 'school_year_id' => $yearId, 'subject_id' => $subjectId, ...$overrides];
}

/** @return list<string> sorted */
function bookFilesOnDisk(): array
{
    $files = Storage::disk('local')->files(SchoolBookFiles::DIRECTORY);
    sort($files);

    return $files;
}

/** @return list<string> sorted */
function bookPathsInRows(): array
{
    $paths = SchoolBook::query()->pluck('file_path')->map(fn (mixed $path): string => (string) $path)->all();
    sort($paths);

    return $paths;
}

function storeBook(User $admin, School $school, int $yearId, ?TemporaryUploadedFile $pdf = null): SchoolBook
{
    return app(StoreSchoolBook::class)->handle($admin, $school, bookFields($yearId), $pdf ?? bookUpload());
}

// ─── Store ──────────────────────────────────────────────────────────────────

it('stores a fresh copy on the private disk and one row naming it', function (): void {
    $upload = bookUpload();
    $book = storeBook($this->admin, $this->school, $this->yearId, $upload);

    expect($book->file_path)->toMatch('#^school-books/[0-9a-z]{26}\.pdf$#')
        ->and(Storage::disk('local')->get($book->file_path))->toBe(BOOK_PDF_BYTES)
        ->and($book->size_bytes)->toBe(strlen(BOOK_PDF_BYTES))
        ->and($book->school_id)->toBe((int) $this->school->getKey())
        ->and(bookFilesOnDisk())->toBe(bookPathsInRows())
        // The spent upload is not left in `livewire-tmp/`.
        ->and($upload->exists())->toBeFalse();
});

it('accepts the array state Filament hands over for a single file', function (): void {
    $book = app(StoreSchoolBook::class)->handle(
        $this->admin,
        $this->school,
        bookFields($this->yearId),
        ['0b8e-uuid' => bookUpload()],
    );

    expect(bookFilesOnDisk())->toBe([$book->file_path]);
});

it('refuses bytes that are not a PDF, a file over 50 MB, and a path string — writing nothing', function (mixed $pdf): void {
    $pdf = $pdf instanceof Closure ? $pdf() : $pdf;

    expect(fn () => app(StoreSchoolBook::class)->handle($this->admin, $this->school, bookFields($this->yearId), $pdf))
        ->toThrow(DomainException::class);

    expect(bookFilesOnDisk())->toBe([])
        ->and(SchoolBook::query()->count())->toBe(0);
})->with([
    'an image named .pdf' => fn () => fn () => bookUpload("\x89PNG\r\n\x1a\n not a pdf"),
    'empty bytes' => fn () => fn () => bookUpload(''),
    'over 50 MB' => fn () => fn () => bookUpload(BOOK_PDF_BYTES, 'big-size='.(SchoolBookFiles::MAX_BYTES + 1).'.pdf'),
    'a path string' => fn () => 'school-books/somebody-elses.pdf',
    'nothing' => fn () => null,
]);

it('refuses a year the school does not teach, before any file is written', function (): void {
    $preparatoryYear = (int) DB::table('school_years')
        ->join('grade_levels', 'grade_levels.id', '=', 'school_years.grade_level_id')
        ->where('grade_levels.slug', 'preparatory')
        ->value('school_years.id');

    expect(fn () => storeBook($this->admin, $this->school, $preparatoryYear))->toThrow(DomainException::class);

    expect(bookFilesOnDisk())->toBe([]);
});

it('refuses a book with no subject, on upload and on edit (owner decision 2026-12-16)', function (): void {
    expect(fn () => app(StoreSchoolBook::class)->handle($this->admin, $this->school, bookFields($this->yearId, ['subject_id' => null]), bookUpload()))
        ->toThrow(DomainException::class, 'اختر مادة الكتاب.');
    expect(bookFilesOnDisk())->toBe([]);

    $book = storeBook($this->admin, $this->school, $this->yearId);
    expect(fn () => app(UpdateSchoolBook::class)->handle($this->admin, $book, bookFields($this->yearId, ['subject_id' => null])))
        ->toThrow(DomainException::class, 'اختر مادة الكتاب.');
    expect($book->refresh()->subject_id)->not->toBeNull();
});

// ─── Replace ────────────────────────────────────────────────────────────────

it('replaces the file: the new bytes are served, the old file is gone, files equal rows', function (): void {
    $book = storeBook($this->admin, $this->school, $this->yearId);
    $old = $book->file_path;
    $newBytes = BOOK_PDF_BYTES."% second edition\n";

    $book = app(ReplaceSchoolBookFile::class)->handle($this->admin, $book, bookUpload($newBytes));

    expect($book->file_path)->not->toBe($old)
        ->and(Storage::disk('local')->exists($old))->toBeFalse()
        ->and(Storage::disk('local')->get($book->file_path))->toBe($newBytes)
        ->and($book->size_bytes)->toBe(strlen($newBytes))
        ->and(bookFilesOnDisk())->toBe(bookPathsInRows())
        ->and(bookFilesOnDisk())->toHaveCount(1);
});

it('leaves one winner and no orphan when two replacements race', function (): void {
    $book = storeBook($this->admin, $this->school, $this->yearId);

    // Both admins opened the screen on the same file…
    $stale = SchoolBook::query()->findOrFail($book->getKey());

    // …the first one's replacement lands…
    $winner = app(ReplaceSchoolBookFile::class)->handle($this->admin, $book, bookUpload(BOOK_PDF_BYTES.'% winner'));

    // …and the second one's read is now stale: its conditional UPDATE matches nothing.
    expect(fn () => app(ReplaceSchoolBookFile::class)->handle($this->admin, $stale, bookUpload(BOOK_PDF_BYTES.'% loser')))
        ->toThrow(DomainException::class);

    /*
    | ⚠️ Without `WHERE file_path = $old` the loser's UPDATE would succeed, the
    | row would name the loser's file and the winner's would be left on the disk
    | with no row — so this asserts the predicate, not just the message.
    */
    expect(SchoolBook::query()->findOrFail($book->getKey())->file_path)->toBe($winner->file_path)
        ->and(bookFilesOnDisk())->toBe([$winner->file_path])
        ->and(Storage::disk('local')->get($winner->file_path))->toBe(BOOK_PDF_BYTES.'% winner');
});

it('keeps the old file and leaves no new one when the transaction throws', function (): void {
    $book = storeBook($this->admin, $this->school, $this->yearId);
    $old = $book->file_path;

    // The swap's own statement fails after it ran — inside the transaction.
    DB::listen(function (QueryExecuted $query): void {
        if (str_starts_with(strtolower(ltrim($query->sql)), 'update "school_books"')) {
            throw new RuntimeException('disk full, say');
        }
    });

    expect(fn () => app(ReplaceSchoolBookFile::class)->handle($this->admin, $book, bookUpload()))
        ->toThrow(RuntimeException::class);

    expect(SchoolBook::query()->findOrFail($book->getKey())->file_path)->toBe($old)
        ->and(bookFilesOnDisk())->toBe([$old]);
});

it('changes the fields and the file through one edit, and refuses a bad file without touching the fields', function (): void {
    $book = storeBook($this->admin, $this->school, $this->yearId);
    $old = $book->file_path;

    expect(fn () => app(UpdateSchoolBook::class)->handle(
        $this->admin,
        $book,
        bookFields($this->yearId, ['title' => 'عنوان جديد']),
        bookUpload('not a pdf'),
    ))->toThrow(DomainException::class);

    expect($book->refresh()->title)->toBe('مراجعة الفيزياء')
        ->and(bookFilesOnDisk())->toBe([$old]);

    $book = app(UpdateSchoolBook::class)->handle($this->admin, $book, bookFields($this->yearId, ['title' => 'عنوان جديد']), bookUpload());

    expect($book->refresh()->title)->toBe('عنوان جديد')
        ->and($book->file_path)->not->toBe($old)
        ->and(bookFilesOnDisk())->toBe(bookPathsInRows());

    // An empty upload field keeps the file.
    $kept = $book->file_path;
    app(UpdateSchoolBook::class)->handle($this->admin, $book, bookFields($this->yearId, ['is_active' => false]), null);

    expect($book->refresh()->file_path)->toBe($kept)
        ->and($book->is_active)->toBeFalse()
        ->and(bookFilesOnDisk())->toBe([$kept]);
});

// ─── Delete ─────────────────────────────────────────────────────────────────

it('deletes the row and its file', function (): void {
    $book = storeBook($this->admin, $this->school, $this->yearId);
    $kept = storeBook($this->admin, $this->school, $this->yearId);

    app(DeleteSchoolBook::class)->handle($this->admin, $book);

    expect(SchoolBook::query()->whereKey($book->getKey())->exists())->toBeFalse()
        ->and(bookFilesOnDisk())->toBe([$kept->file_path]);
});

it('refuses a delete opened before a replacement, so the new file never loses its row', function (): void {
    $book = storeBook($this->admin, $this->school, $this->yearId);
    $stale = SchoolBook::query()->findOrFail($book->getKey());

    $book = app(ReplaceSchoolBookFile::class)->handle($this->admin, $book, bookUpload());

    expect(fn () => app(DeleteSchoolBook::class)->handle($this->admin, $stale))->toThrow(DomainException::class);

    expect(bookFilesOnDisk())->toBe([$book->file_path])
        ->and(bookPathsInRows())->toBe([$book->file_path]);
});

// ─── The nightly prune ──────────────────────────────────────────────────────

it('prunes orphans an hour old and uploads a day old, and keeps fresh and named files', function (): void {
    $disk = Storage::disk('local');
    // ⚠️ `touch()` writes the time as given, but under the time-travel run libfaketime
    // shifts what `stat()` reads back, so an absolute time comes back 400 days in the
    // future (2026-12-21: 0 pruned instead of 1). Measure that shift and undo it — it is
    // 0 on a normal clock. Turning stat-faking off instead broke Livewire's uploads.
    $age = function (string $path, int $seconds) use ($disk): void {
        touch($disk->path($path), $now = time());
        clearstatcache();
        $shift = $disk->lastModified($path) - $now;
        touch($disk->path($path), $now - $seconds - $shift);
        clearstatcache();
    };

    // A named file, old, on an INACTIVE row — kept: a hidden book is still a book.
    $named = storeBook($this->admin, $this->school, $this->yearId);
    $named->forceFill(['is_active' => false])->save();
    $age($named->file_path, 7200);

    $oldOrphan = 'school-books/01oldorphan0000000000000000.pdf';
    $freshOrphan = 'school-books/01freshorphan00000000000000.pdf';
    $disk->put($oldOrphan, BOOK_PDF_BYTES);
    $disk->put($freshOrphan, BOOK_PDF_BYTES);
    $age($oldOrphan, 7200);
    $age($freshOrphan, 60);

    $oldUpload = 'livewire-tmp/abandoned.pdf';
    $freshUpload = 'livewire-tmp/in-progress.pdf';
    $disk->put($oldUpload, BOOK_PDF_BYTES);
    $disk->put($freshUpload, BOOK_PDF_BYTES);
    $age($oldUpload, 25 * 3600);
    $age($freshUpload, 3600);

    $result = (new PruneOrphanSchoolBookFiles)->handle();

    expect($result)->toBe(['orphans' => 1, 'uploads' => 1])
        ->and($disk->exists($oldOrphan))->toBeFalse()
        ->and($disk->exists($freshOrphan))->toBeTrue()
        ->and($disk->exists($named->file_path))->toBeTrue()
        ->and($disk->exists($oldUpload))->toBeFalse()
        ->and($disk->exists($freshUpload))->toBeTrue();
});

it('runs the prune on the maintenance queue', function (): void {
    expect((new PruneOrphanSchoolBookFiles)->queue)->toBe('maintenance');
});
