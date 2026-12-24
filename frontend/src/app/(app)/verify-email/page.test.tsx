import { cleanup, render, screen, waitFor } from "@testing-library/react";
import { afterEach, describe, expect, it, vi } from "vitest";

import { ApiError } from "@/lib/api";

import VerifyEmailPage from "./page";

const params = new URLSearchParams("id=7&hash=abc&expires=99&signature=sig");
const post = vi.fn();
let user: { email: string } | null = null;
const refreshUser = vi.fn(async () => {});

vi.mock("next/navigation", () => ({
  useRouter: () => ({ push: vi.fn() }),
  useSearchParams: () => params,
}));

vi.mock("@/lib/auth-context", () => ({
  useAuth: () => ({ user, loading: false, logout: vi.fn(), refreshUser }),
}));

vi.mock("@/lib/api", async (importOriginal) => {
  const real = await importOriginal<typeof import("@/lib/api")>();
  return { ...real, api: { ...real.api, post: (...args: unknown[]) => post(...args) } };
});

afterEach(() => {
  cleanup();
  post.mockReset();
  user = null;
});

describe("VerifyEmailPage", () => {
  it("confirms nothing for a visitor, and brings them back after signing in", () => {
    render(<VerifyEmailPage />);

    expect(post).not.toHaveBeenCalled();
    expect(screen.getByRole("link", { name: "تسجيل الدخول" }).getAttribute("href")).toBe(
      `/login?next=${encodeURIComponent(`/verify-email?${params}`)}`,
    );
    expect(screen.getByRole("link", { name: "عيّن كلمة مرور جديدة" }).getAttribute("href")).toBe("/forgot-password");
  });

  it("sends the link's own signed parameters once signed in", async () => {
    user = { email: "mona@example.test" };
    post.mockResolvedValue({});
    render(<VerifyEmailPage />);

    await waitFor(() => expect(screen.getByText("تم تأكيد بريدك الإلكتروني")).toBeTruthy());
    expect(post).toHaveBeenCalledTimes(1);
    expect(post).toHaveBeenCalledWith("/auth/email/verify/7/abc?expires=99&signature=sig");
    expect(refreshUser).toHaveBeenCalled();
  });

  it.each([
    [403, "هذا الرابط لحسابٍ آخر"],
    [422, "رابط التأكيد غير صالح أو انتهت مدّته"],
  ])("explains a %i", async (status, title) => {
    user = { email: "mona@example.test" };
    post.mockRejectedValue(new ApiError("x", status, null));
    render(<VerifyEmailPage />);

    await waitFor(() => expect(screen.getByText(title)).toBeTruthy());
  });
});
