import { fireEvent, render, screen, within } from "@testing-library/react";
import { beforeEach, describe, expect, it, vi } from "vitest";

import BooksPage from "./page";

/*
| «كتبي» (041 · T035) — the sections in FR-017's order, links only when https,
| a book opened on demand, a report per link, and a sentence for every state.
*/

const get = vi.fn();
const post = vi.fn();

vi.mock("@/lib/api", async (importOriginal) => ({
  ...(await importOriginal<typeof import("@/lib/api")>()),
  api: { get: (path: string) => get(path), post: (path: string, body: unknown) => post(path, body) },
}));

const STUDENT = { platform_role: "student", books_available: true };
let mockUser: Record<string, unknown> = STUDENT;

vi.mock("@/lib/auth-context", async () => {
  const actual = await vi.importActual<typeof import("@/lib/auth-context")>("@/lib/auth-context");

  return { ...actual, useAuth: () => ({ user: mockUser }) };
});

// The viewer fetches the PDF the moment it mounts; here it only says it did.
vi.mock("@/components/schools/PdfBookViewer", () => ({
  PdfBookViewer: ({ path }: { path: string }) => <p>viewer:{path}</p>,
}));

function link(uuid: string, scope: "year" | "stage", url = `https://example.com/${uuid}`) {
  return { uuid, title: `رابط ${uuid}`, scope, url, school_year_name: "الحادي عشر", track_name: null };
}

function shelf(over: Record<string, unknown> = {}) {
  return {
    audience: "student",
    state: "ready",
    schools: [
      {
        uuid: "s-1",
        name: "الفرقان",
        links: [link("y1", "year"), link("st1", "stage")],
        books: [
          { uuid: "b1", title: "كتاب الفيزياء", subject_name: "فيزياء", school_year_name: null, track_name: "علمي", size_bytes: 3 * 1024 * 1024 },
        ],
      },
    ],
    general_links: [{ uuid: "g1", title: "رابط عام", url: "https://example.com/g1" }],
    ...over,
  };
}

beforeEach(() => {
  vi.clearAllMocks();
  mockUser = STUDENT;
});

