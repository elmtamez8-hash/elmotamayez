import type { Metadata } from "next";

import MessagesShell from "./MessagesShell";

// The shell is a client component, which cannot export `metadata`; this server
// layout names the tab and hands the rest to it (see route-titles.test.ts).
export const metadata: Metadata = { title: "الرسائل" };

export default function MessagesLayout({ children }: { children: React.ReactNode }) {
  return <MessagesShell>{children}</MessagesShell>;
}
