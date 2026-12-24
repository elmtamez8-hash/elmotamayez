import { Suspense } from "react";
import { act, fireEvent, render, screen, waitFor } from "@testing-library/react";
import { beforeEach, expect, it, vi } from "vitest";

import { ApiError } from "@/lib/api";
import JoinCoursePage from "./page";

const get = vi.fn();
const post = vi.fn();
const push = vi.fn();
let mockUser: Record<string, unknown> | null = null;

vi.mock("@/lib/api", async (importOriginal) => ({
  ...(await importOriginal<typeof import("@/lib/api")>()),
  api: { get: (path: string) => get(path), post: (path: string) => post(path) },
}));

vi.mock("@/lib/auth-context", async (importOriginal) => ({
  ...(await importOriginal<typeof import("@/lib/auth-context")>()),
  useAuth: () => ({ user: mockUser, loading: false }),
}));

vi.mock("next/navigation", () => ({ useRouter: () => ({ push }) }));

async function open() {
  await act(async () => {
    render(
      <Suspense>
        <JoinCoursePage params={Promise.resolve({ token: "tok" })} />
      </Suspense>,
    );
  });
}

beforeEach(() => {
  vi.clearAllMocks();
  mockUser = null;
  get.mockResolvedValue({ data: { title: "فيزياء", teacher_name: "أحمد" } });
});

it("sends a visitor to sign up or in, and back to this link", async () => {
  await open();

  const next = `next=${encodeURIComponent("/join/tok")}`;
  expect((await screen.findByText("أنشئ حساب طالب")).closest("a")?.getAttribute("href")).toBe(`/signup/student?${next}`);
  expect(screen.getByText("لديّ حساب بالفعل").closest("a")?.getAttribute("href")).toBe(`/login?${next}`);
});

it("enrols a student and opens the course", async () => {
  mockUser = { uuid: "u", platform_role: "student", workspaces: [] };
  post.mockResolvedValue({ course_uuid: "c-1" });
  await open();

  fireEvent.click(await screen.findByRole("button", { name: "سجّل في الكورس" }));

  await waitFor(() => expect(push).toHaveBeenCalledWith("/enrollments/c-1"));
  expect(post).toHaveBeenCalledWith("/course-invites/tok/join");
});

it("offers a guardian no way to enrol themselves", async () => {
  mockUser = { uuid: "u", platform_role: "parent", workspaces: [] };
  await open();

  expect(await screen.findByText(/لحسابات الطلاب/)).toBeTruthy();
  expect(screen.queryByRole("button", { name: "سجّل في الكورس" })).toBeNull();
});

it("tells a dead link from a failed read", async () => {
  get.mockRejectedValueOnce(new ApiError("x", 404, null));
  await open();
  expect(await screen.findByText("هذا الرابط لم يعد يعمل")).toBeTruthy();
});
