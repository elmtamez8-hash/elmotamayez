<?php

declare(strict_types=1);

use App\Modules\Schools\Support\SchoolBookFiles;

/*
| Two config files that answered production the way they answer a laptop.
|
| ⛔ `/docs` (Scribe) was public: `add_routes` was `true` with no middleware and
| nginx routed `/docs` to PHP, so the full endpoint map — every route, parameter
| and response shape, plus the OpenAPI and Postman exports — was one
| unauthenticated GET away.
|
| ⚠️ CORS allowed `http://localhost:3000` and `127.0.0.1:3000` WITH credentials
| in every environment, on `admin/*` and `horizon/*` as well as the API.
|
| Both are decided when the config file is evaluated (routes are registered
| once at boot, and `config:cache` bakes the answer in), so that is where they
| are asserted: the file, evaluated as a server with each APP_ENV would evaluate
| it. The nginx half is read from the file that ships, the way
| `RouteReachabilityTest` reads it.
*/

/**
 * `env()` reads `$_SERVER` first, then `$_ENV`, then `getenv()`; every variable
 * named is set in all three and put back afterwards, so nothing leaks into the
 * next test. A null value means «not set at all».
 *
 * @param  array<string, string|null>  $variables
 * @return array<string, mixed>
 */
function configFileUnder(string $file, array $variables): array
{
    $saved = [];

    foreach ($variables as $name => $value) {
        $saved[$name] = [$_SERVER[$name] ?? null, $_ENV[$name] ?? null, getenv($name)];
        unset($_SERVER[$name], $_ENV[$name]);
        putenv($name);

        if ($value !== null) {
            $_SERVER[$name] = $_ENV[$name] = $value;
            putenv($name.'='.$value);
        }
    }

    try {
        return require config_path($file);
    } finally {
        foreach ($saved as $name => [$server, $env, $put]) {
            unset($_SERVER[$name], $_ENV[$name]);
            putenv($name);

            if ($server !== null) {
                $_SERVER[$name] = $server;
            }

            if ($env !== null) {
                $_ENV[$name] = $env;
            }

            if ($put !== false) {
                putenv($name.'='.$put);
            }
        }
    }
}

it('registers no docs route in production', function (): void {
    expect(configFileUnder('scribe.php', ['APP_ENV' => 'production'])['laravel']['add_routes'])->toBeFalse();
});

it('registers no docs route when APP_ENV is not set at all', function (): void {
    expect(configFileUnder('scribe.php', ['APP_ENV' => null])['laravel']['add_routes'])->toBeFalse();
});

it('keeps the docs for local development', function (): void {
    expect(configFileUnder('scribe.php', ['APP_ENV' => 'local'])['laravel']['add_routes'])->toBeTrue();
});

it('no longer routes /docs to PHP in the production nginx config', function (): void {
    $config = (string) file_get_contents(base_path('../docker/nginx.prod.conf'));

    expect($config)->toContain('location ^~ /api')
        ->and(preg_match('#^\s*location\s+(?:\^~\s+)?/docs#m', $config))->toBe(0);
});

it('never hands PHP the client Host or forwarding headers on the public site', function (): void {
    // Security scan 2026-10-10, F4: a forged Host poisoned the cached marketplace image urls.
    $config = (string) file_get_contents(base_path('../docker/nginx.prod.conf'));

    preg_match_all('#^\s*location\s[^\n]*fastcgi_pass[^\n]*$#m', $config, $matches);

    expect($matches[0])->toHaveCount(8);

    foreach ($matches[0] as $line) {
        expect($line)->toContain('fastcgi_param HTTP_HOST $php_host;')
            ->toContain('fastcgi_param HTTP_X_FORWARDED_FOR $remote_addr;')
            ->toContain('fastcgi_param HTTP_X_FORWARDED_HOST $php_host;');
    }
});

