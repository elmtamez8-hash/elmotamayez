<?php

declare(strict_types=1);

/*
| The cache headers the production nginx puts on what Next serves, read from the
| file that ships (the way `RouteReachabilityTest` reads it) and evaluated the
| way nginx evaluates a `map`: exact keys first, then the regexes in order.
|
| ⚠️ Measured on production 2026-12-10, before this change: every file under
| `frontend/public` — 14 MB of whiteboard fonts, the MathLive fonts, the brand
| icons, the marketplace pictures — went out `private, no-cache, max-age=0,
| must-revalidate` with `cf-cache-status: BYPASS`, because `location /` stamps
| the DOCUMENT rule on everything it proxies. And `/_next/image` went out
| `public, max-age=60`, Next's default.
|
| ⛔ The document rule itself must not move: HTML and RSC stay `private, no-cache`
| (an open tab after a deploy names chunks the new build deleted — see the map's
| comment in the conf), and `/whiteboard/{board}` is a PAGE that shares a prefix
| with the whiteboard's font folder.
*/

/**
 * Every `map <source> $<name> { … }` block in the conf, as [source, entries].
 *
 * @return array<string, array{source: string, entries: list<array{0: string, 1: string}>}>
 */
function nginxMaps(string $config): array
{
    preg_match_all('#^map\s+(\S+)\s+\$(\w+)\s*\{(.*?)^\}#ms', $config, $blocks, PREG_SET_ORDER);

    $maps = [];

    foreach ($blocks as [, $source, $name, $body]) {
        preg_match_all('#^\s*("(?:[^"\\\\]|\\\\.)*"|[^\s"\#]\S*)\s+("(?:[^"\\\\]|\\\\.)*"|\S+?)\s*;#m', $body, $lines, PREG_SET_ORDER);

        $maps[$name] = [
            'source' => trim($source, '"'),
            'entries' => array_map(
                fn (array $line): array => [trim($line[1], '"'), trim($line[2], '"')],
                $lines,
            ),
        ];
    }

    return $maps;
}

/**
 * The value nginx gives `$name` for a request with these variables.
 *
 * @param  array<string, array{source: string, entries: list<array{0: string, 1: string}>}>  $maps
 * @param  array<string, string>  $request
 */
function nginxVariable(array $maps, string $name, array $request): string
{
    if (array_key_exists($name, $request)) {
        return $request[$name];
    }

    $map = $maps[$name] ?? throw new RuntimeException("no map defines \${$name}");

    $interpolate = fn (string $text, array $own): string => (string) preg_replace_callback(
        '#\$(\w+)#',
        fn (array $m): string => $own[$m[1]] ?? nginxVariable($maps, $m[1], $request),
        $text,
    );

    $key = $interpolate($map['source'], []);
    $default = '';

    foreach ($map['entries'] as [$pattern, $value]) {
        if ($pattern === 'default') {
            $default = $value;
        } elseif ($pattern === $key) {
            return $interpolate($value, []);
        }
    }

    foreach ($map['entries'] as [$pattern, $value]) {
        if (! str_starts_with($pattern, '~')) {
            continue;
        }

        $insensitive = str_starts_with($pattern, '~*');
        $regex = '#'.str_replace('#', '\#', substr($pattern, $insensitive ? 2 : 1)).'#'.($insensitive ? 'i' : '');

        if (preg_match($regex, $key, $captures) === 1) {
            return $interpolate($value, array_filter($captures, 'is_string', ARRAY_FILTER_USE_KEY));
        }
    }

    return $interpolate($default, []);
}

/** The body of the first `server { … }` block whose `listen` line says this port. */
function nginxServerBlock(string $config, string $listen): string
{
    foreach (preg_split('#^server\s*\{#m', $config) ?: [] as $block) {
        if (preg_match('#^\s*listen\s+'.preg_quote($listen, '#').'[\s;]#m', $block) === 1) {
            return $block;
        }
    }

    throw new RuntimeException("no server block listens on {$listen}");
}

