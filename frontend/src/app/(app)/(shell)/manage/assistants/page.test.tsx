import { act, fireEvent, render, screen, within } from "@testing-library/react";
import { beforeEach, describe, expect, it, vi } from "vitest";

import AssistantsPage from "./page";
import type { AssistantAssignment } from "@/lib/assistants";

/*
| The team screen after its redesign. What these assert is what the layout must
| not lose: the one door (a LINK to the members screen, never a form here), the
| scope written in words, the editor that opens in place, the withdrawn still
| listed, and an arrival that never makes a long team wait.
*/

const get = vi.fn();
const put = vi.fn();
let permissions: string[] = [];

vi.mock("@/lib/api", () => ({
  api: {
    get: (path: string) => get(path),
    put: (path: string, body: unknown) => put(path, body),
    delete: vi.fn(),
  },
}));

vi.mock("@/lib/auth-context", () => ({
  useAuth: () => ({ user: { permissions } }),
}));

function assignment(overrides: Partial<AssistantAssignment> = {}): AssistantAssignment {
  return {
    uuid: "a1",
    assistant: { uuid: "u1", name: "سارة المصحّحة" },
    workspace: null,
    is_confined: false,
    courses: [],
    revoked_at: null,
    ...overrides,
  };
}

function serve(team: AssistantAssignment[], teachersCount = 1, teachers: { uuid: string; name: string }[] = []) {
  get.mockImplementation((path: string) => {
    if (path === "/manage/assistants") {
      return Promise.resolve({ data: team, meta: { teachers_count: teachersCount, teachers } });
    }
    // ⚠️ The picker reads the TEAM's course list, never the authoring index —
    // any other path is rejected here the way an unexpected read should be.
    if (path === "/manage/assistants/courses") {
      return Promise.resolve({
        data: [
          { uuid: "c1", title: "الرياضيات", status: "published", cover_url: null, teacher: { name: "أحمد" } },
          { uuid: "c2", title: "الفيزياء", status: "draft", cover_url: null, teacher: { name: "هدى" } },
        ],
        meta: { teachers_count: teachersCount },
      });
    }

    if (path === "/manage/assistant-powers") {
      return Promise.resolve({ groups: { grading: false, chat: true, sessions: false, exams: false } });
    }

    return Promise.reject(new Error(`unexpected read ${path}`));
  });
}

async function open() {
  return act(async () => {
    render(<AssistantsPage />);
  });
}

beforeEach(() => {
  vi.clearAllMocks();
});

describe("AssistantsPage", () => {
  it("points the primary action at the members screen, and builds no invite form here", async () => {
    serve([assignment()]);

    await open();

    expect(screen.getByRole("link", { name: "دعوة مساعد" }).getAttribute("href")).toBe("/members?role=assistant-teacher");
    expect(screen.queryByRole("textbox")).toBeNull();
  });

  it("keeps the header while the team loads", async () => {
    get.mockReturnValue(new Promise(() => undefined));

    await open();

    expect(screen.getByText("فريق المساعدين")).toBeDefined();
    expect(screen.getByRole("status", { name: "جارٍ التحميل" })).toBeDefined();
  });

  it("says who is on the team, counted, and what each one works on", async () => {
    serve([
      assignment(),
      assignment({
        uuid: "a2",
        assistant: { uuid: "u2", name: "خالد" },
        is_confined: true,
        courses: [
          { uuid: "c1", title: "الرياضيات" },
          { uuid: "c2", title: "الفيزياء" },
        ],
      }),
    ]);

    await open();

    expect(screen.getByText("مساعدان")).toBeDefined();
    expect(screen.getByText("كل الكورسات")).toBeDefined();
    // After «على» the dual is genitive — «كورسين», never the nominative «كورسان».
    expect(screen.getByText("مقصور على كورسين")).toBeDefined();
    expect(
      within(screen.getByRole("list", { name: "كورسات هذا المساعد" })).getAllByRole("listitem"),
    ).toHaveLength(2);
  });

  it("opens the course editor in place and says so to assistive technology", async () => {
    serve([assignment()]);

    await open();

    const toggle = screen.getByRole("button", { name: /تعديل الكورسات/ });
    expect(toggle.getAttribute("aria-expanded")).toBe("false");
    expect(screen.queryByRole("button", { name: "حفظ النطاق" })).toBeNull();

    fireEvent.click(toggle);

    expect(screen.getByRole("button", { name: /إخفاء الكورسات/ }).getAttribute("aria-expanded")).toBe(
      "true",
    );
    expect(document.getElementById(toggle.getAttribute("aria-controls") ?? "")).not.toBeNull();
    expect(screen.getByRole("button", { name: "حفظ النطاق" })).toBeDefined();
  });

  it("offers the invitation from an empty team, and still lists those who left", async () => {
    serve([assignment({ uuid: "old", assistant: { uuid: "u9", name: "منى" }, revoked_at: "2026-03-01T00:00:00Z" })]);

    await open();

    expect(screen.getByText("لا مساعدين بعد")).toBeDefined();
    expect(screen.getByRole("link", { name: "ادعُ أوّل مساعد" }).getAttribute("href")).toBe("/members?role=assistant-teacher");
    expect(screen.getByText("منى")).toBeDefined();
    expect(screen.getByText("أُنهيت المهمة")).toBeDefined();
  });

  it("staggers the cards without letting a long team arrive late", async () => {
    serve(
      Array.from({ length: 10 }, (_, index) =>
        assignment({ uuid: `a${index}`, assistant: { uuid: `u${index}`, name: `مساعد ${index}` } }),
      ),
    );

    await open();

    const items = screen
      .getAllByRole("listitem")
      .filter((item) => item.classList.contains("banner-rise"));

    expect(items).toHaveLength(10);
    expect(items[0].style.animationDelay).toBe("0ms");
    expect(items[9].style.animationDelay).toBe("270ms");
  });

  it("shows the retry, never the raw failure, when the team cannot be read", async () => {
    get.mockRejectedValue(new Error("SQLSTATE[HY000] boom"));

    await open();

    expect(screen.getByRole("alert")).toBeDefined();
    expect(screen.queryByText(/SQLSTATE/)).toBeNull();
    expect(screen.getByRole("link", { name: "دعوة مساعد" })).toBeDefined();
  });

  it("marks a draft on the card, and names each course's teacher only in an academy", async () => {
    const confined = assignment({
      is_confined: true,
      courses: [
        { uuid: "c1", title: "الرياضيات", status: "published", teacher: { name: "أحمد" } },
        { uuid: "c2", title: "الفيزياء", status: "draft", teacher: { name: "هدى" } },
      ],
    });

    serve([confined], 1);
    const { unmount } = await act(async () => render(<AssistantsPage />));

    const chips = screen.getByRole("list", { name: "كورسات هذا المساعد" });
    expect(within(chips).getByText("مسودّة")).toBeDefined();
    // «منشور» on every chip is noise; only the surprise is said.
    expect(within(chips).queryByText("منشور")).toBeNull();
    expect(within(chips).queryByText(/هدى/)).toBeNull();

    unmount();
    serve([confined], 2);
    await open();

    expect(within(screen.getByRole("list", { name: "كورسات هذا المساعد" })).getByText(/هدى/)).toBeDefined();
  });

  it("says a confinement to deleted courses out loud rather than showing nothing", async () => {
    serve([assignment({ is_confined: true, courses: [], unavailable_courses_count: 1 })]);

    await open();

    expect(screen.getByText("مقصور على كورس واحد لم يعد متاحاً له، فلا يصل الآن إلى أيّ كورس")).toBeDefined();
    expect(screen.queryByText("كل الكورسات")).toBeNull();
  });
});

