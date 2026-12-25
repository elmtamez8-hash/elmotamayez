import { cleanup, fireEvent, render, screen, waitFor } from "@testing-library/react";
import { afterEach, describe, expect, it, vi } from "vitest";

const post = vi.fn();
const list = vi.fn();

vi.mock("@/lib/api", async (original) => ({
  ...(await original<typeof import("@/lib/api")>()),
  api: { post: (...args: unknown[]) => post(...args) },
}));
vi.mock("@/lib/assistants", () => ({ assistants: { list: () => list() } }));
vi.mock("@/lib/viewer-time-zone", () => ({ useViewerTimeZone: () => "Asia/Qatar" }));

const { ApiError } = await import("@/lib/api");
const { TransferCourse } = await import("./TransferCourse");

const team = (...names: string[]) => ({
  data: [],
  meta: { teachers_count: names.length, teachers: names.map((name) => ({ uuid: `u-${name}`, name })) },
});

afterEach(() => {
  cleanup();
  vi.clearAllMocks();
});

async function choose(onMoved = vi.fn()) {
  list.mockResolvedValue(team("أحمد", "منى"));
  render(<TransferCourse courseUuid="c-1" teacher={{ uuid: "u-أحمد", name: "أحمد" }} onMoved={onMoved} />);
  fireEvent.change(await screen.findByLabelText("المدرّس الجديد"), { target: { value: "u-منى" } });
  fireEvent.click(screen.getByRole("button", { name: "انقل الكورس" }));
  expect(post).not.toHaveBeenCalled();
  fireEvent.click(screen.getByRole("button", { name: "أكّد نقل الكورس" }));
  return onMoved;
}

describe("«نقل الكورس»", () => {
  it("offers nothing where one teacher teaches", async () => {
    list.mockResolvedValue(team("أحمد"));
    const { container } = render(<TransferCourse courseUuid="c-1" teacher={{ uuid: "u-أحمد", name: "أحمد" }} onMoved={vi.fn()} />);
    await waitFor(() => expect(list).toHaveBeenCalled());
    expect(container.textContent).toBe("");
  });

  it("asks twice, then hands the course over", async () => {
    post.mockResolvedValue({});
    const onMoved = await choose();
    expect(screen.getByText(/محادثات الطلاب مع المدرّس السابق تبقى عنده/)).toBeTruthy();
    await waitFor(() => expect(onMoved).toHaveBeenCalled());
    expect(post).toHaveBeenCalledWith("/courses/c-1/transfer", { teacher: "u-منى" });
  });

  it("names the lessons and requests that hold it back", async () => {
    post.mockRejectedValue(
      new ApiError("لا يمكن نقل الكورس الآن", 422, {
        message: "لا يمكن نقل الكورس الآن",
        code: "course_has_live_work",
        sessions: [{ uuid: "s-1", title: "حصة الجبر", starts_at: "2027-01-10T15:00:00Z" }],
        sessions_count: 3,
        pending_requests: 2,
      }),
    );
    const onMoved = await choose();
    expect(await screen.findByText(/حصة الجبر/)).toBeTruthy();
    expect(screen.getByText("وحصص أخرى: 2")).toBeTruthy();
    expect(screen.getByText("طلبات حصص خاصة تنتظر الرد: 2")).toBeTruthy();
    expect(onMoved).not.toHaveBeenCalled();
  });
});
