import { act, fireEvent, render, screen } from "@testing-library/react";
import { beforeEach, describe, expect, it, vi } from "vitest";

/*
| بنكُ الأسئلة يقرؤه المساعدُ (`bank.view`) ولا يكتبُ فيه: «سؤال جديد» و«استيراد
| من ملف» يسألانِ `questions.manage`، وقد أخرجَها ٠٠٨ من دورِ المساعد. فالزرّانِ
| يغيبانِ عنه بدلَ أن يفتحا صفحةً يرفضُها الخادمُ عندَ أوّلِ طلب.
*/
const questions = vi.fn();
const place = vi.fn();

vi.mock("@/lib/bank", async (importOriginal) => ({
  ...(await importOriginal<typeof import("@/lib/bank")>()),
  bank: {
    questions: (filters: unknown) => questions(filters),
    concepts: () => Promise.resolve({ data: [] }),
    place: (...args: unknown[]) => place(...args),
  },
}));
vi.mock("@/components/bank/QuestionPlacement", () => ({
  NO_PLACEMENT: { course: "", lesson: "" },
  QuestionPlacement: ({ onChange }: { onChange: (value: unknown) => void }) => (
    <button onClick={() => onChange({ course: "c-1", lesson: "l-1" })}>اختر المكان</button>
  ),
}));
vi.mock("@/components/bank/ConceptManager", () => ({ ConceptManager: () => <p>إدارة الأفكار</p> }));

let mockUser: { permissions: string[] } = { permissions: ["bank.view", "questions.manage"] };

vi.mock("@/lib/auth-context", () => ({ useAuth: () => ({ user: mockUser }) }));

const { default: BankPage } = await import("./page");

beforeEach(() => {
  vi.clearAllMocks();
  vi.useFakeTimers({ shouldAdvanceTime: true });
  questions.mockResolvedValue({ data: [] });
  mockUser = { permissions: ["bank.view", "questions.manage"] };
});

async function open() {
  render(<BankPage />);
  // The list is fetched behind a 300ms debounce.
  await act(async () => {
    await vi.advanceTimersByTimeAsync(400);
  });
}

describe("the bank's write doors", () => {
  it("are offered to a reader who may write", async () => {
    await open();

    expect(screen.getByRole("link", { name: "سؤال جديد" })).toBeTruthy();
    expect(screen.getAllByRole("link", { name: "استيراد من ملف" }).length).toBeGreaterThan(0);
    expect(screen.getByText("إدارة الأفكار")).toBeTruthy();
  });

  it("are absent — header and empty state both — for a reader of the bank only", async () => {
    mockUser = { permissions: ["bank.view"] };
    await open();

    expect(screen.queryByRole("link", { name: "سؤال جديد" })).toBeNull();
    expect(screen.queryByRole("link", { name: "استيراد من ملف" })).toBeNull();
    expect(screen.queryByText("إدارة الأفكار")).toBeNull();
  });
});

describe("a bank larger than one page", () => {
  const row = (uuid: string) => ({
    uuid,
    type: "mcq",
    difficulty: "easy",
    bloom_level: "remember",
    is_active: true,
    content: `سؤال ${uuid}`,
    points: 1,
  });

  it("walks to the next page, and starts over when the filter changes", async () => {
    questions.mockResolvedValue({ data: [row("q-1")], meta: { total: 30, current_page: 1, last_page: 2 } });
    await open();

    const settle = () => act(async () => void (await vi.advanceTimersByTimeAsync(400)));

    fireEvent.click(screen.getByRole("button", { name: "التالي" }));
    await settle();
    expect(questions).toHaveBeenLastCalledWith(expect.objectContaining({ page: 2 }));

    fireEvent.click(screen.getByRole("button", { name: "الأسئلة بلا درس" }));
    await settle();
    expect(questions).toHaveBeenLastCalledWith(expect.objectContaining({ page: 1, loose: "1" }));
  });

  it("ties the whole page to one lesson", async () => {
    questions.mockResolvedValue({ data: [row("q-1"), row("q-2")] });
    place.mockResolvedValue({ data: { placed: 2 } });
    await open();

    fireEvent.click(screen.getByRole("button", { name: "حدِّد كل أسئلة الصفحة" }));
    fireEvent.click(screen.getByRole("button", { name: "اختر المكان" }));
    await act(async () => void fireEvent.click(screen.getByRole("button", { name: "اربط المحدَّد" })));

    expect(place).toHaveBeenCalledWith(["q-1", "q-2"], "c-1", "l-1");
  });
});
