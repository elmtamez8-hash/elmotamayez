import { fireEvent, render, screen, waitFor } from "@testing-library/react";
import { beforeEach, describe, expect, it, vi } from "vitest";

import { ApiError } from "@/lib/api";
import { BooksCard } from "./BooksCard";

/*
| «كتب صفّك» (041 · T037) — the first three items of the shelf, a prompt when
| something is missing, and nothing at all outside a required country.
*/

const get = vi.fn();
const patch = vi.fn();
const refreshUser = vi.fn(() => Promise.resolve());

vi.mock("@/lib/api", async (importOriginal) => ({
  ...(await importOriginal<typeof import("@/lib/api")>()),
  api: {
    get: (path: string) => get(path),
    patch: (path: string, body: unknown) => patch(path, body),
  },
}));

let mockUser: Record<string, unknown> = {};

vi.mock("@/lib/auth-context", async () => {
  const actual = await vi.importActual<typeof import("@/lib/auth-context")>("@/lib/auth-context");

  return { ...actual, useAuth: () => ({ user: mockUser, refreshUser }) };
});

function link(uuid: string, scope: "year" | "stage", url = `https://example.com/${uuid}`) {
  return { uuid, title: `رابط ${uuid}`, scope, url, school_year_name: null, track_name: null };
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
        books: [{ uuid: "b1", title: "كتاب الفيزياء", subject_name: null, school_year_name: null, track_name: null, size_bytes: 2048 }],
      },
    ],
    general_links: [{ uuid: "g1", title: "رابط عام", url: "https://example.com/g1" }],
    ...over,
  };
}

/** `/books` answers the shelf; the prompt's own reads answer empty lists. */
function answerShelf(body: { data: unknown }) {
  get.mockImplementation((path: string) =>
    Promise.resolve(path === "/books" ? body : path === "/signup/schools" ? { required_countries: [], schools: [] } : { data: [] }),
  );
}

beforeEach(() => {
  vi.clearAllMocks();
  mockUser = { platform_role: "student", student_profile: { school_required: true } };
});

