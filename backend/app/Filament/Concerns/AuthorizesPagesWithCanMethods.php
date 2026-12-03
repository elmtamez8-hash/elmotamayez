<?php

declare(strict_types=1);

namespace App\Filament\Concerns;

use Illuminate\Database\Eloquent\Model;

/**
 * Opens a Resource's PAGES on its own `can*()` rules, as Filament 5.10 did.
 *
 * ⛔ FILAMENT 5.12 MOVED THE PAGE CHECK. `authorizeEdit()` and its siblings now
 * ask `get*AuthorizationResponse()` — the POLICY — instead of `canEdit()`. Every
 * Resource here that writes its rule in `can*()` then had a page that answered a
 * different question from its own rule: wider rules (the finance officer pricing
 * any teacher's plan) became a 403, and narrower ones would have opened. Found by
 * `PlanPanelTest` on the 5.12 upgrade (2026-12-03).
 *
 * Only the page door. Actions keep asking `get*AuthorizationResponse()`, which
 * is what they asked under 5.10 too. A Resource that overrides no `can*()`
 * answers exactly as before, because the default `can*()` is that response.
 */
trait AuthorizesPagesWithCanMethods
{
    public static function authorizeViewAny(): void
    {
        abort_unless(static::canViewAny(), 403);
    }

    public static function authorizeCreate(): void
    {
        abort_unless(static::canCreate(), 403);
    }

    public static function authorizeEdit(Model $record): void
    {
        abort_unless(static::canEdit($record), 403);
    }

    public static function authorizeView(Model $record): void
    {
        abort_unless(static::canView($record), 403);
    }
}
