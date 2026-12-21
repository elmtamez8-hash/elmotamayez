import type { Metadata } from "next";

// The page is a client component, so its tab title lives here (see route-titles.test.ts).
export const metadata: Metadata = { title: "طلبات تأجيل الحصص" };

export default function RescheduleRequestsLayout({ children }: { children: React.ReactNode }) {
  return children;
}
