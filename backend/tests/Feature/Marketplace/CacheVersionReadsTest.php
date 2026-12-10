<?php

declare(strict_types=1);

use App\Modules\Marketplace\Support\MarketplaceCache;
use Illuminate\Cache\Events\CacheHit;
use Illuminate\Cache\Events\CacheMissed;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;

/*
| The version counter folded into every marketplace key is read ONCE per request.
|
| `/marketplace/home` builds five keys (three of its own, the stats and the
| subjects), and every `key()` used to read the counter from the store again —
| five GETs for one number before a single payload was read.
|
| ⚠️ AND A FLUSH IS STILL SEEN AT ONCE. The memo is request-scoped, a flush
| writes through it, and the next request reads the store afresh — a suspended
| teacher must not stay listed for the rest of a worker's life.
*/

/** @return int How many times the store was asked for the version counter. */
function versionReads(callable $work): int
{
    $reads = 0;

    Event::listen(
        [CacheHit::class, CacheMissed::class],
        function (CacheHit|CacheMissed $event) use (&$reads): void {
            if ($event->key === 'marketplace:version') {
                $reads++;
            }
        },
    );

    $work();

    return $reads;
}

it('reads the version counter once for the whole home page', function (): void {
    $this->asGuest();

    // Warm the payloads; the measured request below is a fresh one.
    $this->getJson('/api/v1/marketplace/home')->assertOk();
    app()->forgetScopedInstances();

    $reads = versionReads(fn () => $this->getJson('/api/v1/marketplace/home')->assertOk());

    expect($reads)->toBe(1);
});

it('sees its own flush within the same request', function (): void {
    $before = MarketplaceCache::key('stats');

    MarketplaceCache::flush();

    expect(MarketplaceCache::key('stats'))->not->toBe($before)
        ->and(MarketplaceCache::version())->toBe((int) Cache::get('marketplace:version'));
});

it('sees another process\'s flush on the next request', function (): void {
    $before = MarketplaceCache::version();

    // Another worker bumps the counter in the shared store.
    Cache::forever('marketplace:version', $before + 5);
    app()->forgetScopedInstances();

    expect(MarketplaceCache::version())->toBe($before + 5);
});
