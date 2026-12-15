import { fireEvent, render, screen } from "@testing-library/react";
import { beforeEach, describe, expect, it, vi } from "vitest";

import { TeacherSchoolsCard } from "./TeacherSchoolsCard";

/*
| «مدارسي» (041 · US7 · T068) — its own load, its own «saved», the anchor
| `/books` links to, and a hidden school the teacher already named kept in the
| list so a save never drops it silently.
*/

const get = vi.fn();
const put = vi.fn();

vi.mock("@/lib/api", async (importOriginal) => ({
  ...(await importOriginal<typeof import("@/lib/api")>()),
  api: {
    get: (path: string) => get(path),
    put: (path: string, body: unknown) => put(path, body),
  },
}));

const CATALOGUE = {
  required_countries: ["QA"],
  schools: [
    { uuid: "s-a", name: "أسامة بن زيد", country: "QA", stages: ["preparatory"] },
    { uuid: "s-c", name: "الوكرة", country: "QA", stages: ["preparatory"] },
  ],
};

beforeEach(() => {
  vi.clearAllMocks();
  get.mockImplementation((path: string) =>
    Promise.resolve(
      path === "/teacher/schools"
        ? { data: [{ uuid: "s-a", name: "أسامة بن زيد", is_active: true }, { uuid: "s-h", name: "الفرقان", is_active: false }] }
        : CATALOGUE,
    ),
  );
});

describe("TeacherSchoolsCard", () => {
  it("carries the anchor, keeps a hidden school already named, and saves the whole list", async () => {
    put.mockResolvedValue({ data: [{ uuid: "s-a", name: "أسامة بن زيد", is_active: true }, { uuid: "s-h", name: "الفرقان", is_active: false }] });

    const { container } = render(<TeacherSchoolsCard />);

    await screen.findByRole("button", { name: "احفظ مدارسي" });
    expect(container.querySelector("#profile-schools")).not.toBeNull();
    expect(get).toHaveBeenCalledWith("/teacher/schools");
    expect(screen.getByText(/الفرقان \(مخفية\)/)).toBeDefined();

    fireEvent.click(screen.getByRole("button", { name: "احفظ مدارسي" }));

    expect(await screen.findByText("حُفظت مدارسك.")).toBeDefined();
    expect(put).toHaveBeenCalledWith("/teacher/schools", { school_uuids: ["s-a", "s-h"] });
  });

  it("shows the server's sentence when a school is refused", async () => {
    const { ApiError } = await import("@/lib/api");
    put.mockRejectedValue(new ApiError("x", 422, { message: "x", errors: { school_uuids: ["اختر مدارسك من القائمة."] } }));

    render(<TeacherSchoolsCard />);

    fireEvent.click(await screen.findByRole("button", { name: "احفظ مدارسي" }));

    expect(await screen.findByText("اختر مدارسك من القائمة.")).toBeDefined();
    expect(screen.queryByText("حُفظت مدارسك.")).toBeNull();
  });
});
