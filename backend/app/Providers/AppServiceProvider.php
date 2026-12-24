<?php

declare(strict_types=1);

namespace App\Providers;

use App\Filament\Notifications\EscapedNotification;
use App\Http\JsonResponseFactory;
use App\Models\User;
use App\Modules\Community\Support\CommunitySettings;
use App\Modules\Identity\Support\TwoFactorChallenges;
use App\Modules\Notifications\Support\PhoneNumber;
use App\Modules\Tenancy\Support\PlatformSettings;
use App\Shared\Scopes\WorkspaceScope;
use App\Shared\Support\WorkspaceContext;
use Filament\Notifications\Notification;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Contracts\Routing\ResponseFactory as ResponseFactoryContract;
use Illuminate\Contracts\View\Factory as ViewFactoryContract;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\HttpFoundation\IpUtils;

class AppServiceProvider extends ServiceProvider
{
    /**
     * The budget for our own SSR (see `isOwnServerRender()`).
     *
     * ISR caches each page for a minute, so the real volume is distinct public
     * URLs × a fetch or two per minute — this sits far above that and still
     * bounds a runaway render loop. It is shared by every visitor at once, which
     * is why it is twenty times one visitor's own.
     */
    private const SSR_PER_MINUTE = 1200;

    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(Notification::class, EscapedNotification::class);
        $this->app->singleton(WorkspaceContext::class);
        $this->app->singleton(WorkspaceScope::class);

        // Arabic as UTF-8 text in every JSON response, not `\u06XX` — see the class.
        $this->app->singleton(ResponseFactoryContract::class, fn ($app): JsonResponseFactory => new JsonResponseFactory(
            $app[ViewFactoryContract::class],
            $app['redirect'],
        ));
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        JsonResource::withoutWrapping();

        // The guard a public API route reads — nobody. See ApiIgnoresPanelSession.
        Auth::viaRequest('nobody', fn (): null => null);

        // Super Admin is a platform-level flag, not a tenant role, so it holds no
        // spatie permissions. BasePolicy::before() already lets it through policy
        // checks; this covers the bare `can('some.permission')` calls that Form
        // Requests use for authorization.
        Gate::before(fn (User $user): ?bool => $user->isSuperAdmin() ? true : null);

        // Module models live in App\Modules\{Module}\Models and their factories in
        // Database\Factories\Modules\{Module} — resolve that here instead of having
        // every model override newFactory().
        Factory::guessFactoryNamesUsing($this->guessFactoryName(...));

