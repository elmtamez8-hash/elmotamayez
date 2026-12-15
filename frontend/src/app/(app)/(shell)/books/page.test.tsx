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

vi.mock("@/lib/auth-context", async () => {
  const actual = await vi.importActual<typeof import("@/lib/auth-context")>("@/lib/auth-context");

  return { ...actual, useAuth: () => ({ user: { platform_role: "student", books_available: true } }) };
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
