import { render, screen } from "@testing-library/react";
import { beforeEach, describe, expect, it, vi } from "vitest";

import { ChildBooksCard } from "./ChildBooksCard";

/*
| «كتب كريم» (041 · US6 · T063) — the child's shelf from the guardian's door,
| the guardian's voice for a missing school, and nothing outside a required
| country.
*/

const get = vi.fn();
const patch = vi.fn();

vi.mock("@/lib/api", async (importOriginal) => ({
  ...(await importOriginal<typeof import("@/lib/api")>()),
  api: {
    get: (path: string) => get(path),
    patch: (path: string, body: unknown) => patch(path, body),
  },
}));

function shelf(over: Record<string, unknown> = {}) {
  return {
    audience: "student",
    state: "ready",
    schools: [
      {
        uuid: "s-1",
        name: "الفرقان",
        links: [{ uuid: "y1", title: "رابط الصف", scope: "year", url: "https://example.com/y1", school_year_name: null, track_name: null }],
        books: [{ uuid: "b1", title: "كتاب الفيزياء", subject_name: null, school_year_name: null, track_name: null, size_bytes: 2048 }],
      },
    ],
    general_links: [],
    ...over,
  };
}

beforeEach(() => {
  vi.clearAllMocks();
});

describe("ChildBooksCard", () => {
  it("reads the child's shelf through the guardian's door and links each book to that child's page", async () => {
    get.mockResolvedValue({ data: shelf() });

    render(<ChildBooksCard studentUuid="child-1" studentName="كريم" />);

    expect(await screen.findByText("كتاب الفيزياء")).toBeDefined();
    expect(screen.getByText("كتب كريم")).toBeDefined();
    expect(get).toHaveBeenCalledWith("/books/child?student=child-1");
    expect(get).not.toHaveBeenCalledWith("/books");
    // The inbound link to «كتب أبنائي», opened on this child.
    expect(screen.getByRole("link", { name: /كتاب الفيزياء/ }).getAttribute("href")).toBe("/books?student=child-1");
    expect(screen.getByRole("link", { name: /رابط الصف/ }).getAttribute("rel")).toBe("noopener noreferrer");
  });

  it("tells the guardian the child has not picked a school, and offers no picker of its own", async () => {
    get.mockResolvedValue({ data: shelf({ state: "needs_school", schools: [] }) });

    render(<ChildBooksCard studentUuid="child-1" studentName="كريم" />);

    expect(await screen.findByText(/لم تُحدَّد مدرسة كريم بعد/)).toBeDefined();
    expect(screen.queryByText("اختر مدرستك")).toBeNull();
    expect(screen.queryByRole("combobox")).toBeNull();
    expect(patch).not.toHaveBeenCalled();
  });

  it("draws nothing for a child outside a required country", async () => {
    get.mockResolvedValue({ data: shelf({ state: "not_offered", schools: [] }) });

    const { container } = render(<ChildBooksCard studentUuid="child-1" studentName="كريم" />);

    await vi.waitFor(() => expect(get).toHaveBeenCalled());
    await vi.waitFor(() => expect(container.textContent).toBe(""));
  });
});
