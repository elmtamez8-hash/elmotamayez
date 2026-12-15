import { readFileSync } from "node:fs";
import { join } from "node:path";

import { describe, expect, it } from "vitest";

/*
| HOW THE REST OF A BOARD IS ASKED FOR (perf, 2026-12-10).
|
| The board opens on its first screen (`firstScenes`), and `whenArrived` asks for the
| whole board behind it. That second read named nothing, so the opening pages' scenes
| (up to 2 MB each) came down twice and `fill` threw them away. It now names the pages
| the store already holds — from the STORE, never from `boardRef`, which is not
| rendered yet when the opening calls it (so it would name nothing again).
|
| Comments are stripped first: the rule written beside the code must not satisfy it.
*/
const source = readFileSync(join(process.cwd(), "src/components/whiteboard/BoardCanvas.tsx"), "utf8")
  .replace(/\/\*[\s\S]*?\*\//g, "")
  .replace(/(^|[^:])\/\/.*$/gm, "$1");

describe("BoardCanvas — the rest of the board", () => {
  it("asks for the whole board without the scenes the store already holds", () => {
    const rest = source.slice(source.indexOf("const whenArrived"), source.indexOf("const whenArrived") + 1500);

    expect(rest).toMatch(/boards\.show\(boardUuid, \{ except: pages\.current\.held\(\) \}\)/);
    expect(rest).not.toMatch(/boards\.show\(boardUuid\)/);
  });

  it("still opens on the first screen", () => {
    expect(source).toMatch(/boards\.show\(boardUuid, \{ firstScenes: true \}\)/);
  });
});
