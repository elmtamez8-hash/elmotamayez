import { readdirSync, readFileSync } from "node:fs";
import { join, relative, sep } from "node:path";

import { describe, expect, it } from "vitest";

/*
| EVERY `dynamic()` UNDER components/whiteboard CARRIES ITS OWN `loading`.
|
| Next 15.5 gives a dynamic component a Suspense boundary of its own only when it
| has `loading` (or `ssr: false`). Without one, the first render of a lazy window
| suspends the nearest boundary above it: the board-level `<BoardLoading/>` in
| BoardCanvasClient. React hides the board, Excalidraw's componentWillUnmount drops
| its files, and every picture on the page is gone. Comments are stripped first.
*/
const ROOT = join(process.cwd(), "src", "components", "whiteboard");

function strip(source: string): string {
  return source.replace(/\/\*[\s\S]*?\*\//g, "").replace(/(^|[^:])\/\/.*$/gm, "$1");
}

function tsxFiles(dir: string, found: string[] = []): string[] {
  for (const entry of readdirSync(dir, { withFileTypes: true })) {
    const path = join(dir, entry.name);
    if (entry.isDirectory()) tsxFiles(path, found);
    else if (/\.tsx$/.test(entry.name) && !/\.test\.tsx$/.test(entry.name)) found.push(path);
  }
  return found;
}

/** The text of each `dynamic(...)` call, up to its balanced closing parenthesis. */
function dynamicCalls(code: string): string[] {
  const calls: string[] = [];
  for (const match of code.matchAll(/(?<![.\w$])dynamic\s*\(/g)) {
    let depth = 0;
    let end = match.index! + match[0].length - 1;
    for (; end < code.length; end++) {
      if (code[end] === "(") depth++;
      else if (code[end] === ")" && --depth === 0) break;
    }
    calls.push(code.slice(match.index!, end + 1));
  }
  return calls;
}

describe("lazy whiteboard windows", () => {
  const files = tsxFiles(ROOT).map((path) => ({
    path: relative(ROOT, path).split(sep).join("/"),
    code: strip(readFileSync(path, "utf8")),
  }));

  it("is scanning real dynamic() calls", () => {
    expect(files.flatMap((f) => dynamicCalls(f.code)).length).toBeGreaterThan(0);
  });

  it("gives every dynamic() its own loading option, so it never suspends the whole board", () => {
    const offenders = files.flatMap((file) =>
      dynamicCalls(file.code)
        .filter((call) => !/\bloading\s*:/.test(call))
        .map((call) => `${file.path}: ${call.slice(0, 80)}`),
    );

    expect(offenders).toEqual([]);
  });
});