describe("BooksCard", () => {
  it("shows the first three items in the page's order, and links to «كتبي»", async () => {
    answerShelf({ data: shelf() });

    render(<BooksCard />);

    expect(await screen.findByRole("link", { name: "رابط y1" })).toBeDefined();
    expect(screen.getByRole("link", { name: "رابط st1" }).getAttribute("rel")).toBe("noopener noreferrer");
    // The book opens on the page, never in a viewer here.
    expect(screen.getByRole("link", { name: "كتاب الفيزياء" }).getAttribute("href")).toBe("/books");
    // The fourth item (the general link) waits on the page.
    expect(screen.queryByRole("link", { name: "رابط عام" })).toBeNull();
    expect(screen.getByRole("link", { name: "عرض الكل" }).getAttribute("href")).toBe("/books");
  });

  it("never draws a link that is not https", async () => {
    answerShelf({
      data: shelf({ schools: [{ uuid: "s-1", name: "م", links: [link("bad", "year", "javascript:alert(1)")], books: [] }] }),
    });

    render(<BooksCard />);

    expect(await screen.findByRole("link", { name: "رابط عام" })).toBeDefined();
    expect(screen.queryByRole("link", { name: "رابط bad" })).toBeNull();
  });

  it("prompts for what is missing", async () => {
    answerShelf({ data: shelf({ state: "needs_school", schools: [], general_links: [] }) });

    render(<BooksCard />);

    expect((await screen.findAllByText(/اختر مدرستك/)).length).toBeGreaterThan(0);
  });

  it("asks for the track while still showing the shared items", async () => {
    answerShelf({ data: shelf({ state: "needs_track" }) });

    render(<BooksCard />);

    expect((await screen.findAllByText(/اختر مسارك/)).length).toBeGreaterThan(0);
    expect(screen.getByRole("link", { name: "رابط y1" })).toBeDefined();
  });

  it("says the school's books are not added yet when the shelf is empty", async () => {
    answerShelf({ data: shelf({ schools: [{ uuid: "s-1", name: "م", links: [], books: [] }], general_links: [] }) });

    render(<BooksCard />);

    expect(await screen.findByText("لم تُضَف كتب مدرستك بعد.")).toBeDefined();
  });

  it("renders nothing and asks nothing outside a required country", () => {
    mockUser = { platform_role: "student", student_profile: { school_required: false } };

    const { container } = render(<BooksCard />);

    expect(container.innerHTML).toBe("");
    expect(get).not.toHaveBeenCalled();
  });

  describe("the fix-it control (US4 · T049)", () => {
    const YEARS = [
      { slug: "year-8", name: "الصف الثامن", grade_level_slug: "preparatory", tracks: [] },
      {
        slug: "year-11",
        name: "الصف الحادي عشر",
        grade_level_slug: "secondary",
        tracks: [
          { slug: "science", name: "علمي" },
          { slug: "literary", name: "أدبي" },
        ],
      },
    ];
    const SCHOOLS = {
      required_countries: ["QA"],
      schools: [
        { uuid: "osama", name: "أسامة بن زيد", country: "QA", stages: ["preparatory"] },
        { uuid: "furqan", name: "الفرقان", country: "QA", stages: ["secondary"] },
        { uuid: "elsewhere", name: "مدرسة أخرى", country: "EG", stages: ["preparatory"] },
      ],
    };

    let state = "needs_school";

    function student(profile: Record<string, unknown>) {
      mockUser = {
        platform_role: "student",
        student_profile: { school_required: true, school_country: "QA", school_year_slug: "year-8", ...profile },
      };
    }

    beforeEach(() => {
      state = "needs_school";
      get.mockImplementation((path: string) => {
        if (path === "/books") return Promise.resolve({ data: shelf({ state, schools: [], general_links: [] }) });
        if (path === "/signup/school-years") return Promise.resolve({ data: YEARS });
        if (path === "/signup/schools") return Promise.resolve(SCHOOLS);

        return Promise.reject(new Error(`unexpected ${path}`));
      });
      patch.mockImplementation(() => {
        state = "ready";

        return Promise.resolve({});
      });
    });

    it("picks a school of the student's stage and country, sends ONLY the school, and turns into the books", async () => {
      student({});

      render(<BooksCard />);

      const box = await screen.findByRole("combobox");
      fireEvent.focus(box);

      // Filtered by the stage of year 8 and by the server's country.
      expect(screen.getByRole("option", { name: "أسامة بن زيد" })).toBeDefined();
      expect(screen.queryByRole("option", { name: "الفرقان" })).toBeNull();
      expect(screen.queryByRole("option", { name: "مدرسة أخرى" })).toBeNull();

      fireEvent.click(screen.getByRole("option", { name: "أسامة بن زيد" }));
      fireEvent.click(screen.getByRole("button", { name: "احفظ" }));

      await waitFor(() => expect(patch).toHaveBeenCalledWith("/me/student-profile", { school_uuid: "osama" }));
      await waitFor(() => expect(refreshUser).toHaveBeenCalled());
      // The shelf is read again, and the prompt is gone.
      await waitFor(() => expect(screen.queryByRole("combobox")).toBeNull());
      expect(get.mock.calls.filter((call) => call[0] === "/books")).toHaveLength(2);
    });

    it("sends a typed name when the school is not on the list", async () => {
      student({});

      render(<BooksCard />);

      fireEvent.focus(await screen.findByRole("combobox"));
      fireEvent.click(screen.getByRole("button", { name: "مدرستي ليست في القائمة" }));
      fireEvent.change(screen.getByLabelText(/اسم مدرستك/), { target: { value: " مدرسة الوكرة " } });
      fireEvent.click(screen.getByRole("button", { name: "احفظ" }));

      await waitFor(() => expect(patch).toHaveBeenCalledWith("/me/student-profile", { school_name: "مدرسة الوكرة" }));
    });

    it("asks a student with no year for the year first, and sends it with the school", async () => {
      student({ school_year_slug: null });

      render(<BooksCard />);

      const year = (await screen.findByLabelText(/الصف الدراسي/)) as HTMLSelectElement;
      // No year, no stage, no list yet.
      expect((screen.getByPlaceholderText("ابحث باسم مدرستك…") as HTMLInputElement).disabled).toBe(true);

      fireEvent.change(year, { target: { value: "year-8" } });

      const box = screen.getByPlaceholderText("ابحث باسم مدرستك…");
      fireEvent.focus(box);
      fireEvent.click(screen.getByRole("option", { name: "أسامة بن زيد" }));
      fireEvent.click(screen.getByRole("button", { name: "احفظ" }));

      await waitFor(() =>
        expect(patch).toHaveBeenCalledWith("/me/student-profile", { school_year_slug: "year-8", school_uuid: "osama" }),
      );
    });

    it("asks only for the track when that is what is missing", async () => {
      state = "needs_track";
      student({ school_year_slug: "year-11" });

      render(<BooksCard />);

      const track = (await screen.findByLabelText(/المسار/)) as HTMLSelectElement;
      // No school picker: the student has their school.
      expect(screen.queryByPlaceholderText("ابحث باسم مدرستك…")).toBeNull();

      fireEvent.change(track, { target: { value: "science" } });
      fireEvent.click(screen.getByRole("button", { name: "احفظ" }));

      await waitFor(() =>
        expect(patch).toHaveBeenCalledWith("/me/student-profile", { school_year_track_slug: "science" }),
      );
    });

    it("shows a refusal under its field", async () => {
      student({});
      patch.mockRejectedValue(
        new ApiError("invalid", 422, { errors: { school_uuid: ["اختر مدرستك من القائمة."] } }),
      );

      render(<BooksCard />);

      const box = await screen.findByRole("combobox");
      fireEvent.focus(box);
      fireEvent.click(screen.getByRole("option", { name: "أسامة بن زيد" }));
      fireEvent.click(screen.getByRole("button", { name: "احفظ" }));

      expect(await screen.findByText("اختر مدرستك من القائمة.")).toBeDefined();
      expect(refreshUser).not.toHaveBeenCalled();
    });

    it("asks nothing more of a ready shelf", async () => {
      state = "ready";
      student({});

      render(<BooksCard />);

      await screen.findByRole("link", { name: "عرض الكل" });
      expect(get.mock.calls.map((call) => call[0])).not.toContain("/signup/school-years");
    });
  });
});
