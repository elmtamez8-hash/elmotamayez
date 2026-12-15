import type { NextConfig } from "next";

const nextConfig: NextConfig = {
  /*
    ⚠️ REQUIRED BY `docker/frontend.Dockerfile`, WHICH HAS ALWAYS COPIED
    `.next/standalone` — a directory Next does not emit without this line. The
    image build failed at the COPY with no hint that a config key was the cause,
    so the whole frontend was undeployable and nothing said so until somebody
    tried. Standalone is also what makes the runner image small: it traces the
    modules actually imported instead of shipping `node_modules`.
  */
  output: "standalone",

  // No `X-Powered-By: Next.js` on every response: it tells a scanner which
  // framework (and so which advisories) to try, and tells a user nothing.
  poweredByHeader: false,

  // The Next.js dev badge defaults to bottom-left. On an RTL page that is the
  // inline-end corner, which is exactly where the WhatsApp and back-to-top
  // buttons sit — so it overlapped them and read as part of the product.
  // Dev-only either way; compile and runtime errors still surface.
  devIndicators: false,

  /*
    `/_next/image` went out `public, max-age=60, must-revalidate` on production
    (measured 2026-12-10) — Next's default `minimumCacheTTL` — so a visitor's
    browser re-asked for every marketplace picture a minute later. Every source
    is a fixed file under /public (see the sharp note in docs/gotchas/deploy-ops.md),
    so a day is safe, and it is the same day nginx gives those files themselves.
    ⚠️ Next has no invalidation: REPLACING a picture means giving it a new name.
    The optimised copies live in `.next/cache/images`, a volume in
    docker-compose.prod.yml, so a deploy no longer re-runs sharp for each one.

    ⚠️ AND BECAUSE THAT VOLUME OUTLIVES EVERY DEPLOY, WHAT MAY BE WRITTEN INTO IT
    IS CLOSED HERE. Left open, Next 15 accepts any `q` from 1 to 100 and any local
    `url` WITH its query string, and each (url, w, q, type) is its own file — so
    `/_next/image?url=/marketplace/hero-study.webp?v=1,2,3…` writes a new file per
    request, bounded only by Next's default disk cap: half the free disk at boot,
    on the disk MySQL shares. Every `next/image` src in src/ is a
    `/marketplace/*.webp` with no `quality` prop (so 75), so anything else is
    refused with a 400 before sharp runs, and the cache is capped at 200 MB
    (LRU) on top. A new picture outside /marketplace needs its folder added here.
  */
  images: {
    minimumCacheTTL: 86400,
    qualities: [75],
    localPatterns: [{ pathname: "/marketplace/**", search: "" }],
    maximumDiskCacheSize: 200_000_000,
  },

  /*
    ⚠️ `/API/v1/platform` WAS A 500 ON PRODUCTION WHILE `/api/v1/platform` WAS A
    200 (measured 2026-09-26), and it was this line's absence.

    Next compiles `headers`/`redirects`/`rewrites` sources case-INSENSITIVELY by
    default. nginx's `location ^~ /api` is case-sensitive, so every other casing
    fell through to Next, matched `/api/:path*` below anyway, and was proxied to
    the destination — which is baked at BUILD time, where `API_ORIGIN` is unset,
    so it is `http://localhost:8000` inside the container: nothing listens, and
    the proxy error is a 500. `/STORAGE/…` did the same.

    Case-sensitive, a casing nobody links to matches no rewrite and no page, and
    gets the ordinary 404. It affects ONLY these three custom-route lists (see
    `buildCustomRoute` in next's `router-utils/filesystem.js`); page routing is
    case-sensitive already.
  */
  experimental: {
    caseSensitiveRoutes: true,
  },

  /*
    The video page that used to live at its own route.

    Its removal is deliberate — a screen that did not know an item's type offered
    to upload a video for an article — but a teacher's open tab, bookmark or back
    button still points at it, and the answer they got was Next's 404. The uuids
    in the old path are exactly what the authoring surface needs to open the same
    item, so the address can be translated rather than mourned.

    Not permanent: a 308 is cached by the browser and by every proxy in front of
    it, and this route may be wanted again one day for something else.
  */
  /*
    ⚠️ ONE HEADER, AND WITHOUT IT THE WHOLE OF US2 IS SILENTLY INERT.

    The service worker is compiled by Next and served from `/_next/static/…`, and
    a worker may by default only control paths BENEATH its own script. So
    `register(..., { scope: "/" })` is refused unless the script's response says
    the wider scope is allowed — and the failure is the quiet kind: with the
    default scope the registration succeeds, DevTools shows an active worker, no
    error appears anywhere, and nothing is ever cached while no push notification
    is ever delivered. Read the registered scope in
    DevTools › Application › Service Workers rather than trusting it resolved.

    It reaches the browser in production too: `docker/nginx.prod.conf` proxies
    `/` — `/_next/static` included — straight to Next rather than serving those
    files itself, so this response header is not stripped on the way out.

    ⚠️ AND NO `Referrer-Policy` IS ADDED HERE, DELIBERATELY. Next's own PWA guide
    suggests `no-referrer`, and copying it would break EVERY VIDEO FOR EVERY
    STUDENT: the Bunny pull zone answers 403 to a request that carries no
    `Referer` header, however correct its signature — measured against a live zone
    on 2026-08-18, where the same URL was 200 with any referrer at all and 403
    with none. The framework default, `strict-origin-when-cross-origin`, sends the
    origin and is what currently keeps playback alive.
  */
  async headers() {
    return [
      {
        source: "/_next/static/:path*",
        headers: [{ key: "Service-Worker-Allowed", value: "/" }],
      },
    ];
  },

  async redirects() {
    return [
      {
        source: "/manage/courses/:course/lessons/:lesson",
        destination: "/manage/courses/:course/content?lesson=:lesson",
        permanent: false,
      },
    ];
  },

  /*
    ⚠️ THE TARGET IS AN ENV VAR WITH THE DEV VALUE AS ITS DEFAULT, and the reason
    is server-side rendering. In production nginx answers `/api` before the
    request ever reaches Next, so the browser never uses these — but Next itself
    does: `signup/teacher` and `signup/parent/children` are prerendered by
    FETCHING the API, from inside the container, where `localhost:8000` is the
    frontend's own port and nothing is listening. The build then fails with
    `TypeError: fetch failed … ECONNREFUSED` and names no cause.
  */
  async rewrites() {
    const origin = process.env.API_ORIGIN ?? "http://localhost:8000";

    return [
      {
        source: "/api/:path*",
        destination: `${origin}/api/:path*`,
      },
      {
        // Uploaded media (payment receipts) is served from the backend's public
        // disk as a relative /storage URL; behind nginx in production both live
        // on one host, so only dev needs the proxy.
        source: "/storage/:path*",
        destination: `${origin}/storage/:path*`,
      },
      {
        // The sitemap INDEX. Next serves the chunks at `/sitemap/{id}.xml` and
        // nothing at `/sitemap.xml` (a 404 on production); the index lives in
        // `app/sitemap-index.xml/route.ts` — why not at this path is written there.
        source: "/sitemap.xml",
        destination: "/sitemap-index.xml",
      },
    ];
  },
};

export default nextConfig;
