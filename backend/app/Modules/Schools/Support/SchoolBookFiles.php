<?php

declare(strict_types=1);

namespace App\Modules\Schools\Support;

use DomainException;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Throwable;

/**
 * The bytes of a school book on the private disk (spec 041 · FR-015أ · SC-007 ·
 * research A2).
 *
 * ⚠️ SC-007 — EVERY ROW HAS A FILE AND EVERY FILE A ROW. Only `StoreSchoolBook`,
 * `ReplaceSchoolBookFile`, `UpdateSchoolBook`, `DeleteSchoolBook` and
 * `PruneOrphanSchoolBookFiles` reach `school-books/`, all through this class.
 *
 * ⚠️ THE DISK IS NAMED, ALWAYS `local`. `TemporaryUploadedFile::storeAs()` falls
 * back to `filesystems.default`, which is `public` in production — a book written
 * there would be served from `/storage` to anybody with the name. So the copy is
 * a stream written to `local` by name, and the write's answer is checked.
 *
 * ⚠️ A FRESH NAME FOR EVERY WRITE (`{ulid}.pdf`), NEVER A RENAME OVER THE OLD
 * FILE. A replacement is a new file plus a conditional UPDATE of the row, and the
 * old file is deleted only once the row no longer names it — so a crash at any
 * point leaves at worst an orphan the nightly prune collects, never a row naming
 * a half-written file.
 *
 * ⚠️ 50 MB IS FIXED HERE, NOT READ FROM `media.max_document_size_bytes` (A2):
 * `size_bytes` is an `unsignedInteger` and the Livewire upload rule
 * (`config/livewire.php`) says the same number.
 */
final class SchoolBookFiles
{
    public const DISK = 'local';

    public const DIRECTORY = 'school-books';

    public const MAX_BYTES = 50 * 1024 * 1024;

    /**
     * The uploaded PDF, or a refusal a reader can act on.
     *
     * ⚠️ A STRING IS REFUSED. With `storeFiles(false)` Filament hands over the
     * temporary file itself; a path string here would mean somebody else wrote
     * the file first, onto a disk this class does not choose.
     */
    public static function accept(mixed $pdf): TemporaryUploadedFile
    {
        // Filament's single-file state arrives as `[uuid => file]`.
        if (is_array($pdf)) {
            $pdf = count($pdf) === 1 ? reset($pdf) : null;
        }

        if (! $pdf instanceof TemporaryUploadedFile) {
            throw new DomainException('ارفع ملف الكتاب بصيغة PDF.');
        }

        if ($pdf->getSize() > self::MAX_BYTES) {
            throw new DomainException('حجم الكتاب 50 ميجابايت على الأكثر.');
        }

        if (self::head($pdf) !== '%PDF-') {
            throw new DomainException('الملف ليس PDF.');
        }

        return $pdf;
    }

    /**
     * Copy the upload to a fresh name on the private disk.
     *
     * @return array{path: string, size: int}
     */
    public static function write(TemporaryUploadedFile $pdf): array
    {
        $path = self::DIRECTORY.'/'.Str::lower((string) Str::ulid()).'.pdf';

        $stream = $pdf->readStream();
        if (! is_resource($stream)) {
            throw new DomainException('تعذّر قراءة الملف المرفوع، أعد المحاولة.');
        }

        try {
            $written = self::disk()->writeStream($path, $stream);
        } finally {
            fclose($stream);
        }

        if ($written !== true) {
            self::discard($path);

            throw new DomainException('تعذّر حفظ الملف، أعد المحاولة.');
        }

        // The size of what was WRITTEN, not of what the browser claimed.
        $size = (int) self::disk()->size($path);
        if ($size > self::MAX_BYTES) {
            self::discard($path);

            throw new DomainException('حجم الكتاب 50 ميجابايت على الأكثر.');
        }

        return ['path' => $path, 'size' => $size];
    }

    /**
     * Delete one file, and say so in the log when it stays.
     *
     * ⚠️ NEVER `getMessage()` IN THE LOG (http-and-security.md): a filesystem
     * exception carries an absolute path of the server. The class name and our
     * own relative path are enough; the nightly prune finishes the job.
     */
    public static function discard(string $path): void
    {
        try {
            if (self::disk()->exists($path) && ! self::disk()->delete($path)) {
                Log::warning('schools.book_file_not_deleted', ['path' => $path]);
            }
        } catch (Throwable $e) {
            Log::warning('schools.book_file_not_deleted', ['path' => $path, 'exception' => $e::class]);
        }
    }

    /** The temporary upload is spent once copied; the prune would take it in a day anyway. */
    public static function forget(TemporaryUploadedFile $pdf): void
    {
        try {
            $pdf->delete();
        } catch (Throwable) {
            // Best effort: `livewire-tmp` is swept nightly.
        }
    }

    public static function disk(): Filesystem
    {
        return Storage::disk(self::DISK);
    }

    private static function head(TemporaryUploadedFile $pdf): string
    {
        $stream = $pdf->readStream();
        if (! is_resource($stream)) {
            return '';
        }

        try {
            return (string) fread($stream, 5);
        } finally {
            fclose($stream);
        }
    }
}
