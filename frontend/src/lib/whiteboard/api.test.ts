import { beforeEach, describe, expect, it, vi } from "vitest";

const get = vi.fn();
vi.mock("@/lib/api", () => ({ api: { get: (...args: unknown[]) => get(...args) } }));

import { boards, HELD_SCENES_MAX } from "@/lib/whiteboard/api";

describe("boards.show", () => {
  beforeEach(() => get.mockReset());

  it("reads the whole board, or its opening screen", () => {
    void boards.show("b-1");
    void boards.show("b-1", { firstScenes: true });

    expect(get.mock.calls.map(([path]) => path)).toEqual(["/boards/b-1", "/boards/b-1?scenes=first"]);
  });

  it("asks the rest of the board without the scenes already held, by uuid", () => {
    void boards.show("b-1", { except: ["p-1", "p-3"] });
    void boards.show("b-1", { except: [] });

    expect(get.mock.calls.map(([path]) => path)).toEqual(["/boards/b-1?except=p-1,p-3", "/boards/b-1"]);
  });

  it("names no more held pages than the server reads", () => {
    const many = Array.from({ length: HELD_SCENES_MAX + 5 }, (_, i) => `p-${i}`);
    void boards.show("b-1", { except: many });

    expect((get.mock.calls[0][0] as string).split("=")[1].split(",")).toHaveLength(HELD_SCENES_MAX);
  });
});
