<?php

declare(strict_types=1);

namespace App\Modules\Schools\Policies;

/**
 * Broken-link reports: `schools.manage` for every ability (spec 041 · A3).
 * A reader files one through `ReportBrokenLink`, never through this policy.
 */
class SchoolLinkReportPolicy extends SchoolsCataloguePolicy {}