describe("BooksPage", () => {
  it("draws the sections in order: year links, stage links, books, general links", async () => {
    get.mockResolvedValue({ data: shelf() });

    render(<BooksPage />);

    await screen.findByText("روابط المرحلة");
    const headings = screen
      .getAllByRole("heading", { level: 2 })
      .map((h) => h.textContent)
      .filter((text) => text !== "كتبي");
    expect(headings).toEqual(["روابط الحادي عشر", "روابط المرحلة", "كتب PDF", "روابط عامة لكل الطلاب"]);
    expect(screen.getByRole("link", { name: "رابط y1" }).getAttribute("rel")).toBe("noopener noreferrer");
    expect(screen.getByText(/3٫0 ميجا|3\.0 ميجا/)).toBeDefined();
    expect(get).toHaveBeenCalledWith("/books");
  });

  it("names each book's subject, and «كل المواد» for one with none", async () => {
    const books = [
      { uuid: "b1", title: "كتاب الفيزياء", subject_name: "فيزياء", school_year_name: null, track_name: null, size_bytes: 1024 },
      { uuid: "b2", title: "دليل الطالب", subject_name: null, school_year_name: null, track_name: null, size_bytes: 1024 },
    ];
    get.mockResolvedValue({ data: shelf({ schools: [{ uuid: "s-1", name: "الفرقان", links: [], books }] }) });

    render(<BooksPage />);

    expect(await screen.findByText("فيزياء")).toBeDefined();
    expect(screen.getByText("كل المواد")).toBeDefined();
    // One subject is nothing to choose between: no filter.
    expect(screen.queryByRole("group", { name: "تصفية الكتب بالمادة" })).toBeNull();
  });

  it("filters the books by subject and keeps a book that serves every subject", async () => {
    const books = [
      { uuid: "b1", title: "كتاب الفيزياء", subject_name: "فيزياء", school_year_name: null, track_name: null, size_bytes: 1024 },
      { uuid: "b2", title: "كتاب الكيمياء", subject_name: "كيمياء", school_year_name: null, track_name: null, size_bytes: 1024 },
      { uuid: "b3", title: "دليل الطالب", subject_name: null, school_year_name: null, track_name: null, size_bytes: 1024 },
    ];
    get.mockResolvedValue({ data: shelf({ schools: [{ uuid: "s-1", name: "الفرقان", links: [], books }] }) });

    render(<BooksPage />);

    const filter = await screen.findByRole("group", { name: "تصفية الكتب بالمادة" });
    fireEvent.click(within(filter).getByRole("button", { name: "كيمياء" }));

    expect(within(filter).getByRole("button", { name: "كيمياء" }).getAttribute("aria-pressed")).toBe("true");
    expect(screen.queryByText("كتاب الفيزياء")).toBeNull();
    expect(screen.getByText("كتاب الكيمياء")).toBeDefined();
    expect(screen.getByText("دليل الطالب")).toBeDefined();

    fireEvent.click(within(filter).getByRole("button", { name: "الكل" }));
    expect(screen.getByText("كتاب الفيزياء")).toBeDefined();
  });

  it("opens a book only when asked, never on load", async () => {
    get.mockResolvedValue({ data: shelf() });

    render(<BooksPage />);

    const read = await screen.findByRole("button", { name: "اقرأ الكتاب" });
    expect(screen.queryByText(/viewer:/)).toBeNull();

    fireEvent.click(read);
    expect(screen.getByText("viewer:/books/b1/file")).toBeDefined();
  });

  it("drops a link that is not https", async () => {
    get.mockResolvedValue({ data: shelf({ general_links: [{ uuid: "g9", title: "خبيث", url: "javascript:alert(1)" }] }) });

    render(<BooksPage />);

    await screen.findByRole("link", { name: "رابط y1" });
    expect(screen.queryByRole("link", { name: "خبيث" })).toBeNull();
  });

  it("reports a broken link and says it was received", async () => {
    get.mockResolvedValue({ data: shelf() });
    post.mockResolvedValue({ reported: true });

    render(<BooksPage />);

    const row = (await screen.findByRole("link", { name: "رابط y1" })).closest("li")!;
    fireEvent.click(within(row).getByRole("button", { name: "الرابط لا يعمل" }));

    expect(await within(row).findByText("وصلنا بلاغك، شكرًا.")).toBeDefined();
    expect(post).toHaveBeenCalledWith("/books/links/y1/report", {});
  });

  it.each([
    ["not_offered", "هذه الخدمة لطلاب قطر حاليًا."],
    ["needs_school", "اختر مدرستك"],
    ["suggestion_pending", "مدرستك قيد المراجعة"],
    ["needs_year", "اختر صفك الدراسي"],
    ["needs_track", "اختر مسارك"],
  ])("has a sentence for %s", async (state, text) => {
    get.mockResolvedValue({ data: shelf({ state, schools: [], general_links: [] }) });

    render(<BooksPage />);

    expect(await screen.findByText(text)).toBeDefined();
  });

  it("says the school's books are not added yet, and still shows the general links", async () => {
    get.mockResolvedValue({ data: shelf({ schools: [{ uuid: "s-1", name: "الفرقان", links: [], books: [] }] }) });

    render(<BooksPage />);

    expect(await screen.findByText("لم تُضَف كتب مدرستك بعد")).toBeDefined();
    expect(screen.getByRole("link", { name: "رابط عام" })).toBeDefined();
  });

  it("shows a sentence, never a raw error, when the shelf cannot be read", async () => {
    get.mockRejectedValue(new Error("boom"));

    render(<BooksPage />);

    expect(await screen.findByRole("button", { name: /إعادة|أعد/ })).toBeDefined();
    expect(screen.queryByText("boom")).toBeNull();
  });
});

