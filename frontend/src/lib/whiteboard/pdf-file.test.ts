import { describe, expect, it, vi } from "vitest";

// The package itself does not load under jsdom; the pure logic is what is tested.
vi.mock("@excalidraw/excalidraw", () => ({
  CaptureUpdateAction: { IMMEDIATELY: "immediately", NEVER: "never" },
  convertToExcalidrawElements: (elements: unknown[]) => elements,
  exportToBlob: vi.fn(),
  exportToCanvas: vi.fn(),
  exportToSvg: vi.fn(),
  hashElementsVersion: vi.fn(),
  newElementWith: (element: object, updates: object) => ({ ...element, ...updates }),
  restoreElements: (elements: unknown[]) => elements,
  setCustomTextMetricsProvider: vi.fn(),
  useHandleLibrary: vi.fn(),
}));

import { pageDocument, withPdfImages, type BoardElement } from "@/lib/whiteboard/excalidraw-api";
import { pdfFrameScreens, pdfPageId, pdfPageOf, renderWidth, trimPdf } from "@/lib/whiteboard/pdf-file";
import { pdfOnFrame } from "@/lib/whiteboard/page-model";

const ref = { asset: "9b2f-uuid", page: 4, name: "book.pdf" };
const frame = (customData?: unknown) =>
  ({ id: "frame:p", type: "frame", x: 10, y: 20, width: 1920, height: 3240, version: 1, customData }) as unknown as BoardElement;

describe("the page id of a PDF page", () => {
  it("round-trips, and refuses every other kind of id", () => {
    expect(pdfPageId({ asset: "a-b", page: 7 })).toBe("pdfpage:a-b:7:v1");
    expect(pdfPageOf(pdfPageId({ asset: "a-b", page: 7 }))).toEqual({ asset: "a-b", page: 7 });
    expect(pdfPageOf("template:grid:v1")).toBeNull();
  });
});

describe("render size", () => {
  it("is twice the page width for a landscape page", () => {
    expect(renderWidth(1920, 1080)).toBe(3840);
  });

  it("keeps an A4 portrait page under 16 million pixels", () => {
    const width = renderWidth(595, 842);
    expect(Number.isInteger(width)).toBe(true);
    expect(width * ((width * 842) / 595)).toBeLessThanOrEqual(16_000_000);
  });
});

describe("screens a PDF page needs", () => {
  it("counts them at the board's page width", () => {
    expect(pdfFrameScreens(595, 842)).toBe(3);
    expect(pdfFrameScreens(1920, 1080)).toBe(1);
  });
});

describe("the PDF named on a frame", () => {
  it("is read from the frame, and absent otherwise", () => {
    expect(pdfOnFrame([frame({ kind: "frame", v: 1, pdf: ref })])).toEqual(ref);
    expect(pdfOnFrame([frame({ kind: "frame", v: 1 })])).toBeNull();
    expect(pdfOnFrame([])).toBeNull();
  });
});

describe("withPdfImages", () => {
  it("leaves a frame with no PDF alone", () => {
    const elements = [frame({ kind: "frame", v: 1 })];
    expect(withPdfImages(elements)).toBe(elements);
  });

  it("puts one picture of the page under everything, where the frame is", () => {
    const elements = [frame({ kind: "frame", v: 1, pdf: ref })];
    const out = withPdfImages(elements);
    expect(out).toHaveLength(2);
    expect(out[0]).toMatchObject({ type: "image", fileId: pdfPageId(ref), x: 10, y: 20, width: 1920, frameId: "frame:p" });
    expect(out[1]).toBe(elements[0]);
  });

  it("never reaches the stored document", () => {
    const out = withPdfImages([frame({ kind: "frame", v: 1, pdf: ref })]);
    expect(pageDocument(out.slice(1), "white")).not.toContain("pdfpage:");
  });
});

describe("trimPdf", () => {
  it("keeps the first pages of a longer file and returns a shorter one as it is", async () => {
    const { PDFDocument } = await import("pdf-lib");
    const doc = await PDFDocument.create();
    for (let i = 0; i < 5; i++) doc.addPage([200, 300]);
    const file = new File([(await doc.save()) as BlobPart], "five.pdf", { type: "application/pdf" });

    const trimmed = await trimPdf(file, 3);
    expect(trimmed.name).toBe("five.pdf");
    expect((await PDFDocument.load(await trimmed.arrayBuffer())).getPageCount()).toBe(3);
    expect(await trimPdf(file, 5)).toBe(file);
    expect(await trimPdf(file, 9)).toBe(file);
  });
});
