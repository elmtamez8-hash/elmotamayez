import type { Metadata } from "next";

// The page is a client component, so its tab title lives here (see route-titles.test.ts).
export const metadata: Metadata = { title: "دفتر أخطائي" };

export default function MistakesLayout({ children }: { children: React.ReactNode }) {
  return children;
}
