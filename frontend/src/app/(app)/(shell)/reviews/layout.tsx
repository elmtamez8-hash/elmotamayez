import type { Metadata } from "next";

// The page is a client component, so its tab title lives here (see route-titles.test.ts).
export const metadata: Metadata = { title: "التقييمات الدورية" };

export default function ReviewsLayout({ children }: { children: React.ReactNode }) {
  return children;
}
