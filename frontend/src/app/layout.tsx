import type { Metadata } from "next";
import localFont from "next/font/local";
import "./globals.css";
import { Toaster } from "sonner";
import { StaleChunkRecovery } from "@/components/app/StaleChunkRecovery";
import { AuthProvider } from "@/lib/auth-context";
import { PlatformProvider } from "@/lib/platform-context";
import { platformIdentity, platformName } from "@/lib/platform";
import { siteUrl } from "@/lib/site";

// The files are in the tree: `next/font/google` fetched them on every BUILD, and a
// bad answer from Google failed three CI runs in one day and could fail a deploy.
// Google's own split and weights, so nothing looks different. Only the last family
// carries a fallback — an earlier one would take Latin letters before Cairo does.
const cairoArabic = localFont({
  src: [
    { path: "./fonts/cairo-arabic.woff2", weight: "400" },
    { path: "./fonts/cairo-arabic.woff2", weight: "600" },
    { path: "./fonts/cairo-arabic.woff2", weight: "700" },
  ],
  variable: "--font-cairo-arabic",
  display: "swap",
  adjustFontFallback: false,
  declarations: [
    {
      prop: "unicode-range",
      value:
        "U+0600-06FF, U+0750-077F, U+0870-0891, U+0897-08E1, U+08E3-08FF, U+200C-200E, U+2010-2011, U+204F, U+2E41, U+FB50-FDFF, U+FE70-FE74, U+FE76-FEFC, U+102E0-102FB, U+10E60-10E7E, U+10EC2-10EC7, U+10EC9-10EEE, U+10EF0-10EFF, U+1EE00-1EE03, U+1EE05-1EE1F, U+1EE21-1EE22, U+1EE24, U+1EE27, U+1EE29-1EE32, U+1EE34-1EE37, U+1EE39, U+1EE3B, U+1EE42, U+1EE47, U+1EE49, U+1EE4B, U+1EE4D-1EE4F, U+1EE51-1EE52, U+1EE54, U+1EE57, U+1EE59, U+1EE5B, U+1EE5D, U+1EE5F, U+1EE61-1EE62, U+1EE64, U+1EE67-1EE6A, U+1EE6C-1EE72, U+1EE74-1EE77, U+1EE79-1EE7C, U+1EE7E, U+1EE80-1EE89, U+1EE8B-1EE9B, U+1EEA1-1EEA3, U+1EEA5-1EEA9, U+1EEAB-1EEBB, U+1EEF0-1EEF1",
    },
  ],
});

const cairoLatinExt = localFont({
  src: [
    { path: "./fonts/cairo-latin-ext.woff2", weight: "400" },
    { path: "./fonts/cairo-latin-ext.woff2", weight: "600" },
    { path: "./fonts/cairo-latin-ext.woff2", weight: "700" },
  ],
  variable: "--font-cairo-latin-ext",
  display: "swap",
  adjustFontFallback: false,
  preload: false,
  declarations: [
    {
      prop: "unicode-range",
      value:
        "U+0100-02BA, U+02BD-02C5, U+02C7-02CC, U+02CE-02D7, U+02DD-02FF, U+0304, U+0308, U+0329, U+1D00-1DBF, U+1E00-1E9F, U+1EF2-1EFF, U+2020, U+20A0-20AB, U+20AD-20C4, U+2113, U+2C60-2C7F, U+A720-A7FF",
    },
  ],
});

const cairo = localFont({
  src: [
    { path: "./fonts/cairo-latin.woff2", weight: "400" },
    { path: "./fonts/cairo-latin.woff2", weight: "600" },
    { path: "./fonts/cairo-latin.woff2", weight: "700" },
  ],
  variable: "--font-cairo",
  display: "swap",
  declarations: [
    {
      prop: "unicode-range",
      value:
        "U+0000-00FF, U+0131, U+0152-0153, U+02BB-02BC, U+02C6, U+02DA, U+02DC, U+0304, U+0308, U+0329, U+2000-206F, U+20AC, U+2122, U+2191, U+2193, U+2212, U+2215, U+FEFF, U+FFFD",
    },
  ],
});

/*
 * ⚠️ `generateMetadata` AND NOT A CONSTANT, because the name is a row now. A
 * `const metadata` is evaluated once when the module is loaded, so it would
 * freeze whatever the name was at BUILD time — which is the whole defect this
 * change exists to remove, moved one layer down.
 *
 * Next dedupes the fetch with the one in the layout body below, so reading it in
 * both places costs one request.
 */
