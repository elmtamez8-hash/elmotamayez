import type { Metadata } from "next";
import { Cairo } from "next/font/google";
import "./globals.css";
import { Toaster } from "sonner";
import { StaleChunkRecovery } from "@/components/app/StaleChunkRecovery";
import { AuthProvider } from "@/lib/auth-context";
import { PlatformProvider } from "@/lib/platform-context";
import { platformIdentity, platformName } from "@/lib/platform";
import { siteUrl } from "@/lib/site";

// Self-hosted by next/font — no runtime request to Google, which would otherwise
// block first paint on the very metric SC-007 measures.
const cairo = Cairo({
  subsets: ["arabic", "latin"],
  weight: ["400", "600", "700"],
  variable: "--font-cairo",
  display: "swap",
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
    <html lang="ar" dir="rtl" className={cairo.variable} suppressHydrationWarning>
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
