import { readFileSync } from "node:fs";
import { join } from "node:path";

import { describe, expect, it } from "vitest";

/*
| A revert that brings Ctrl+O («فتح», replaces the whole scene) or the clear
| action back must fail a test: BoardCanvas's UI_OPTIONS keeps both switched off.
*/
describe("BoardCanvas UI_OPTIONS", () => {
  const source = readFileSync(join(process.cwd(), "src/components/whiteboard/BoardCanvas.tsx"), "utf8");
  const line = source.match(/const UI_OPTIONS\s*=\s*([^;]*);/)?.[1] ?? "";

  it("is found", () => {
    expect(line).not.toBe("");
  });

  it("keeps loadScene and clearCanvas off", () => {
    expect(line).toMatch(/loadScene:\s*false/);
    expect(line).toMatch(/clearCanvas:\s*false/);
  });
});
