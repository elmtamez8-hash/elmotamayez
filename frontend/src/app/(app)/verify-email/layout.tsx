import type { Metadata } from "next";

// The page is a client component, so its title lives here.
export const metadata: Metadata = {
  title: "تأكيد البريد الإلكتروني",
  // Reached only through a signed link from an email: nothing to index.
  robots: { index: false },
};

export default function VerifyEmailLayout({ children }: { children: React.ReactNode }) {
  return children;
}
