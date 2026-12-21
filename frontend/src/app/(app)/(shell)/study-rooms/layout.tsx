import type { Metadata } from "next";

// The page is a client component, so its tab title lives here (see route-titles.test.ts).
export const metadata: Metadata = { title: "غرف المذاكرة" };

export default function StudyRoomsLayout({ children }: { children: React.ReactNode }) {
  return children;
}
