import { render, screen } from "@testing-library/react";
import { beforeEach, describe, expect, it, vi } from "vitest";

import { BooksCard } from "./BooksCard";

/*
| «كتب صفّك» (041 · T037) — the first three items of the shelf, a prompt when
| something is missing, and nothing at all outside a required country.
*/

const get = vi.fn();

vi.mock("@/lib/api", async (importOriginal) => ({
  ...(await importOriginal<typeof import("@/lib/api")>()),
  api: { get: (path: string) => get(path) },
}));

let mockUser: Record<string, unknown> = {};

vi.mock("@/lib/auth-context", async () => {
  const actual = await vi.importActual<typeof import("@/lib/auth-context")>("@/lib/auth-context");

  return { ...actual, useAuth: () => ({ user: mockUser }) };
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

beforeEach(() => {
  vi.clearAllMocks();
  mockUser = { platform_role: "student", student_profile: { school_required: true } };
});

describe("BooksCard", () => {
  it("shows the first three items in the page's order, and links to «كتبي»", async () => {
    get.mockResolvedValue({ data: shelf() });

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
    get.mockResolvedValue({
      data: shelf({ schools: [{ uuid: "s-1", name: "م", links: [link("bad", "year", "javascript:alert(1)")], books: [] }] }),
    });

    render(<BooksCard />);

    expect(await screen.findByRole("link", { name: "رابط عام" })).toBeDefined();
    expect(screen.queryByRole("link", { name: "رابط bad" })).toBeNull();
  });

  it("prompts for what is missing", async () => {
    get.mockResolvedValue({ data: shelf({ state: "needs_school", schools: [], general_links: [] }) });

    render(<BooksCard />);

    expect((await screen.findAllByText(/اختر مدرستك/)).length).toBeGreaterThan(0);
  });

  it("asks for the track while still showing the shared items", async () => {
    get.mockResolvedValue({ data: shelf({ state: "needs_track" }) });

    render(<BooksCard />);

    expect((await screen.findAllByText(/اختر مسارك/)).length).toBeGreaterThan(0);
    expect(screen.getByRole("link", { name: "رابط y1" })).toBeDefined();
  });

  it("says the school's books are not added yet when the shelf is empty", async () => {
    get.mockResolvedValue({ data: shelf({ schools: [{ uuid: "s-1", name: "م", links: [], books: [] }], general_links: [] }) });

    render(<BooksCard />);

    expect(await screen.findByText("لم تُضَف كتب مدرستك بعد.")).toBeDefined();
  });

  it("renders nothing and asks nothing outside a required country", () => {
    mockUser = { platform_role: "student", student_profile: { school_required: false } };

    const { container } = render(<BooksCard />);

    expect(container.innerHTML).toBe("");
    expect(get).not.toHaveBeenCalled();
  });
});
