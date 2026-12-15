<?php

declare(strict_types=1);

namespace App\Modules\Schools\Policies;

/**
 * The review queue of typed-in schools: `schools.manage` for every ability
 * (spec 041 · A3). A student's own suggestion is written through
 * `SuggestSchool` and read through `/auth/me`, never through this policy.
 */
class SchoolSuggestionPolicy extends SchoolsCataloguePolicy {}
