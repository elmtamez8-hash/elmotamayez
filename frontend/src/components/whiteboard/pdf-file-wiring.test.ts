import { readFileSync } from "node:fs";
import { join } from "node:path";

import { describe, expect, it } from "vitest";

/*
| HOW BoardCanvas WIRES FILE MODE (final review of «وضع الملف», 2026-12-06).
|
| A full BoardCanvas render needs Excalidraw, which does not load under jsdom, so
| the three seams that shipped wrong are pinned by a scan of the source:
|
| 1. Every PDF the board uses is downloaded AS THE BOARD OPENS — for the first
|    screen's pages, and again for the pages that arrive behind it (`fill`): a far
|    PDF page is only named by a page that arrives late. Without the second call
|    a jump from the list to page 30 waited for a 20 MB file in front of the class.
| 2. A PDF page's picture never goes through the picture cache, which keeps every
|    fetch for the tab's life (100 full drawings browsing the list) and kept a
|    failed one as null for ever (exports silently without the page).
| 3. The page shown is asked `first` in the file's drawing queue.
|
| Comments are stripped first: the rule written beside the code must not satisfy it.
*/
const source = readFileSync(join(process.cwd(), "src/components/whiteboard/BoardCanvas.tsx"), "utf8")
  .replace(/\/\*[\s\S]*?\*\//g, "")
  .replace(/(^|[^:])\/\/.*$/gm, "$1");

describe("BoardCanvas — file mode wiring", () => {
  it("downloads every PDF as the board opens, and those of the pages that arrive behind the first screen", () => {
    expect(source).toMatch(/warmPdfs\(pages\.current\.pdfAssets\(\)\)/);
    expect(source).toMatch(/warmPdfs\(pages\.current\.pdfAssets\(filled\.map/);
  });

  it("never sends a PDF page through the picture cache", () => {
    const cache = source.slice(source.indexOf("createPictureCache("), source.indexOf("createPictureCache(") + 600);
    expect(cache).toContain("boards.fileBytes");
    expect(cache).not.toMatch(/pdfPageOf|pdfFile/);
    expect(source).not.toMatch(/pictures\.(take|peek)\(.*pdfPageId/);
  });

  it("asks the page shown first in the drawing queue", () => {
    // The page shown by default; the cover asks the pages around it (reading straight through) with `false`.
    expect(source).toMatch(/\(n, width, first = true\) => pdfShown\.page\(shownAsset, n, width, first\)/);
    expect(source).toMatch(/pdfShown\.page\(shownPdf\.asset, shownPdf\.page, PDF_SHOWN_WIDTH, true\)/);
  });

  it("draws a thumbnail's PDF page small", () => {
    expect(source).toMatch(/pdfPicture\(elements, PDF_THUMB_WIDTH\)/);
  });
});
