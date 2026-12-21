import type { Metadata } from "next";

// The page is a client component, so its tab title lives here (see route-titles.test.ts).
export const metadata: Metadata = { title: "درّب نفسك" };

export default function PracticeLayout({ children }: { children: React.ReactNode }) {
  return children;
}
