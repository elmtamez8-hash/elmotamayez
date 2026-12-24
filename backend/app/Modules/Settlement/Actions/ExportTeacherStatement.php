<?php

declare(strict_types=1);

namespace App\Modules\Settlement\Actions;

use App\Modules\Marketplace\Models\TeacherProfile;
use App\Modules\Settlement\Data\TeacherStatement;
use App\Modules\Settlement\Models\TeachingUnit;
use App\Modules\Settlement\Support\TeacherFieldAllowlist;
use App\Shared\Actions\Action;
use App\Shared\Support\CsvCell;
use Closure;

/**
 * The same statement, as a file (FR-021).
 *
 * It calls `BuildTeacherStatement` rather than repeating its queries, and its
 * columns come from `TeacherFieldAllowlist` rather than a list of its own. Both
 * are the same decision: the export is the surface everybody forgets when they
 * add a field — it is generated once and opened in Excel, where no reviewer ever
 * looks at it — so it must not be able to carry a field the API does not.
 *
 * Machine keys rather than Arabic headers, deliberately: an Arabic header row
 * would be a second list, and a second list is one that diverges. The teacher
 * reads Arabic on the screen; the file is for their accountant.
 *
 * The unit rows stream with `lazy()`: an export is the one place a teacher's
 * whole year arrives at once, and materialising ten thousand models to write
 * them out one at a time is the memory spike nobody sees until the year is over.
 */
class ExportTeacherStatement extends Action
{
    public function __construct(
        private readonly BuildTeacherStatement $build,
    ) {}

    /**
     * Builds the statement NOW and returns the writer that streams the file.
     *
     * ⚠️ TWO STEPS ON PURPOSE. The statement's queries run here, before any byte
     * is sent, so a failure still answers as an error rather than a truncated
     * 200; only the BOM and the rows are written later, straight to the stream the
     * caller hands in (`php://output` inside a `streamDownload`). The whole file
     * used to be built in `php://temp` and copied into a string first — held twice
     * in memory, then echoed — for the one request that carries a teacher's year.
     *
     * @return Closure(resource): void
     */
    public function handle(TeacherProfile $teacher): Closure
    {
        $statement = $this->build->handle($teacher);
        $teacherId = $teacher->getKey();

        return function ($handle) use ($statement, $teacherId): void {
            // A UTF-8 BOM. Without it Excel on Windows reads Arabic column values as
            // mojibake, and the teacher's first act is to email a screenshot of it.
            fwrite($handle, "\xEF\xBB\xBF");

            foreach ($this->summaryRows($statement) as $row) {
                fputcsv($handle, $row, escape: '');
            }

            // A blank line between the summary and the ledger of units — one file,
            // two shapes, which is how every accounting export reads.
            fputcsv($handle, [], escape: '');
            fputcsv($handle, TeacherFieldAllowlist::EXPORT_COLUMNS, escape: '');

            $units = TeachingUnit::query()
                ->where('teacher_profile_id', $teacherId)
                ->whereNull('settlement_period_id')
                ->orderBy('delivered_at')
                ->lazy();

            foreach ($units as $unit) {
                fputcsv($handle, $this->unitRow($unit), escape: '');
            }
        };
    }

    /**
     * The summary as key/value pairs, every key drawn from the allowlist.
     *
     * @return list<list<string>>
     */
    private function summaryRows(TeacherStatement $statement): array
    {
        $rows = [
            ['key', 'value'],
            ['starts_on', $statement->startsOn],
            ['ends_on', $statement->endsOn],
            ['status', $statement->status->value],
            ['next_payout_on', $statement->endsOn],
            ['students_count', (string) $statement->studentsCount],
            ['currency', $statement->currency],
        ];

        foreach ($statement->unitCounts as $status => $count) {
            $rows[] = [$status, (string) $count];
        }

        $rows[] = ['carried_in_minor', (string) $statement->carriedInMinor];
        $rows[] = ['gross_minor', (string) $statement->grossMinor];

        foreach ($statement->deductions as $line) {
            // The type, not the word "deduction": a reversal and a manual
            // deduction move the same total for entirely different reasons, and
            // an export that flattens them cannot be argued with.
            //
            // The reason is free text an officer typed, so it goes through
            // `CsvCell::safe()` before a spreadsheet can read it as a formula.
            $rows[] = [$line['type'], (string) $line['amount_minor'], CsvCell::safe((string) ($line['reason'] ?? ''))];
        }

        $rows[] = ['net_minor', (string) $statement->netMinor];

        return $rows;
    }

    /** @return list<string> */
    private function unitRow(TeachingUnit $unit): array
    {
        $values = [
            'delivered_at' => $unit->delivered_at->toDateString(),
            'session_type' => $unit->session_type->value,
            'status' => $unit->status->value,
            'basis' => $unit->basis->value,
            'frozen_seats' => (string) $unit->frozen_seats,
            'attended_seats' => (string) $unit->attended_seats,
            'charged_seats' => (string) $unit->charged_seats,
            'amount_minor' => (string) $unit->amount_minor,
            'currency' => (string) $unit->currency,
        ];

        // Ordered by the allowlist, not by this array: the column order is part
        // of the shared contract, and a row assembled in its own order lines up
        // with the wrong header the moment a column is added.
        return array_map(
            static fn (string $column): string => $values[$column],
            TeacherFieldAllowlist::EXPORT_COLUMNS,
        );
    }
}
