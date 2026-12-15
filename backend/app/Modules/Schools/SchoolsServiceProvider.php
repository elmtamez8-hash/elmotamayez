<?php

declare(strict_types=1);

namespace App\Modules\Schools;

use App\Modules\Marketplace\Support\MarketplaceCache;
use App\Modules\Schools\Events\SchoolSuggestionsDecided;
use App\Modules\Schools\Listeners\NotifyStudentsSchoolDecided;
use App\Modules\Schools\Models\School;
use App\Modules\Schools\Models\SchoolBook;
use App\Modules\Schools\Models\SchoolLink;
use App\Modules\Schools\Models\SchoolLinkReport;
use App\Modules\Schools\Models\SchoolSuggestion;
use App\Modules\Schools\Policies\SchoolBookPolicy;
use App\Modules\Schools\Policies\SchoolLinkPolicy;
use App\Modules\Schools\Policies\SchoolLinkReportPolicy;
use App\Modules\Schools\Policies\SchoolPolicy;
use App\Modules\Schools\Policies\SchoolSuggestionPolicy;
use App\Modules\Schools\Support\EloquentSchoolDirectory;
use App\Modules\Schools\Support\SchoolsPersonalData;
use App\Shared\Contracts\SchoolDirectory;
use App\Shared\Modules\Module;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;

/**
 * Spec 041 — a student's school and the books of their school year.
 *
 * Auto-discovered by `ModulesServiceProvider`; never listed in
 * `bootstrap/providers.php`. The track table (`school_year_tracks`) lives in
 * Marketplace beside `school_years`, and the student's two columns in Identity
 * beside `region_id` (research R1).
 */
class SchoolsServiceProvider extends Module
{
    protected string $name = 'Schools';

    public function register(): void
    {
        parent::register();

        // The seam Identity talks to — it calls no Action of this module.
        $this->app->bind(SchoolDirectory::class, EloquentSchoolDirectory::class);

        // Spec 041 · A9 — suggestions, link reports and a teacher's schools.
        $this->app->tag([SchoolsPersonalData::class], 'compliance.personal_data');
    }

    public function boot(): void
    {
        parent::boot();

        /*
        | Bound explicitly, one line per model: Laravel's guesser fails OPEN into
        | «no policy applies», and Filament v5 reads «no policy» as ALLOW — so a
        | missing line here is a screen every panel reader may write on.
        */
        Gate::policy(School::class, SchoolPolicy::class);
        Gate::policy(SchoolLink::class, SchoolLinkPolicy::class);
        Gate::policy(SchoolBook::class, SchoolBookPolicy::class);
        Gate::policy(SchoolSuggestion::class, SchoolSuggestionPolicy::class);
        Gate::policy(SchoolLinkReport::class, SchoolLinkReportPolicy::class);

        /*
        | `/signup/schools` is cached under `MarketplaceCache`, so a school saved
        | from anywhere — the panel, a suggestion approval, a seeder — must reach
        | the next request. On the model, not the page: the panel is one writer
        | of several. The stages flush through `SchoolStage`'s own events.
        */
        School::saved(fn () => MarketplaceCache::flush());

        // Spec 041 · FR-013 — the student learns what became of their school.
        Event::listen(SchoolSuggestionsDecided::class, NotifyStudentsSchoolDecided::class);
    }
}