describe("what assistants may do (owner decision 2026-10-21)", () => {
  beforeEach(() => {
    get.mockReset();
    put.mockReset();
  });

  it("is the owner's: ticks a group and saves every group that is on", async () => {
    permissions = ["roles.manage"];
    serve([]);
    put.mockResolvedValue({ groups: { grading: true, chat: true, sessions: false, exams: false } });
    await open();

    const grading = screen.getByRole("checkbox", { name: /التصحيح/ }) as HTMLInputElement;
    expect(grading.checked).toBe(false);
    expect((screen.getByRole("checkbox", { name: /الردّ على رسائل الطلاب/ }) as HTMLInputElement).checked).toBe(true);

    fireEvent.click(grading);
    await act(async () => {
      fireEvent.click(screen.getByRole("button", { name: "حفظ" }));
    });

    expect(put).toHaveBeenCalledWith("/manage/assistant-powers", { groups: ["grading", "chat"] });
    expect(screen.getByText("حُفظ. يسري على كلّ مساعديك.")).toBeDefined();
  });

  it("is not shown, nor read, without roles.manage", async () => {
    permissions = [];
    serve([]);
    await open();

    expect(screen.queryByText("ما يستطيعه مساعدوك")).toBeNull();
    expect(get).not.toHaveBeenCalledWith("/manage/assistant-powers");
  });
});

describe("the assistant's one teacher", () => {
  const ahmed = { uuid: "t1", name: "أحمد" };
  const huda = { uuid: "t2", name: "هدى" };

  it("hands the assistant to another teacher, never offering the current one", async () => {
    serve([assignment({ teacher: ahmed })], 2, [ahmed, huda]);
    put.mockResolvedValue({});
    await open();

    const picker = screen.getByLabelText("نقل لمدرس آخر");
    expect(within(picker).queryByRole("option", { name: "أحمد" })).toBeNull();
    fireEvent.change(picker, { target: { value: "t2" } });
    await act(async () => void fireEvent.click(screen.getByRole("button", { name: "انقله" })));

    expect(put).toHaveBeenCalledWith("/manage/assistants/a1/teacher", { teacher: "t2" });
  });

  it("says a paused assistant has no teacher, and that they reach nothing", async () => {
    serve([assignment({ teacher: null })], 2, [ahmed, huda]);
    await open();

    expect(screen.getByText("بلا مدرس")).toBeTruthy();
    expect(screen.getByText("لا كورسات حالياً")).toBeTruthy();
    expect(screen.getByRole("button", { name: "اربطه بالمدرس" })).toBeTruthy();
  });

  it("asks nothing where one teacher teaches", async () => {
    serve([assignment({ teacher: ahmed })], 1, [ahmed]);
    await open();

    expect(screen.queryByLabelText("نقل لمدرس آخر")).toBeNull();
  });
});
