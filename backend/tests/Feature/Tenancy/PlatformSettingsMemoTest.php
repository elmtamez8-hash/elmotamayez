<?php

declare(strict_types=1);

use App\Modules\Tenancy\Models\PlatformSetting;
use App\Modules\Tenancy\Support\PlatformSettings;
use Illuminate\Cache\Events\RetrievingKey;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;

/*
| `PlatformSettings::get()` is read inside API Resources, once per ROW — the
| store's commission on every item of a page, the refund window on every
| purchase, the review deadline on every pending order — and once on every
| bearer request (`IdleSessionGuard`). Each read was a round trip to the cache
| store (Redis in production) for a value that cannot change inside the request.
|
| The memo is `Cache::memo()`, which the framework binds `scoped()`: it is
| dropped between requests and between queue jobs, so a Horizon worker never
| keeps a value an officer has since changed from the panel (deploy-ops: a
| `queue:work` holds what it booted with — a plain `static` memo would be that
| defect).
*/

/** Counts the reads that reach the underlying cache store for one key. */
function platformSettingStoreReads(string $key): Closure
{
    $reads = 0;

    Event::listen(RetrievingKey::class, function (RetrievingKey $event) use ($key, &$reads): void {
        if ($event->key === 'platform_settings:'.$key) {
            $reads++;
        }
    });

    return function () use (&$reads): int {
        return $reads;
    };
}

it('reads a setting from the cache store once per request, however many rows ask', function (): void {
    PlatformSettings::set('store.commission_bps', 1500);
    // An earlier request filled the shared store; this one starts with no memo.
    // (A cold miss reads twice: the memo discards its entry on the write-back.)
    PlatformSettings::get('store.commission_bps');
    app()->forgetScopedInstances();

    $reads = platformSettingStoreReads('store.commission_bps');

    foreach (range(1, 20) as $row) {
        expect(PlatformSettings::get('store.commission_bps'))->toBe(1500);
    }

    expect($reads())->toBe(1);
});

it('sees its own write inside the same request', function (): void {
    expect(PlatformSettings::get('store.commission_bps'))->not->toBe(4321);

    PlatformSettings::set('store.commission_bps', 4321);

    expect(PlatformSettings::get('store.commission_bps'))->toBe(4321);
});

it('drops the memo after flush()', function (): void {
    PlatformSettings::set('store.commission_bps', 1500);
    expect(PlatformSettings::get('store.commission_bps'))->toBe(1500);

    PlatformSetting::query()->whereKey('store.commission_bps')->update(['value' => '2500']);
    PlatformSettings::flush();

    expect(PlatformSettings::get('store.commission_bps'))->toBe(2500);
});

/*
| Another process — the panel, in production — writes the row and forgets the
| shared cache key. This worker's memo still holds the old value until its
| scope ends; the next job (or request) must read the new one. This is what a
| `static` or `singleton()` memo would get wrong.
*/
it('does not carry a value across a queue job or request boundary', function (): void {
    PlatformSettings::set('store.commission_bps', 1500);
    expect(PlatformSettings::get('store.commission_bps'))->toBe(1500);

    // What `PlatformSettings::set()` does in the panel's process.
    PlatformSetting::query()->whereKey('store.commission_bps')->update(['value' => '2500']);
    Cache::forget('platform_settings:store.commission_bps');

    // What the queue worker does before every job.
    app()->forgetScopedInstances();

    expect(PlatformSettings::get('store.commission_bps'))->toBe(2500);
});