        $this->registerRateLimiters();
        $this->trustConfiguredProxies();
    }

    /**
     * Who is allowed to tell us where a request came from.
     *
     * ⚠️ AN UNCONFIGURED APPLICATION BEHIND A LOAD BALANCER RECORDS THE BALANCER
     * (FR-049). `$request->ip()` then answers the same address for every person
     * on the platform — including in `terms_consents.ip_address`, the column that
     * exists to be relied on in a dispute.
     *
     * ⚠️ AND THE DEFAULT IS TO TRUST NOTHING, never `'*'`. A wildcard makes
     * `X-Forwarded-For` client-supplied, so anyone can put any address in that
     * record; a forgeable address is worse than an honest wrong one, because it
     * looks right. The deployment names its own proxies in `TRUSTED_PROXIES`.
     *
     * Here rather than in `bootstrap/app.php`, where it belongs by convention:
     * that closure runs while the application is still being built and the config
     * repository is not bound yet. env() is not the way round it either — a
     * cached config means .env is never loaded, so the one deployment that needs
     * this would silently read null.
     */
    private function trustConfiguredProxies(): void
    {
        $proxies = self::configuredProxies();

        if ($proxies === []) {
            return;
        }

        /*
        | ⛔ `*` IS REFUSED IN PRODUCTION, LOUDLY, AT BOOT.
        |
        | `TrustProxies::at('*')` does not mean «trust the proxy that called you»:
        | the framework turns it into `['0.0.0.0/0', '::/0']`, every address there
        | is. `X-Forwarded-For` then becomes something the caller types, so every
        | limiter keyed on `ip:` is bypassed by rotating a header, the IP recorded
        | beside a consent or a receipt is attacker-supplied, and the webhook's IP
        | allowlist becomes a door. A quiet fallback to «trust nothing» would be the
        | opposite error (every person resolves to the proxy and shares one
        | bucket), so the only honest answer is to stop and name the fix.
        |
        | ⚠️ This throws for artisan too, so a server still carrying `*` fails its
        | next `migrate` — which is the point: it must be fixed before it ships.
        */
        if ($proxies === ['*'] && $this->app->environment('production')) {
            throw new RuntimeException(
                'TRUSTED_PROXIES=* is refused in production: it trusts every address, which makes X-Forwarded-For '
                .'client-supplied and every IP rate limit bypassable. Set it to the proxy network instead '
                .'(e.g. TRUSTED_PROXIES=172.16.0.0/12 for the docker bridge).',
            );
        }

        TrustProxies::at($proxies === ['*'] ? '*' : $proxies);
    }

    /**
     * `TRUSTED_PROXIES` parsed once, for the two readers that need it: the
     * middleware above and the SSR branch of the `public`/`api` limiters below.
     * One parser, so the two can never disagree about which network is ours.
     *
     * @return list<string> empty when nothing is trusted, `['*']` for the wildcard
     */
    private static function configuredProxies(): array
    {
        $proxies = config('app.trusted_proxies');

        if (! is_string($proxies) || trim($proxies) === '') {
            return [];
        }

        if (trim($proxies) === '*') {
            return ['*'];
        }

        return array_values(array_filter(
            array_map(trim(...), explode(',', $proxies)),
            fn (string $proxy): bool => $proxy !== '',
        ));
    }

    /**
     * Is this our own Next server rendering a public page — rather than a visitor?
     *
     * ⚠️ WHY IT NEEDS ASKING. Public pages are rendered inside the frontend
     * container, which fetches the API at `http://nginx:8081/api/v1` (the
     * unpublished SSR block in `docker/nginx.prod.conf`). That fetch carries no
     * visitor address — forwarding one would mean calling `headers()` in a server
     * component, which turns every ISR page dynamic. So Laravel sees ONE caller
     * for every visitor on the platform, and the per-ip `public` budget (60 a
     * minute) was shared by all of them: one person opening sixty distinct
     * teacher pages in a minute made every other visitor's server-rendered page
     * fail, and Next cached the failure.
     *
     * HOW `$request->ip()` RESOLVES — read from the nginx config, not assumed.
     * Both `/api` locations are `fastcgi_pass`, never `proxy_pass`, and
     * `fastcgi_params` sends `REMOTE_ADDR = $remote_addr`:
     *
     *   1. A browser through 443: `REMOTE_ADDR` is the visitor's public address
     *      (nginx terminates TLS itself). It is outside `TRUSTED_PROXIES`, so any
     *      `X-Forwarded-For` they send is ignored ⇒ `ip()` = their own address ⇒
     *      the normal per-ip budget.
     *   2. Our SSR through 8081: `REMOTE_ADDR` is the frontend container, inside
     *      the trusted docker range, and there is no `X-Forwarded-For` ⇒ Symfony
     *      has an empty chain and falls back to the peer ⇒ `ip()` = the container
     *      address, i.e. INSIDE the trusted range.
     *   3. A trusted peer that DOES forward a client (any future `proxy_pass` in
     *      front of the API) ⇒ `ip()` resolves to that client ⇒ outside the range
     *      ⇒ the normal budget, per visitor.
     *
     * Nobody outside can forge case 2: presenting a trusted peer address requires
     * being on the docker network, and the 8081 block publishes no port. So the
     * discriminator is the RESOLVED address, not the raw peer — that is what keeps
     * case 3 honest. The wildcard answers no: under `*` every caller is «trusted»
     * and this would exempt the whole internet (production refuses `*` at boot;
     * this keeps every other environment from pretending otherwise).
     */
    private static function isOwnServerRender(Request $request): bool
    {
        $ranges = self::configuredProxies();

        if ($ranges === [] || $ranges === ['*']) {
            return false;
        }

        $ip = $request->ip();

        return $ip !== null && IpUtils::checkIp($ip, $ranges);
    }

    private static function accountKey(mixed $email): string
    {
        $email = is_string($email) ? Str::lower(trim($email)) : '';
        $id = $email === '' ? null : User::query()->where('email', $email)->value('id');

        return $id === null ? $email : 'account:'.$id;
    }

    /**
     * Named limiters, one bucket per concern.
     *
     * Inline limits (`throttle:5,1`) all resolve to the SAME key for a guest —
     * `ThrottleRequests::resolveRequestSignature()` hashes only `domain|ip`, with
     * no route in it. So every throttled route shared one counter and the
     * strictest limit won: browsing 5 marketplace pages consumed the login
     * allowance and locked the visitor out of signing in. Naming the limiter puts
     * its name in the key, which is what separates the buckets.
     */
    private function registerRateLimiters(): void
    {
        // Credential guessing. Keyed by email as well as IP so one attacker
        // cannot lock a shared-NAT office out of its own accounts.
        RateLimiter::for('auth', fn (Request $request) => [
            Limit::perMinute(5)->by('ip:'.$request->ip()),
            // ⛔ LOWER-CASED (security scan 2026-10-10, F6). The lookup runs on a
            // case-insensitive collation, so `Victim@` and `vICTIM@` reach one
            // account — and each spelling used to get a fresh bucket of its own.
            //
            // ⛔ AND KEYED BY THE ACCOUNT IT REACHES. That collation ignores accents
            // and invisible characters too, so folding the text here is a list the
            // database always beats; the lookup itself answers which account it is.
            // The path keeps a stranger's guesses out of the owner's own recovery.
            Limit::perMinute(5)->by('email:'.$request->path().':'.self::accountKey($request->input('email'))),
        ]);

        // One confirmation mail a minute, five an hour: the address was typed at
        // sign-up, not proved, so it may be a stranger's mailbox.
        RateLimiter::for('verification-mail', fn (Request $request) => [
            Limit::perMinute(1)->by('user:'.(string) $request->user()?->getKey()),
            Limit::perHour(5)->by('hour:'.(string) $request->user()?->getKey()),
        ]);

        /*
        | The floor under the whole `api` group (applied in `bootstrap/app.php`).
        |
        | ⚠️ IT IS NOT A SECURITY CEILING AND MUST NOT BE READ AS ONE. Every route
        | that deserves a real limit still names its own; this exists so that a
        | route which names NOTHING is bounded rather than open, which is what the
        | Tenancy writes and the whole of Analytics were.
        |
        | ⚠️ AND IT IS DELIBERATELY LOOSE. A floor that bites a real flow is a
        | floor somebody raises to infinity a week later — so it sits far above
        | anything the product does: the busiest authenticated caller on the
        | platform is a presence heartbeat at two a minute, whose own limiter is
        | 240. Keyed on the account when there is one, and only then on the
        | address: a school behind one NAT is many legitimate people, and every
        | public route already carries `throttle:public` by ip beneath this.
        */
        RateLimiter::for('api', function (Request $request) {
            $user = $request->user();

            if ($user !== null) {
                return Limit::perMinute(300)->by('user:'.(string) $user->getKey());
            }

            // Our own server render speaks for every visitor at once — see
            // `isOwnServerRender()`. Bounded, never `none()`: a floor, not a door.
            return self::isOwnServerRender($request)
                ? Limit::perMinute(self::SSR_PER_MINUTE)->by('ssr:'.$request->ip())
                : Limit::perMinute(120)->by('ip:'.$request->ip());
        });

        // Account creation — costlier than a login and worth a wider window.
        RateLimiter::for('registration', fn (Request $request) => Limit::perMinute(10)->by((string) $request->ip()));

        // Inviting somebody to a workspace. An hour, not a minute: a teacher adds a
        // class in one sitting, and nobody walks a list of addresses at this rate.
        RateLimiter::for('invitations', fn (Request $request) => Limit::perHour(60)
            ->by('user:'.(string) $request->user()?->getKey()));

        // Public browsing. Generous: a visitor opening several teacher profiles in
        // a row is the behaviour the marketplace exists for.
        //
        // ⚠️ EXCEPT our own server render, which is every visitor at once
        // (`isOwnServerRender()`). Visitors reaching the API directly through 443
        // still resolve to their own address and keep 60 each.
        RateLimiter::for('public', fn (Request $request) => self::isOwnServerRender($request)
            ? Limit::perMinute(self::SSR_PER_MINUTE)->by('ssr:'.$request->ip())
            : Limit::perMinute(60)->by((string) $request->ip()));

        /*
        | Asking to be somebody's guardian (spec 030 · FR-012).
        |
        | TWO LIMITS, and the second is the one that matters. A key carrying the
        | TARGET gives an attacker a fresh bucket per victim — so the per-pair
        | limit alone would bound nothing but a double tap, while three hundred
        | children a minute each get their own untouched counter and their own
        | notification carrying an attacker-chosen display name.
        |
        | ⚠️ NO `student_name` FALLBACK. That field is free text the requester
        | controls, so a per-student limit keyed on it is bypassed by changing one
        | letter. A request with no `student_uuid` is a name-only child: it is
        | active at once, there is nobody to notify and nothing to re-request.
        |
        | Named, never inline: `ThrottleRequests` keys guests on `domain|ip` with
        | no route in the hash, so every inline limit in the app shares one counter.
        */
        RateLimiter::for('family-link', fn (Request $request) => [
            Limit::perMinute(3)->by(
                'pair:'.(string) $request->user()?->getKey().'|'.(string) $request->input('student_uuid'),
            ),
            Limit::perHour(20)->by('user:'.(string) $request->user()?->getKey()),
        ]);

        // Contact verification. Keyed by user as well as IP: sending codes costs
        // money at the provider, and one account looping the endpoint should not
        // be able to spend the whole office's allowance.
        RateLimiter::for('contact-verification', function (Request $request): array {
            $limits = [
                Limit::perMinute(5)->by('ip:'.$request->ip()),
                Limit::perHour(10)->by('user:'.(string) $request->user()?->getKey()),
            ];

            /*
            | ⛔ AND PER TARGET (security scan 2026-10-10, F28): codes issued for
            | one number across many accounts and addresses land in one bucket.
            | Only when the request NAMES a number — the confirm route shares this
            | limiter and carries none, and a constant `contact:` key would be one
            | bucket for every account on the platform.
            */
            if ($request->filled('contact_value')) {
                $written = (string) $request->input('contact_value');
                // The number as it is dialled: «+974-33…» and «0097433…» are one phone.
                $contact = str_contains($written, '@')
                    ? null
                    : PhoneNumber::toE164($written, (string) config('notifications.default_country_code'));

                $limits[] = Limit::perHour(10)->by('contact:'.($contact ?? Str::lower((string) preg_replace('/\s+/', '', $written))));
            }

            return $limits;
        });

        // Changing the public profile URL. Keyed by account, not IP: the
        // endpoint answers "is this slug taken?" as a side effect of validating,
        // so an unthrottled one is a way to enumerate the namespace. Ten an hour
        // is far more than anyone renames themselves and far too few to walk a
        // dictionary with.
        RateLimiter::for('profile-slug', fn (Request $request) => [
            Limit::perMinute(5)->by('user:'.(string) $request->user()?->getKey()),
            Limit::perHour(10)->by('user:'.(string) $request->user()?->getKey()),
        ]);

        /*
        | Data-rights requests (spec 013).
        |
        | ⚠️ KEYED ON THE ACCOUNT, NEVER ON THE ADDRESS. A family behind one home
        | router shares an address, and a guardian may hold several children — so
        | an IP limit here refuses the second child because the first one's request
        | was already made. That is the population this whole phase exists to
        | protect, refused by its own guard.
        |
        | Deliberately narrow all the same: each accepted request queues a job that
        | assembles everything the platform knows about one person, and the
        | download route carries this limiter too — the file is the widest single
        | object in the product.
        */
        RateLimiter::for('data-rights', fn (Request $request) => [
            Limit::perMinute(6)->by('user:'.(string) $request->user()?->getKey()),
            Limit::perDay(30)->by('user:'.(string) $request->user()?->getKey()),
        ]);

        // Playback grants. Keyed by user, not IP: a classroom behind one NAT is
        // many legitimate viewers, and the grant is already scoped to one account.
        // Generous because a viewer opening a course renews once a minute.
        RateLimiter::for('playback', fn (Request $request) => Limit::perMinute(60)
            ->by('user:'.(string) $request->user()?->getKey()));

        /*
        | The bytes of a chat picture or voice note (`/chat-media/{message}`).
        |
        | ⚠️ ITS OWN COUNTER, NOT `public`'S. The route is unauthenticated (an
        | `<img>` carries no bearer token), so it is keyed by IP — and a thread
        | shows every picture on its page at once, so on `public`'s 60 a minute a
        | chatty thread spent a visitor's marketplace budget and was answered 429
        | itself, and every picture became «تعذّر تحميل الصورة.» (review of #278).
        | A classroom behind one address is many readers of the same room, hence
        | the generous ceiling; the signature, fifteen minutes long and minted
        | only for an admitted reader, is what guards the bytes.
        */
        RateLimiter::for('chat-media', fn (Request $request) => Limit::perMinute(600)
            ->by('chat-media:'.$request->ip()));

        /*
        | A course's «حصة تجريبية» for guests (spec 040): the descriptor and the
        | stream redirect, per IP, in a bucket of their own — sharing `public`
        | would let video reloads eat the marketplace pages' budget. The routes
        | also drop the `api` group's floor, as `/chat-media` does. The number is
        | a platform setting; the SSR branch is a safety net, since the page
        | fetches the descriptor from the browser.
        */
        RateLimiter::for('trial-playback', fn (Request $request) => self::isOwnServerRender($request)
            ? Limit::perMinute(self::SSR_PER_MINUTE)->by('trial-ssr:'.$request->ip())
            : Limit::perMinute(max(1, (int) PlatformSettings::get('media.trial_requests_per_minute')))
                ->by('trial:'.$request->ip()));

        /*
        | Provider webhooks.
        |
        | ⚠️ TWO KEYS, NOT ONE. The provider comes from the ROUTE, and the
        | network address beside it — the shape `auth` (ip + email) and `billing`
        | (user + ip) already use. Keyed by provider alone, the bucket is one
        | counter for the entire planet: an attacker drains it, the real provider
        | is answered 429, and everyone who paid stays withheld until the nightly
        | sweep — the worst case the spec names.
        |
        | ⚠️ AND THE AUTHENTICATED SHAPE MUST NOT BE COPIED HERE. This route has
        | no user, so `by('user:'.$request->user()?->getKey())` collapses to the
        | constant `'user:'` — one bucket for everybody.
        |
        | Generous on purpose: a gateway recovering from its own outage sends its
        | backlog in one burst, and that burst is the moment refusing it hurts
        | most.
        */
        RateLimiter::for('webhook', fn (Request $request) => [
            Limit::perMinute(120)->by('ip:'.$request->ip()),
            // A route that names no provider would share one bucket with every stranger.
            ...($request->route('provider') === null ? [] : [Limit::perMinute(300)->by('provider:'.$request->route('provider'))]),
        ]);

        // Two-factor setup and challenge. By account as well as IP: the challenge
        // is a six-digit code, so a per-IP limit alone leaves it brute-forceable
        // from a botnet.
        RateLimiter::for('two-factor', fn (Request $request) => [
            Limit::perMinute(5)->by('ip:'.$request->ip()),
            // ⛔ THE ACCOUNT, NEVER A FIELD THE CALLER WRITES (security scan
            // 2026-10-10, F16). Every route on this limiter is behind `auth:sanctum`
            // and none of them validates `challenge` — a fresh random one per try
            // was a fresh bucket per try. The unauthenticated challenge has its own
            // limiter (`two-factor-challenge`) that reads the account server-side.
            Limit::perMinute(5)->by('user:'.(string) $request->user()?->getKey()),
        ]);

        /*
        | The second half of a sign-in — its own limiter, because the one above
        | cannot see the thing that matters here.
        |
        | ⛔ A PER-CHALLENGE KEY IS A KEY THE ATTACKER MINTS. Whoever is guessing
        | already holds the password, so a spent challenge is replaced by signing
        | in again, and a per-IP key is a key a botnet rotates. What neither can
        | change is WHOSE account the challenge belongs to — so the ceiling is per
        | account, read from the challenge itself, and an hourly one beside it:
        | five a minute alone is still seven thousand guesses a day.
        |
        | ⚠️ AN UNRESOLVED CHALLENGE KEYS BY ADDRESS, NEVER BY A CONSTANT. `user:`
        | with nothing after it is one bucket for everybody — the exact defect
        | `panel-handoff` below exists to undo.
        */
        RateLimiter::for('two-factor-challenge', function (Request $request) {
            $userId = TwoFactorChallenges::user((string) $request->input('challenge'))?->getKey();
            $account = $userId !== null ? 'user:'.$userId : 'ip:'.$request->ip();

            return [
                Limit::perMinute(5)->by('ip:'.$request->ip()),
                Limit::perMinute(5)->by('challenge:'.(string) $request->input('challenge')),
                Limit::perMinute(5)->by('account-minute:'.$account),
                Limit::perHour(20)->by('account-hour:'.$account),
            ];
        });

        /*
        | Minting the one-use ticket into `/admin`.
        |
        | ⛔ IT SHARED `auth` UNTIL 2026-09-23, AND `auth`'S SECOND KEY IS
        | `email:` + A FIELD THIS REQUEST NEVER CARRIES — so every caller on the
        | platform landed in the one bucket `email:`, and five presses by any
        | student in a minute answered 429 to every staff member on their way to
        | the panel. The route is behind `auth:sanctum`, so the account is always
        | known and is the whole key.
        */
        RateLimiter::for('panel-handoff', fn (Request $request) => Limit::perMinute(5)
            ->by('user:'.(string) $request->user()?->getKey()));

        // Changing the password — a guess at the CURRENT one per try. Behind
        // `auth:sanctum`, so the account is always known and is the key; the
        // address beside it caps one machine working through several stolen
        // tokens. Never `throttle:auth`: its `email:` key is empty here.
        RateLimiter::for('change-password', fn (Request $request) => [
            Limit::perMinute(5)->by('user:'.(string) $request->user()?->getKey()),
            Limit::perMinute(20)->by('ip:'.$request->ip()),
        ]);

        // Session writes: booking, cancelling, issuing a join ticket. By user for
        // the same reason as playback — a school behind one address is many
        // legitimate students racing for the same seats.
        RateLimiter::for('sessions', fn (Request $request) => Limit::perMinute(60)
            ->by('user:'.(string) $request->user()?->getKey()));

        /*
        | Cohort writes: joining, asking to transfer, approving, assigning
        | sessions (spec 021).
        |
        | ⚠️ REGISTERED AHEAD OF ITS ROUTES, WHICH ARRIVE WITH US3. A named
        | limiter costs nothing until something carries its name, and the
        | alternative is what the file's own docblock is about: an inline
        | `throttle:20,1` written in a hurry on the first cohort route shares one
        | bucket with every other inline limit on the platform, and the strictest
        | one wins.
        |
        | By account, like `sessions` above and for the same reason: a class
        | choosing their group from one school address is many legitimate people.
        */
        RateLimiter::for('cohort-write', fn (Request $request) => Limit::perMinute(20)
            ->by('user:'.(string) $request->user()?->getKey()));

        // The presence heartbeat. One participant sends two a minute; the ceiling
        // leaves room for several rooms and reconnection storms without leaving
        // the endpoint open. It is a write on every call, so it is not unlimited.
        RateLimiter::for('presence', fn (Request $request) => Limit::perMinute(240)
            ->by('user:'.(string) $request->user()?->getKey()));

        // Settlement writes: asking for a rate, approving one, closing a period,
        // recording a payout. Tight because none of them is a thing anyone does
        // repeatedly — a teacher asks for a new rate once a month, and an admin
        // closes a period once a period. Keyed by user: these all require
        // authentication, and an office behind one address is many admins.
        RateLimiter::for('settlement-write', fn (Request $request) => Limit::perMinute(20)
            ->by('user:'.(string) $request->user()?->getKey()));

        // Billing writes: buying credits, recording a consent, adjusting credits,
        // moving a limit, opening an exam window, switching the mode.
        //
        // Keyed by USER, and that is the whole point of not reusing `auth` here.
        // The `auth` limiter's second bucket is `by('email:'.$request->input('email'))`,
        // and a billing write carries no `email` field — so the key collapses to
        // the constant string 'email:', one bucket for the entire platform. An
        // attacker looping POST /billing/consents would stop every student on the
        // site from buying anything.
        RateLimiter::for('billing', fn (Request $request) => [
            Limit::perMinute(30)->by('user:'.(string) $request->user()?->getKey()),
            Limit::perMinute(60)->by('ip:'.$request->ip()),
        ]);

        /*
         * Store writes (spec 011 · US1): saving a product, buying one, advancing
         * a shipment.
         *
         * Keyed by USER for the reason the `billing` limiter above spells out —
         * `auth`'s second bucket is `by('email:'.$request->input('email'))`, and
         * a purchase carries no `email` field, so its key collapses to the
         * constant `'email:'`: one five-per-minute bucket for every write on the
         * platform, drainable by a single account. The IP bucket is the second
         * line, and it is looser because a school buying from one address is many
         * students.
         */
        RateLimiter::for('store-write', fn (Request $request) => [
            Limit::perMinute(30)->by('user:'.(string) $request->user()?->getKey()),
            Limit::perMinute(60)->by('ip:'.$request->ip()),
        ]);

        /*
         * Applying a coupon code (spec 011 · FR-016).
         *
         * ⚠️ THE TIGHTEST LIMITER IN THIS FILE, because it is the only route
         * whose whole purpose is to be GUESSED AT: a code is a short string, the
         * answer says whether it exists, and the reward is somebody else's
         * discount. Ten a minute is generous for a person typing one code and
         * useless for a script walking a keyspace.
         *
         * Both buckets, and the IP one is the narrower of the two here rather
         * than the wider: an attacker with one address and a thousand accounts is
         * the shape this endpoint attracts.
         */
        // On the purchase routes too, where only a request that carries a code spends
        // from it: a guess costs the same whichever door it is tried at.
        RateLimiter::for('coupon', fn (Request $request) => $request->filled('coupon_code') || $request->filled('code') ? [
            Limit::perMinute(10)->by('user:'.(string) $request->user()?->getKey()),
            Limit::perMinute(20)->by('ip:'.$request->ip()),
        ] : Limit::none());

        // Anyone may report a leak, but one address may not bury the queue.
        RateLimiter::for('breach-report', fn (Request $request) => [
            Limit::perHour(5)->by('ip:'.$request->ip()),
            Limit::perDay(15)->by('ip-day:'.$request->ip()),
        ]);

        // Course authoring: creating, renaming, reordering, publishing, deleting.
        // Looser than the settlement writes because this is the opposite kind of
        // work — a teacher building a unit saves dozens of times in an hour, and
        // a limit that interrupts that is a limit that loses their text. Keyed by
        // user: a school authoring from one address is many teachers.
        RateLimiter::for('authoring', fn (Request $request) => Limit::perMinute(60)
            ->by('user:'.(string) $request->user()?->getKey()));

        /*
         * Upload tickets. Tighter than authoring because each one reserves a row
         * AND, for a primary, deletes the file that was there — so a loop over
         * this endpoint is a loop over someone's stored work, not over writes to
         * a title. The contract named this limiter as existing; it did not, and
         * the ticket route carried no limit at all.
         */
        // Receipts stay on the disk for good, and a day's honest use is a handful.
        RateLimiter::for('receipt', fn (Request $request) => Limit::perDay(30)
            ->by('receipt:'.(string) $request->user()?->getKey()));
        RateLimiter::for('upload', fn (Request $request) => Limit::perMinute(20)
            ->by('user:'.(string) $request->user()?->getKey()));

        /*
         * The whiteboard (spec 039). Autosave writes a page 1.5 s after drawing
         * stops and the edit lock beats every 5 s, per open tab — about 52 a
         * minute for one tab at full speed, so three tabs fit under 240.
         * Files: opening a board fetches every page's background at once, up to
         * the 300-page ceiling, so the floor is generous and keyed by user.
         */
        RateLimiter::for('whiteboard-autosave', fn (Request $request) => Limit::perMinute(240)
            ->by('user:'.(string) $request->user()?->getKey()));
        // Opening a board is two reads, and each can carry every page.
        RateLimiter::for('whiteboard-open', fn (Request $request) => Limit::perMinute(180)
            ->by('whiteboard-open:'.(string) $request->user()?->getKey()));
        RateLimiter::for('whiteboard-files', fn (Request $request) => Limit::perMinute(600)
            ->by('user:'.(string) $request->user()?->getKey()));

        /*
         * A school book (spec 041). PDF.js fetches it in ranges, a request per
         * chunk as the reader scrolls a 50 MB book, so the floor is generous and
         * keyed by user — the route drops the `api` group's own limiter.
         */
        RateLimiter::for('books-files', fn (Request $request) => Limit::perMinute(600)
            ->by('user:'.(string) $request->user()?->getKey()));

        /*
         * Self-generated practice exams (spec 008, FR-026). Keyed by user and NOT
         * by ip, which matters more here than anywhere else in this file: the
         * people hitting it are students, and students sit in classrooms behind
         * one address. An ip key would let one bored student in the back row lock
         * their entire class out of practising. Each request costs a bank query
         * plus a written attempt with a row per question, so the ceiling is low.
         */
        RateLimiter::for('practice', fn (Request $request) => Limit::perMinute(10)
            ->by('user:'.(string) $request->user()?->getKey()));

        /*
         * Adaptive practice, one question at a time (spec 012 · US1).
         *
         * ⚠️ ITS OWN BUCKET, NOT `practice`. A named limiter is one counter per
         * user, so reusing `practice` here would make a twenty-question session
         * — twenty writes by design — spend the whole allowance for STARTING
         * anything, and cut the student off in the middle of the tenth question.
         * That is the shared-counter effect inline limits are banned for in this
         * file, reached again under a name.
         *
         * Sixty a minute is one answer a second: far above a person reading a
         * question, far below a script walking the bank.
         */
        RateLimiter::for('adaptive-step', fn (Request $request) => Limit::perMinute(60)
            ->by('user:'.(string) $request->user()?->getKey()));

        /*
         * Study-room writes (spec 012 · US3): creating a room, joining one,
         * answering inside one.
         *
         * Ten a minute, an order of magnitude below `adaptive-step`, because
         * each of these costs a broadcast to everyone else in the room — the
         * cost is not this caller's alone. Keyed by user for the reason
         * `practice` is: the callers are students, and students sit in
         * classrooms behind one address.
         */
        RateLimiter::for('study-room-write', fn (Request $request) => Limit::perMinute(10)
            ->by('user:'.(string) $request->user()?->getKey()));

        /*
         * Gamification writes (spec 009, NFR-014): redeeming a reward, starting
         * and ending a focus session. Keyed by user for the same reason as
         * `practice` — the callers are students, and students sit in classrooms
         * behind one address.
         */
        RateLimiter::for('gamification-write', fn (Request $request) => Limit::perMinute(20)
            ->by('user:'.(string) $request->user()?->getKey()));

        /*
         * Reading a leaderboard.
         *
         * ⚠️ A READ WITH A LIMIT ON IT, WHICH NFR-014 DID NOT ASK FOR. It is the
         * one endpoint in this phase that is worth enumerating: the scope key
         * names a lesson, a course, a teacher, a subject or a grade, so an
         * unthrottled board is a walk of the whole space collecting who is active
         * where. Everything else here is either a write or already scoped to the
         * caller's own row. Generous — a student refreshing their board is the
         * behaviour the feature exists for.
         */
        RateLimiter::for('gamification-board', fn (Request $request) => Limit::perMinute(60)
            ->by('user:'.(string) $request->user()?->getKey()));

        /*
         * Chat writes (spec 010): opening a conversation, posting a message.
         *
         * ⚠️ THE CEILING IS A SETTING AND NOT A LITERAL — the only limiter in this
         * file that reads one. It is the number a spam wave moves, and
         * `PlatformSettings` answers from `rememberForever`, so the cost is a
         * cache hit rather than a query on every write.
         *
         * Keyed by user, not ip, for the reason `practice` is: the callers are
         * students, and students sit in classrooms behind one address.
         */
        RateLimiter::for('chat-write', fn (Request $request) => Limit::perMinute(
            CommunitySettings::maxMessagesPerMinute()
        )->by('user:'.(string) $request->user()?->getKey()));

        /*
         * Reporting abusive content (spec 010, FR-024).
         *
         * ⚠️ A SEPARATE BUCKET FROM `chat-write`, AND THAT SEPARATION IS THE WHOLE
         * POINT OF NAMING IT. Somebody throttled for writing must still be able to
         * report what is being written at them — share one counter and the loudest
         * participant in a room silences the complaint about themselves. Tight in
         * its own right: a report opens a moderation row, and a loop over it is a
         * way to bury the queue the teacher reads.
         */
        /*
         * Opening a private conversation with a teacher (2026-09-28).
         *
         * ⚠️ ITS OWN BUCKET, ON TOP OF `chat-write`. Since the public course page
         * and the teacher page carry «تواصل مع المدرّس», this request reaches
         * teachers who never heard of the sender — thirty a minute, `chat-write`'s
         * ceiling, would let one account open threads with thirty teachers a
         * minute and three hundred an evening. Five a minute is a person comparing
         * teachers; twenty an hour and forty a day is still more than anybody
         * shopping for a tutor writes. Keyed by user: the callers are students.
         *
         * ⚠️ THE ONE EXEMPTION IS THE TEACHER-SIDE START, AND IT IS NAMED BY THE
         * REQUEST, NOT BY THE ACCOUNT (security review of #276). «راسِل» beside a
         * new class of sixty is sixty first messages in an evening, and every one
         * of them names a `student` the policy has already confined to the
         * teacher's OWN enrolled students — a teacher can open a thread with
         * nobody else — so this bucket would guard nothing there and block a real
         * evening's work. A teaching account that names NO student is asking to be
         * the student itself, which the policy now refuses; it is counted like
         * everybody else, so probing that refusal costs the same as any other.
         */
        RateLimiter::for('conversation-start', function (Request $request) {
            $user = $request->user();

            if ($user instanceof User && $request->filled('student') && $user->teachesOnPlatform()) {
                return Limit::none();
            }

            $key = (string) $user?->getKey();

            return [
                Limit::perMinute(5)->by('user:'.$key),
                Limit::perHour(20)->by('user-hour:'.$key),
                Limit::perDay(40)->by('user-day:'.$key),
            ];
        });

        RateLimiter::for('chat-report', fn (Request $request) => Limit::perMinute(10)
            ->by('user:'.(string) $request->user()?->getKey()));

        /*
         * Broadcast channel authorisation (spec 010, NFR-014).
         *
         * ⚠️ A READ, LIMITED, BECAUSE IT IS AN AUTHENTICATED ORACLE. Every
         * subscription attempt names a channel, and the difference between 200
         * and 403 is an answer about a conversation the caller does not hold —
         * cheap to loop, and the one endpoint on the platform whose whole job is
         * to say yes or no about somebody else's row.
         *
         * Generous all the same: one browser tab resubscribes on every reconnect,
         * and a phone moving between networks reconnects often.
         */
        RateLimiter::for('broadcast-auth', fn (Request $request) => Limit::perMinute(60)
            ->by('user:'.(string) $request->user()?->getKey()));

        /*
         * Moderation writes (spec 010, FR-021): hiding a message, banning and
         * lifting a ban. Tight because none of them is repeated work, and every
         * one appends a row to an audit log that is never deleted from.
         */
        RateLimiter::for('moderation-write', fn (Request $request) => Limit::perMinute(20)
            ->by('user:'.(string) $request->user()?->getKey()));

        /*
         * Publishing an announcement (spec 010, FR-048).
         *
         * ⚠️ THE TIGHTEST LIMIT IN THIS FILE, AND IT GUARDS OUR REPUTATION RATHER
         * THAN OUR CPU. One publish fans out to every student in scope through the
         * notification centre — for an urgent one, past quiet hours and past
         * digesting. A teacher who can publish sixty times a minute is a teacher
         * who can make three hundred families mute the channel that also carries
         * the attendance alert.
         */
        RateLimiter::for('announcement-publish', fn (Request $request) => Limit::perMinute(6)
            ->by('user:'.(string) $request->user()?->getKey()));

        /*
         * Report-card rendering and download (spec 010, FR-039).
         *
         * ⚠️ BY THE MINUTE AND BY THE DAY, the shape `data-rights` uses, because
         * this is the other endpoint in the product that queues a document
         * assembling everything about one student. A per-minute limit alone lets a
         * patient loop spend the whole day's render budget.
         *
         * Keyed on the account, never the address: a guardian may hold several
         * children and a family shares one router, so an ip limit refuses the
         * second child because the first one's card was fetched.
         */
        RateLimiter::for('report-card-render', fn (Request $request) => [
            Limit::perMinute(6)->by('user:'.(string) $request->user()?->getKey()),
            Limit::perDay(60)->by('user:'.(string) $request->user()?->getKey()),
        ]);
    }

    /**
     * Map a model to its factory class.
     *
     * @param  class-string<Model>  $model
     * @return class-string<Factory<Model>>
     */
    private function guessFactoryName(string $model): string
    {
        $factory = preg_match('/^App\\\\Modules\\\\(\w+)\\\\Models\\\\(\w+)$/', $model, $matches) === 1
            ? "Database\\Factories\\Modules\\{$matches[1]}\\{$matches[2]}Factory"
            : 'Database\\Factories\\'.class_basename($model).'Factory';

        if (! is_subclass_of($factory, Factory::class)) {
            throw new RuntimeException("No factory found for model [{$model}] (looked for [{$factory}]).");
        }

        return $factory;
    }
}