export async function generateMetadata(): Promise<Metadata> {
  const name = await platformName();

  return {
    title: {
      default: `${name} — دروس خصوصية مباشرة ومسجّلة`,
      template: `%s | ${name}`,
    },
    description:
      "منصة عربية تربط الطلاب بأفضل المدرّسين لحصص خصوصية فردية وجماعية، مباشرة ومسجّلة، مع نظام تقييم ودرجة ثقة لكل مدرّس.",
    /*
     * ⚠️ A DEFAULT SHARE CARD FOR EVERY PAGE THAT NAMES NONE. A link pasted into
     * a chat app with no `og:image` renders as a grey strip. Next does not
     * deep-merge `openGraph`, so a page that declares its own (the home page, a
     * teacher, a course, an article) names its image itself; this covers the
     * rest. Absolute, because a crawler resolves nothing relative.
     */
    openGraph: {
      siteName: name,
      type: "website",
      locale: "ar_QA",
      images: [{ url: siteUrl("/marketplace/banner-about.webp") }],
    },
  };
}

// Runs before paint so the saved choice wins over the OS preference without a
// flash of the wrong theme (FR-010). It has to live in the ROOT layout, not in a
// route group: a group-level script leaves every page outside that group — the
// whole authenticated panel — flashing light before it can read localStorage.
const THEME_SCRIPT = `
(function () {
  try {
    var saved = localStorage.getItem('theme');
    var system = window.matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light';
    document.documentElement.dataset.theme = saved || system;
  } catch (e) {
    document.documentElement.dataset.theme = 'light';
  }
})();
`;

/**
 * The one root layout. Before 002 there were two competing ones — `(public)` in
 * Arabic RTL and `(app)` in English LTR — which is why a user crossed a language
 * boundary by logging in. Direction, language, font and theme are declared here
 * once (FR-001, FR-002, FR-021); route groups below add only their own chrome.
 */
export default async function RootLayout({
  children,
}: {
  children: React.ReactNode;
}) {
  /*
    ⚠️ ONE FETCH FOR THE WHOLE TREE. The name is read by the sidebar, the public
    header, the footer and every wordmark's `aria-label`; the support number is
    read by the floating button on every page in the product — all of them client
    islands — so both are resolved once here and handed down through a context. A
    fetch inside each of those would be one request per component per page for
    two strings that change once a year.
  */
  const identity = await platformIdentity();

  return (
    <html lang="ar" dir="rtl" className={`${cairoArabic.variable} ${cairoLatinExt.variable} ${cairo.variable}`} suppressHydrationWarning>
      <head>
        <script dangerouslySetInnerHTML={{ __html: THEME_SCRIPT }} />
      </head>
      <body className="min-h-screen bg-surface font-sans text-ink antialiased">
        <a
          href="#main"
          className="sr-only focus:not-sr-only focus:absolute focus:top-4 focus:z-50 focus:rounded-lg focus:bg-primary focus:px-4 focus:py-2 focus:text-white focus:start-4"
        >
          تخطَّ إلى المحتوى الرئيسي
        </a>
        {/*
          ⚠️ THE AUTH CONTEXT IS ROOT-LEVEL, NOT `(app)`-LEVEL, and the bug it
          fixes is the same one 002 fixed for direction and font. Mounted inside
          the panel group, the marketplace had no idea who was signed in — so a
          student, whose sign-in destination IS the marketplace, landed on a
          header that still said "sign in" and offered no way into the product
          they had just been admitted to.
        */}
        {/* A tab that outlived a deploy reloads once instead of breaking — `lib/stale-chunk.ts`. */}
        <StaleChunkRecovery />
        <PlatformProvider name={identity.name} supportWhatsapp={identity.supportWhatsapp}>
          <AuthProvider>{children}</AuthProvider>
        </PlatformProvider>

        {/*
          ⚠️ THE ROOT LAYOUT, SO ONE TOASTER SERVES BOTH SHELLS. `(public)` and
          `(app)` are nested layouts over this one — a Toaster in each would put
          two of them on any transition between the marketplace and the panel,
          and the second would silently swallow the first's queue.

          `dir` is inherited from `<html dir="rtl">`, and `theme="system"` lets it
          follow the pre-paint theme script rather than carrying a colour of its
          own — the palette rule in this repo is that colours come from `@theme`,
          and a library that hard-codes white would be the one exception on the
          page.
        */}
        <Toaster
          position="top-center"
          closeButton
          // Arabic for a screen reader: the default is «Notifications alt+T»,
          // spoken in English on an Arabic-only product (QA run, 2026-10-29).
          customAriaLabel="التنبيهات"
          /*
           * ⚠️ NO `richColors` AND NO `theme` PROP — the palette is OURS. Sonner's
           * own colours are hard-coded hexes that know nothing about
           * `prefers-color-scheme` here, and this repo's rule is that every colour
           * comes from `@theme` in `globals.css`. Pointing its three variables at
           * our tokens makes the toast follow the pre-paint theme script for free,
           * in both directions, with no second definition to keep in step.
           */
          toastOptions={{
            // Sonner paints the second line #3f3f3f whatever the theme: dark grey on
            // our dark surface. `!` because its stylesheet is unlayered.
            classNames: { description: "text-ink-muted!" },
            closeButtonAriaLabel: "إغلاق التنبيه",
            style: {
              background: "var(--color-surface-raised)",
              color: "var(--color-ink)",
              border: "1px solid var(--color-line)",
            },
          }}
        />
      </body>
    </html>
  );
}
