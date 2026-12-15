import { render, screen } from "@testing-library/react";
import { beforeEach, describe, expect, it, vi } from "vitest";

import { LatestOrdersCard } from "./LatestOrdersCard";

/*
| The card shows three orders and used to fetch a full page of fifteen — each
| row with its signed receipt link — to throw twelve away. It asks for three.
*/
const get = vi.fn();
vi.mock("@/lib/api", () => ({ api: { get: (path: string) => get(path) } }));

beforeEach(() => {
  get.mockReset();
});

describe("LatestOrdersCard", () => {
  it("asks the server for the three orders it shows, not a full page", async () => {
    get.mockResolvedValue({
      data: [1, 2, 3].map((n) => ({
        uuid: `o-${n}`,
        kind: "course",
        course_title: `كورس ${n}`,
        store_item_title: null,
        status: "pending",
        created_at: "2026-12-01T10:00:00Z",
      })),
    });

    render(<LatestOrdersCard />);

    expect(await screen.findByText("كورس 3")).toBeTruthy();
    expect(get).toHaveBeenCalledTimes(1);
    expect(get).toHaveBeenCalledWith("/orders?per_page=3");
  });
});
