import type { Metadata } from "next";

// The page is a client component, so its tab title lives here (see route-titles.test.ts).
export const metadata: Metadata = { title: "كشف التقديرات" };

export default function ReportCardsLayout({ children }: { children: React.ReactNode }) {
  return children;
}
