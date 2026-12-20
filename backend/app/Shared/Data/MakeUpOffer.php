<?php

declare(strict_types=1);

namespace App\Shared\Data;

use App\Shared\Contracts\SessionAttendanceDirectory;
use Carbon\CarbonInterface;

/**
 * Where one student stands with making up one missed session (spec 042).
 *
 * `counted` — the recording or the file already lifted the absence.
 * Otherwise it is still open, until `deadlineAt`.
 *
 * @see SessionAttendanceDirectory::makeUpFor()
 */
final class MakeUpOffer extends DataTransferObject
{
    public function __construct(
        public readonly bool $counted,
        public readonly ?CarbonInterface $deadlineAt = null,
    ) {}
}
