import { render, screen, waitFor } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { beforeEach, describe, expect, it, vi } from "vitest";

import type { BoardSummary } from "@/lib/whiteboard/api";

import ManageBoardsPage from "./page";

/**
 * The boards search asks the SERVER. Every keystroke was its own request, and the
 * answers raced each other back: an older, slower one could land last and put the
 * wrong boards under the words the teacher typed.
 */
const boards = vi.hoisted(() => ({ list: vi.fn(), create: vi.fn(), duplicate: vi.fn(), remove: vi.fn() }));
const auth = vi.hoisted(() => ({ user: { permissions: ["lessons.manage"] } }));

vi.mock("@/lib/whiteboard/api", () => ({ boards }));
vi.mock("@/lib/auth-context", () => ({ useAuth: () => auth }));
vi.mock("@/lib/api", async (original) => ({
  ...(await original<typeof import("@/lib/api")>()),
  api: { get: vi.fn().mockResolvedValue({ data: [] }) },
}));

function board(uuid: string, title: string): BoardSummary {
  return {
    uuid,
    title,
    background: "white",
    pages_count: 1,
    max_pages: 300,
    course: null,
    lesson: null,
    owner: { uuid: "u", name: "م" },
    teacher: { uuid: "u", name: "م" },
    updated_at: "2026-12-01T00:00:00Z",
    lock: { held_by: null },
    can: { edit: true, take_lock: true, export: true, delete: false },
  };
}

function deferred<T>() {
  let resolve!: (value: T) => void;
  const promise = new Promise<T>((r) => (resolve = r));
  return { promise, resolve };
}

describe("ManageBoardsPage search", () => {
  beforeEach(() => {
    boards.list.mockReset();
  });

  it("asks once the typing stops, not once per letter", async () => {
    boards.list.mockResolvedValue({ data: [] });
    render(<ManageBoardsPage />);
    await waitFor(() => expect(boards.list).toHaveBeenCalledTimes(1));

    await userEvent.type(screen.getByLabelText("ابحث بالعنوان"), "الكسور");

    await waitFor(() => expect(boards.list).toHaveBeenLastCalledWith({ q: "الكسور" }));
    expect(boards.list).toHaveBeenCalledTimes(2);
  });

  it("keeps the newest answer when an older one lands after it", async () => {
    const first = deferred<{ data: BoardSummary[] }>();
    const second = deferred<{ data: BoardSummary[] }>();
    boards.list.mockReturnValueOnce(first.promise).mockReturnValueOnce(second.promise);
    render(<ManageBoardsPage />);

    await userEvent.type(screen.getByLabelText("ابحث بالعنوان"), "كسور");
    await waitFor(() => expect(boards.list).toHaveBeenCalledTimes(2));

    second.resolve({ data: [board("b-new", "سبّورة الكسور")] });
    expect(await screen.findByText("سبّورة الكسور")).toBeTruthy();

    first.resolve({ data: [board("b-old", "سبّورة قديمة")] });
    await new Promise((r) => setTimeout(r, 20));
    expect(screen.queryByText("سبّورة قديمة")).toBeNull();
    expect(screen.getByText("سبّورة الكسور")).toBeTruthy();
  });

  it("looks again after a copy with the words in the box NOW, not the ones at the click", async () => {
    const timers = vi.spyOn(window, "setTimeout");
    boards.duplicate.mockResolvedValue(undefined);
    boards.list.mockImplementation(({ q }: { q?: string }) =>
      Promise.resolve({ data: q ? [board("b-hit", "سبّورة الكسور")] : [board("b-all", "سبّورة عامة")] }),
    );
    render(<ManageBoardsPage />);

    await userEvent.click(await screen.findByRole("button", { name: "نسخ السبّورة" }));
    const later = timers.mock.calls.find(([, delay]) => delay === 3000)?.[0] as (() => void) | undefined;
    expect(later).toBeTypeOf("function");

    await userEvent.type(screen.getByLabelText("ابحث بالعنوان"), "الكسور");
    expect(await screen.findByText("سبّورة الكسور")).toBeTruthy();

    later!();

    await waitFor(() => expect(boards.list).toHaveBeenLastCalledWith({ q: "الكسور" }));
    await new Promise((r) => setTimeout(r, 20));
    expect(screen.getByText("سبّورة الكسور")).toBeTruthy();
    expect(screen.queryByText("سبّورة عامة")).toBeNull();
    timers.mockRestore();
  });
});