const DOCUMENT_CACHE = 'private, no-cache, max-age=0, must-revalidate';
const IMMUTABLE_CACHE = 'public, max-age=31536000, immutable';
const PUBLIC_FILE_CACHE = 'public, max-age=86400, must-revalidate';

/**
 * The Cache-Control nginx sends for a response `location /` proxied from Next,
 * given the RAW request line (`$request_uri`, which is what Next receives).
 */
function frontendCacheControl(string $requestUri, string $upstreamStatus = '200'): string
{
    $config = (string) file_get_contents(base_path('../docker/nginx.prod.conf'));
    $frontend = nginxServerBlock($config, '443');

    preg_match('#^\s*location\s+/\s*\{(.*?)^\s*\}#ms', $frontend, $location);
    preg_match('#set\s+\$next_document_cache_control\s+"([^"]*)"#', $location[1] ?? '', $document);

    return nginxVariable(nginxMaps($config), 'next_frontend_cache_control', [
        'request_uri' => $requestUri,
        'upstream_status' => $upstreamStatus,
        'next_document_cache_control' => $document[1] ?? '',
    ]);
}

it('keeps every page and RSC payload private and revalidated', function (string $uri): void {
    expect(frontendCacheControl($uri))->toBe(DOCUMENT_CACHE);
})->with([
    '/',
    '/courses',
    '/login',
    '/whiteboard/0f8c2a4e-6b1d-4c3e-9a7f-2d5b8e1c4a90',
    '/whiteboard/fonts',
    '/brand',
    '/marketplace',
    '/teachers/some-teacher',
    // Decoded, these are `/brand/icon-192.png` — nginx's `$uri` — while Next answers
    // them with a board PAGE (measured on production: 200 text/html).
    '/whiteboard/..%2Fbrand%2Ficon-192.png',
    '/whiteboard/x%2F..%2F..%2Fbrand%2Ficon-192.png',
    '/whiteboard/../brand/icon-192.png',
    '/brand/%2E%2E/whiteboard/board.png',
    '/brand/./icon-192.png',
    '/brand//icon-192.png',
]);

it('caches a content-hashed whiteboard font for a year', function (): void {
    expect(frontendCacheControl('/excalidraw/fonts/Excalifont/Excalifont-Regular-349fac6ca4700ffec595a7150a0d1e1d.woff2'))
        ->toBe(IMMUTABLE_CACHE);
});

it('caches an unhashed public file for a day and revalidates it after', function (string $uri): void {
    expect(frontendCacheControl($uri))->toBe(PUBLIC_FILE_CACHE);
})->with([
    '/excalidraw/fonts/Virgil/Virgil-Regular.woff2',
    '/excalidraw/fonts/Nunito/Nunito-Regular-XRXI3I6Li01BKofiOc5wtlZ2di8HDIkhdTA3j6zbXWjgevT5.woff2',
    '/mathlive/fonts/KaTeX_Main-Regular.woff2',
    '/whiteboard/fonts/cairo-arabic.woff2',
    '/whiteboard/library/starter.json',
    '/whiteboard/sounds/drum-roll.ogg',
    '/brand/icon-192.png',
    '/marketplace/banner-courses.webp',
    '/certificate-templates/classic.webp',
    '/sounds/message.wav',
]);

it('names an asset rule only for files that exist under frontend/public', function (): void {
    $public = base_path('../frontend/public');

    // `excalidraw/` is absent here: `copy-excalidraw-fonts.mjs` writes it at predev/prebuild and it is gitignored.
    foreach (['/mathlive/fonts/KaTeX_Main-Regular.woff2', '/whiteboard/library/starter.json', '/brand/icon-192.png', '/marketplace/banner-courses.webp', '/sounds/message.wav'] as $file) {
        expect(is_file($public.$file))->toBeTrue($file);
    }
});