/*
| «كتب أبنائي» (041 · US6 · T061) — the guardian picks a child and reads that
| child's shelf from `/books/child`; a withheld grant is a note, never a request.
*/
describe("BooksPage · وليّ الأمر", () => {
  function relation(over: Record<string, unknown> = {}) {
    return {
      uuid: "r-1",
      status: "active",
      student_name: "كريم",
      student_uuid: "child-1",
      student_has_account: true,
      permissions: [{ key: "books", label: "الكتب" }],
      ...over,
    };
  }

  function answer(relations: unknown[]) {
    get.mockImplementation((path: string) => {
      if (path.startsWith("/family/relations")) return Promise.resolve({ data: relations });
      if (path.startsWith("/books/child")) {
        const student = new URLSearchParams(path.split("?")[1] ?? "").get("student");

        return Promise.resolve({
          data: shelf({
            schools: [{ uuid: "s-1", name: `مدرسة ${student}`, links: [], books: [] }],
            general_links: [],
          }),
        });
      }

      return Promise.reject(new Error("unexpected " + path));
    });
  }

  beforeEach(() => {
    mockUser = { platform_role: "parent", books_available: true };
  });

  it("opens on the child named in ?student= and reads that child's shelf, never /books", async () => {
    window.history.replaceState({}, "", "/books?student=child-2");

    try {
      answer([relation(), relation({ uuid: "r-2", student_name: "أحمد", student_uuid: "child-2" })]);

      render(<BooksPage />);

      expect(await screen.findByText(/مدرسة child-2/)).toBeDefined();
      expect(get).toHaveBeenCalledWith("/books/child?student=child-2");
      expect(get).not.toHaveBeenCalledWith("/books");
      expect(screen.getByLabelText("الابن المعروضة كتبه")).toBeDefined();
    } finally {
      window.history.replaceState({}, "", "/");
    }
  });

  it("names a withheld grant instead of asking the server, and says a name-only child has no shelf yet", async () => {
    answer([
      relation({ permissions: [{ key: "schedule", label: "المواعيد والحصص" }] }),
      relation({ uuid: "r-3", student_name: "آلاء", student_uuid: undefined, student_has_account: false }),
    ]);

    render(<BooksPage />);

    expect(await screen.findByText(/«الكتب» غير ممنوح لك/)).toBeDefined();
    expect(screen.getByText(/آلاء: تظهر الكتب بعد أن يكون للابن حساب/)).toBeDefined();
    expect(get.mock.calls.some((call) => String(call[0]).startsWith("/books"))).toBe(false);
  });
});

describe("BooksPage · المدرّس", () => {
  beforeEach(() => {
    mockUser = { platform_role: "teacher", books_available: true };
  });

  function teacherShelf(over: Record<string, unknown> = {}) {
    return {
      audience: "teacher",
      state: "ready",
      schools: [
        {
          uuid: "s-a",
          name: "أسامة بن زيد",
          links: [link("ya", "year")],
          books: [
            { uuid: "ba", title: "رياضيات الثامن", subject_name: "رياضيات", school_year_name: "الصف الثامن", track_name: null, size_bytes: 2048 },
          ],
        },
        { uuid: "s-b", name: "الفرقان", links: [link("sb", "stage")], books: [] },
      ],
      general_links: [],
      ...over,
    };
  }

  it("groups the shelf by school, names each book's year, and offers no report button", async () => {
    get.mockResolvedValue({ data: teacherShelf() });

    render(<BooksPage />);

    expect(await screen.findByRole("heading", { level: 2, name: "أسامة بن زيد" })).toBeDefined();
    expect(screen.getByRole("heading", { level: 2, name: "الفرقان" })).toBeDefined();
    expect(screen.getByText(/الصف الثامن/)).toBeDefined();
    expect(screen.getByText("رياضيات")).toBeDefined();
    expect(screen.getByRole("link", { name: "رابط ya" })).toBeDefined();
    expect(screen.queryByRole("button", { name: "الرابط لا يعمل" })).toBeNull();
    expect(get).toHaveBeenCalledWith("/books");
  });

  it("links «اختر مدارسك» to the «مدارسي» card when the teacher has no school", async () => {
    get.mockResolvedValue({ data: teacherShelf({ state: "needs_school", schools: [] }) });

    render(<BooksPage />);

    expect(await screen.findByText("اختر مدارسك", { selector: "p, h2, h3, h4, div, span, strong" })).toBeDefined();
    expect(screen.getByRole("link", { name: "اختر مدارسك" }).getAttribute("href")).toBe("/settings/profile#profile-schools");
  });

  it("tells a teacher under review the books come after approval", async () => {
    get.mockResolvedValue({ data: teacherShelf({ state: "not_offered", schools: [] }) });

    render(<BooksPage />);

    expect(await screen.findByText(/بعد اعتماد ملفك التدريسي/)).toBeDefined();
  });
});