it('lets a stranger spool a large body to disk on the upload route alone', function (): void {
    // Security scan 2026-12-22, F65: nginx stores the body before PHP checks anything.
    $config = (string) file_get_contents(base_path('../docker/nginx.prod.conf'));
    $megabytes = fn (string $size): float => (float) $size * ['k' => 1 / 1024, 'm' => 1, 'g' => 1024][substr($size, -1)];

    // Everything the public server says outside a location.
    $public = explode('listen 443 ssl;', $config)[1];
    preg_match('#^    client_max_body_size (\S+);#m', $public, $default);

    preg_match_all('#^\s*location \^~ (\S+)\s*\{([^\n]*fastcgi_pass[^\n]*)$#m', $public, $locations, PREG_SET_ORDER);
    $limits = [];

    foreach ($locations as [, $path, $body]) {
        expect($body)->toContain('limit_conn client_');
        $limits[$path] = preg_match('#client_max_body_size (\S+);#', $body, $size) === 1 ? $megabytes($size[1]) : $megabytes($default[1]);
    }

    $upload = $limits['/api/v1/media/upload/'];
    unset($limits['/api/v1/media/upload/']);

    expect($megabytes($default[1]))->toBeLessThanOrEqual(1.0)
        ->and(max($limits))->toBeLessThanOrEqual(56.0)
        // What the product accepts still fits: audio, receipts, a whiteboard page, a school book.
        ->and($upload)->toBeGreaterThanOrEqual(config('media.max_audio_size_bytes') / 1048576)
        ->and($limits['/api'])->toBeGreaterThan(10.0)
        ->and($limits['/api'])->toBeGreaterThan(config('whiteboard.max_scene_bytes') * 2 / 1048576 + 0.0625)
        ->and($limits['/livewire'])->toBeGreaterThan(SchoolBookFiles::MAX_BYTES / 1048576);
});

it('limits the rate of every path that opens a session, and has no csrf-cookie route', function (): void {
    // Security scan 2026-12-22, F2.
    $config = (string) file_get_contents(base_path('../docker/nginx.prod.conf'));

    foreach (['admin', 'horizon', 'livewire', 'panel'] as $path) {
        expect($config)->toMatch('#^\s*location \^~ /'.$path.'\s*\{[^\n]*limit_req zone=session_pages #m');
    }

    $this->get('/sanctum/csrf-cookie')->assertNotFound();
});

it('allows no localhost origin in production', function (): void {
    $cors = configFileUnder('cors.php', ['APP_ENV' => 'production', 'FRONTEND_URL' => null]);

    expect($cors['allowed_origins'])->toBe([]);
});

it('allows exactly the configured frontend in production', function (): void {
    $cors = configFileUnder('cors.php', ['APP_ENV' => 'production', 'FRONTEND_URL' => 'https://app.example.test']);

    expect($cors['allowed_origins'])->toBe(['https://app.example.test']);
});

it('keeps the localhost origins for local development', function (): void {
    $cors = configFileUnder('cors.php', ['APP_ENV' => 'local', 'FRONTEND_URL' => 'http://localhost:3000']);

    expect($cors['allowed_origins'])->toBe(['http://localhost:3000', 'http://127.0.0.1:3000']);
});

it('answers cross-origin for the API only, never for the session panels', function (): void {
    $paths = configFileUnder('cors.php', ['APP_ENV' => 'local'])['paths'];

    expect($paths)->toContain('api/*')
        ->and($paths)->not->toContain('admin/*')
        ->and($paths)->not->toContain('horizon/*');
});

it('keeps redis sessions off the server that holds the queue', function (): void {
    // Security scan 2026-12-22, F2: any anonymous request opens a session.
    $compose = (string) file_get_contents(base_path('../docker/docker-compose.prod.yml'));
    preg_match('#^  redis-session:\n(.*?)(?=^  \S|^\S)#ms', $compose, $service);

    expect(configFileUnder('session.php', ['SESSION_DRIVER' => 'redis', 'SESSION_CONNECTION' => null])['connection'])->toBe('session')
        ->and(configFileUnder('session.php', ['SESSION_DRIVER' => 'redis', 'SESSION_CONNECTION' => ''])['connection'])->toBe('session')
        // The database driver reads the same key as a database connection.
        ->and(configFileUnder('session.php', ['SESSION_DRIVER' => 'database', 'SESSION_CONNECTION' => null])['connection'])->toBeNull()
        ->and(configFileUnder('database.php', ['REDIS_HOST' => 'redis', 'REDIS_SESSION_HOST' => 'redis-session'])['redis']['session']['host'])->toBe('redis-session')
        ->and(configFileUnder('database.php', ['REDIS_HOST' => 'redis', 'REDIS_SESSION_HOST' => null])['redis']['session']['host'])->toBe('redis')
        ->and($service[1] ?? '')->toContain('--maxmemory 128mb --maxmemory-policy allkeys-lru')
        ->and($compose)->toContain('--maxmemory 1gb --maxmemory-policy noeviction')
        // Every container that reads or ends a web session.
        ->and(substr_count($compose, 'REDIS_SESSION_HOST: redis-session'))->toBe(3)
        // Started before the backend container that needs it is swapped in.
        ->and((string) file_get_contents(base_path('../scripts/deploy.sh')))->toContain('up -d mysql redis redis-session');
});
