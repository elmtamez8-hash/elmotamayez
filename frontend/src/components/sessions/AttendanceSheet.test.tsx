import { act, fireEvent, render, screen } from "@testing-library/react";
import { beforeEach, describe, expect, it, vi } from "vitest";

import { AttendanceSheet } from "./AttendanceSheet";
import type { AttendanceRow } from "@/lib/class-sessions";

/*
| The note box starts from what the teacher already wrote.
|
| It started empty on every visit, and saving from it posted that empty note —
| erasing the remark the guardian's report was about to carry.
*/

const feedback = vi.fn();
const override = vi.fn();

vi.mock("@/lib/class-sessions", async (importOriginal) => ({
  ...(await importOriginal<typeof import("@/lib/class-sessions")>()),
  attendance: {
    list: vi.fn(),
    override: (...args: unknown[]) => override(...args),
    feedback: (...args: unknown[]) => feedback(...args),
  },
}));

const ROW: AttendanceRow = {
  uuid: "att-1",
  status: "present",
  status_label: "حاضر",
  source: "automatic",
  source_label: "آلي",
  auto_status: "present",
  auto_status_label: "حاضر",
  first_joined_at: null,
  stay_seconds: 3000,
  was_overridden: false,
  override_reason: null,
  overridden_at: null,
  made_up_at: null,
  recording_watched_at: null,
  student: { uuid: "stu-1", name: "سارة" },
  feedback: { rating: 4, note: "مشاركة ممتازة" },
};

beforeEach(() => {
  vi.clearAllMocks();
  feedback.mockResolvedValue({ data: [] });
});

describe("a session made up from its recording", () => {
  const MADE_UP: AttendanceRow = {
    ...ROW,
    status_label: "حاضر — شاهد التسجيل",
    source: "recording",
    auto_status: "absent",
    auto_status_label: "غائب",
    stay_seconds: 0,
    made_up_at: "2026-12-20T15:00:00+00:00",
    recording_watched_at: "2026-12-20T15:00:00+00:00",
  };

  it("shows how and what the system first said, not zero minutes in the room", () => {
    render(<AttendanceSheet rows={[MADE_UP]} canOverride sessionUuid="s-1" />);

    expect(screen.getByText("حاضر — شاهد التسجيل")).toBeTruthy();
    expect(screen.getByText("آلياً: غائب")).toBeTruthy();
    expect(screen.queryByText(/مدة البقاء/)).toBeNull();
    expect(screen.queryByText(/شاهد التسجيل لاحقاً/)).toBeNull();
  });

  it("lets the teacher put the absence back, with a reason that says so", async () => {
    override.mockResolvedValue({});
    render(<AttendanceSheet rows={[MADE_UP]} canOverride sessionUuid="s-1" />);

    await act(async () => {
      fireEvent.click(screen.getByRole("button", { name: "إعادة إلى غائب" }));
    });

    expect(override).toHaveBeenCalledWith("att-1", "absent", "لم يعتمد المدرّس التعويض بالتسجيل أو الملف");
  });

  it("offers that to nobody on an ordinary row", () => {
    render(<AttendanceSheet rows={[ROW]} canOverride sessionUuid="s-1" />);

    expect(screen.queryByRole("button", { name: "إعادة إلى غائب" })).toBeNull();
    expect(screen.queryByRole("button", { name: "تحضير يدوي" })).toBeNull();
  });
});

describe("the teacher's remark", () => {
  it("opens with the saved note and re-sends it untouched, never a rating", async () => {
    render(<AttendanceSheet rows={[ROW]} canOverride={false} sessionUuid="s-1" />);

    expect((screen.getByLabelText("ملاحظة المدرّس") as HTMLInputElement).value).toBe("مشاركة ممتازة");

    await act(async () => {
      fireEvent.click(screen.getByRole("button", { name: "حفظ الملاحظة" }));
    });

    expect(feedback).toHaveBeenCalledWith("s-1", [{ student_uuid: "stu-1", note: "مشاركة ممتازة" }]);
  });

  it("sends the teacher's edit once they type one", async () => {
    render(<AttendanceSheet rows={[ROW]} canOverride={false} sessionUuid="s-1" />);

    fireEvent.change(screen.getByLabelText("ملاحظة المدرّس"), { target: { value: "تحسّن واضح" } });

    await act(async () => {
      fireEvent.click(screen.getByRole("button", { name: "حفظ الملاحظة" }));
    });

    expect(feedback).toHaveBeenCalledWith("s-1", [{ student_uuid: "stu-1", note: "تحسّن واضح" }]);
  });
});
