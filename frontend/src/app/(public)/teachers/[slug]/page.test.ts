import { beforeEach, describe, expect, it, vi } from "vitest";

/*
| An old uuid link to a teacher's profile answers 308 to the slug — and it must
| do so BEFORE the store shelf is read, or every legacy link pays an API read
| whose answer the redirect throws away (the course page had the same order
| fixed in 02dea462).
*/

const teacher = vi.fn();
const storeItems = vi.fn();

// The canonical 308 throws, as Next's own does, so the page stops where it fires.
vi.mock("next/navigation", async (importOriginal) => ({
  ...(await importOriginal<typeof import("next/navigation")>()),
  permanentRedirect: (url: string) => {
    throw new Error(`NEXT_REDIRECT ${url}`);
  },
}));

vi.mock("@/lib/public-api", async (importOriginal) => {
  const actual = await importOriginal<typeof import("@/lib/public-api")>();

  return {
    ...actual,
    publicApi: {
      teacher: (key: string, page?: number) => teacher(key, page),
      storeItems: (query: unknown) => storeItems(query),
    },
  };
});

const UUID = "a270bec8-49b4-4aed-bf97-cdb46ae14890";

describe("the teacher profile's canonical redirect", () => {
  beforeEach(() => {
    vi.resetModules();
    teacher.mockReset();
    storeItems.mockReset();
    teacher.mockResolvedValue({
      data: {
        uuid: UUID,
        slug: "demo-teacher",
        subjects: [],
        stats: { students_taught: 0, completed_sessions: 0, response_rate: null, attendance_rate: null },
      },
    });
    storeItems.mockResolvedValue({ data: [] });
  });

  it("redirects an old uuid URL before reading the store shelf", async () => {
    const { default: TeacherProfilePage } = await import("./page");

    await expect(
      TeacherProfilePage({
        params: Promise.resolve({ slug: UUID }),
        searchParams: Promise.resolve({ tab: "courses" }),
      }),
    ).rejects.toThrow("NEXT_REDIRECT /teachers/demo-teacher?tab=courses");
    expect(teacher).toHaveBeenCalledTimes(1);
    expect(storeItems).not.toHaveBeenCalled();
  }, 30_000); // The first import of the page compiles its whole component tree.
});
