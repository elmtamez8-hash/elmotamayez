import { readFileSync } from "node:fs";
import { join } from "node:path";
import { describe, expect, it } from "vitest";

/*
| Every `wrap(...)` in the icon barrel must carry `/*#__PURE__*\/`.
|
| `wrap()` is a call at module top level. Without the annotation, webpack and the
| minifier must assume it has side effects, so they keep every wrapped icon (and
| the Tabler icon it references) in the client icon chunk, even icons no client
| component imports. With it, those are dropped (11 icons, about 1 kB of First
| Load JS on 90 of 136 routes, measured 2026-12-10).
*/
describe("icon barrel", () => {
  it("marks every wrap() call pure so unused icons tree-shake", () => {
    const source = readFileSync(join(__dirname, "index.tsx"), "utf8");
    const calls = source.split("\n").filter((line) => /=\s*(\/\*#__PURE__\*\/\s*)?wrap\(/.test(line));
    const bare = calls.filter((line) => !line.includes("/*#__PURE__*/ wrap("));

    expect(calls.length).toBeGreaterThan(100);
    expect(bare).toEqual([]);
  });
});
