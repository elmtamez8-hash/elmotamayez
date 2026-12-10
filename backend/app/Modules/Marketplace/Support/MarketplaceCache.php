<?php

declare(strict_types=1);

namespace App\Modules\Marketplace\Support;

use Illuminate\Support\Facades\Cache;

/**
 * Cache keys for the public marketplace, and the one place that clears them.
 *
 * Public responses are cached for config('marketplace.cache_ttl_seconds') — 60s,
 * the bound SC-010 puts on how long a status change may take to reach the
 * marketplace. The TTL alone satisfies that, but anything that unpublishes a
 * teacher (approval revoked, suspension, a workspace withdrawing) should take
 * effect at once rather than after up to a minute of stale results.
 *
 * Invalidation is a version counter folded into every key rather than a list of
 * keys to forget. The set of cached filter permutations is unbounded, so
 * enumerating them is impossible and missing one leaves a suspended teacher
 * visible. Bumping the version orphans all of them in a single write; the strays
 * expire on their own TTL.
 *
 * Every Action that changes public visibility must call flush(). It is a named
 * seam so that obligation is greppable.
 */
final class MarketplaceCache
{
    private const PREFIX = 'marketplace:';

    private const VERSION_KEY = self::PREFIX.'version';

    public static function ttl(): int
    {
        return (int) config('marketplace.cache_ttl_seconds');
    }

    /** Version-scoped cache key, e.g. key('stats') => "marketplace:v3:stats". */
    public static function key(string $suffix): string
    {
        return self::PREFIX.'v'.self::version().':'.$suffix;
    }

    /**
     * Read once per request: `/marketplace/home` alone builds five keys, and each
     * used to ask the store for this number again. `Cache::memo()` is bound
     * `scoped()` — reset for every request and every queue job — so a flush by
     * another process is seen on the next one, never held for a worker's life.
     */
    public static function version(): int
    {
        return (int) Cache::memo()->get(self::VERSION_KEY, 1);
    }

    /**
     * Invalidate every cached public response.
     *
     * The current number is read from the STORE, never the memo: a version
     * memoised earlier in this request may already be behind another process's
     * flush, and bumping that stale number would write the same version again
     * and invalidate nothing. Written THROUGH the memo, so a read later in the
     * same request sees the new version.
     */
    public static function flush(): void
    {
        Cache::memo()->forever(self::VERSION_KEY, (int) Cache::get(self::VERSION_KEY, 1) + 1);
    }
}
