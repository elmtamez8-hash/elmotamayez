<?php

declare(strict_types=1);

namespace App\Modules\Schools\Policies;

/**
 * A school's links and the general links: `schools.manage` for every ability
 * (spec 041 · A3). A link may be deleted — nothing names it but its reports,
 * which cascade.
 */
class SchoolLinkPolicy extends SchoolsCataloguePolicy {}