it('gives every real file in those folders a public tier, and nothing else there', function (): void {
    $public = realpath(base_path('../frontend/public'));
    // `excalidraw/fonts` is generated at build time (gitignored), so a clean checkout has no files to walk there.
    $folders = ['mathlive/fonts', 'whiteboard/fonts', 'whiteboard/library', 'whiteboard/sounds', 'brand', 'marketplace', 'certificate-templates', 'sounds'];
    $checked = 0;

    foreach ($folders as $folder) {
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($public.'/'.$folder, FilesystemIterator::SKIP_DOTS));

        foreach ($files as $file) {
            $path = str_replace(DIRECTORY_SEPARATOR, '/', substr((string) $file->getPathname(), strlen((string) $public)));
            $cached = in_array($file->getExtension(), ['woff2', 'png', 'webp', 'ogg', 'wav', 'json'], true);

            expect(frontendCacheControl($path))->toBe(match (true) {
                ! $cached => DOCUMENT_CACHE,
                preg_match('#-[0-9a-f]{32}\.woff2$#', $path) === 1 => IMMUTABLE_CACHE,
                default => PUBLIC_FILE_CACHE,
            }, $path);
            $checked++;
        }
    }

    expect($checked)->toBeGreaterThan(250);
});

it('keeps the tier when the file is asked for with a query string', function (): void {
    expect(frontendCacheControl('/brand/icon-192.png?v=2'))->toBe(PUBLIC_FILE_CACHE)
        ->and(frontendCacheControl('/excalidraw/fonts/Excalifont/Excalifont-Regular-349fac6ca4700ffec595a7150a0d1e1d.woff2?x'))->toBe(IMMUTABLE_CACHE);
});

it('never stamps a public cache on an asset that failed', function (string $status): void {
    expect(frontendCacheControl('/brand/icon-192.png', $status))->toBe(DOCUMENT_CACHE)
        ->and(frontendCacheControl('/excalidraw/fonts/Excalifont/Excalifont-Regular-349fac6ca4700ffec595a7150a0d1e1d.woff2', $status))->toBe(DOCUMENT_CACHE);
})->with(['404', '500', '502', '504', '']);

it('keeps the asset cache through a revalidation, a range and a retried upstream', function (string $status): void {
    expect(frontendCacheControl('/whiteboard/sounds/drum-roll.ogg', $status))->toBe(PUBLIC_FILE_CACHE);
})->with(['304', '206', '502, 200', '502 : 200']);

it('sends no frontend cache header from any location but `location /`', function (): void {
    $config = (string) file_get_contents(base_path('../docker/nginx.prod.conf'));

    // Outside `location /` the document value is never set, so it is empty.
    expect(nginxVariable(nginxMaps($config), 'next_frontend_cache_control', [
        'request_uri' => '/brand/icon-192.png',
        'upstream_status' => '200',
        'next_document_cache_control' => '',
    ]))->toBe('');
});

it('sends the frontend cache header from the server level, never inside a location', function (): void {
    $frontend = nginxServerBlock((string) file_get_contents(base_path('../docker/nginx.prod.conf')), '443');

    expect($frontend)->toContain('add_header Cache-Control $next_frontend_cache_control always;')
        ->not->toContain('add_header Cache-Control $next_document_cache_control always;');
});

it('keeps FastCGI answers in memory on both PHP server blocks', function (string $listen): void {
    $block = nginxServerBlock((string) file_get_contents(base_path('../docker/nginx.prod.conf')), $listen);

    expect($block)->toContain('fastcgi_buffer_size 32k;')
        ->toContain('fastcgi_buffers 16 16k;')
        ->toContain('fastcgi_busy_buffers_size 64k;');
})->with(['443', '8081']);

it('keeps the image optimiser cache across a deploy, writable by the node user', function (): void {
    $compose = (string) file_get_contents(base_path('../docker/docker-compose.prod.yml'));
    $dockerfile = (string) file_get_contents(base_path('../docker/frontend.Dockerfile'));

    preg_match('#^  frontend:\n(.*?)(?=^  \S)#ms', $compose, $frontend);

    expect($frontend[1] ?? '')->toContain('- next-image-cache:/app/.next/cache/images')
        ->and($compose)->toMatch('#^volumes:\n(?:.*\n)*?  next-image-cache:#m')
        ->and($dockerfile)->toContain('mkdir -p .next/cache/images')
        ->toContain('chown -R node:node .next');
});
