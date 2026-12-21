import type { Metadata } from "next";

// The page is a client component, so its tab title lives here (see route-titles.test.ts).
export const metadata: Metadata = { title: "لوحة الصدارة" };

export default function LeaderboardLayout({ children }: { children: React.ReactNode }) {
  return children;
}
