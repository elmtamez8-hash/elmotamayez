import type { Metadata } from "next";

import { SiteFooter } from "@/components/marketplace/SiteFooter";
import { SiteHeader } from "@/components/marketplace/SiteHeader";

// A link posted somewhere public must not end up in a search result.
export const metadata: Metadata = {
  title: "دعوة إلى كورس",
  robots: { index: false, follow: false },
};

// No `<main>`: `AuthShell` carries it, as in `invitations/`.
export default function JoinLayout({ children }: { children: React.ReactNode }) {
  return (
    <>
      <SiteHeader />
      {children}
      <SiteFooter />
    </>
  );
}
