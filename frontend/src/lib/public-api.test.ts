import { afterEach, expect, it, vi } from "vitest";
import { publicApi } from "./public-api";

afterEach(() => vi.unstubAllGlobals());

/** Next writes one file per distinct cached URL and never deletes it. */
it("keeps the plain addresses only, never a filter or a page a visitor invented", async () => {
  const fetcher = vi.fn((_url: URL, _init: RequestInit & { next?: unknown }) =>
    Promise.resolve(new Response("{}")),
  );
  vi.stubGlobal("fetch", fetcher);

  await publicApi.teacher("a");
  await publicApi.articles({ page: "1", per_page: "12" });
  await publicApi.teacher("a", 7);
  await publicApi.teachers({ min_rating: "4.123" });
  await publicApi.articles({ page: "9", per_page: "12" });

  expect(fetcher.mock.calls.map(([, init]) => init.cache ?? "kept")).toEqual([
    "kept",
    "kept",
    "no-store",
    "no-store",
    "no-store",
  ]);
});
