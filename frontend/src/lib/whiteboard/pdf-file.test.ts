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

import { frameTemplate, pageDocument, pagePictureIds, setPageTemplate, withPdfImages, type BoardApi, type BoardElement } from "@/lib/whiteboard/excalidraw-api";
import { pdfFrameScreens, pdfPageId, pdfPageOf, pdfRenders, renderWidth, trimPdf } from "@/lib/whiteboard/pdf-file";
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
  const a4 = { width: 595, height: 842 };

  it("leaves a frame with no PDF, or a page of unknown shape, alone", () => {
    const plain = [frame({ kind: "frame", v: 1 })];
    expect(withPdfImages(plain, a4)).toBe(plain);
    const pdf = [frame({ kind: "frame", v: 1, pdf: ref })];
    expect(withPdfImages(pdf, null)).toBe(pdf);
  });

  it("puts the page under everything with its own ratio, top-aligned, not the frame's height", () => {
    const elements = [frame({ kind: "frame", v: 1, pdf: ref })]; // 3 screens = 3240 tall
    const out = withPdfImages(elements, a4);
    expect(out).toHaveLength(2);
    expect(out[0]).toMatchObject({ type: "image", fileId: pdfPageId(ref), x: 10, y: 20, width: 1920, height: 2717, frameId: "frame:p" });
    expect(out[1]).toBe(elements[0]);
  });

  it("never reaches the stored document", () => {
    const out = withPdfImages([frame({ kind: "frame", v: 1, pdf: ref })], a4);
    expect(JSON.stringify(out)).toContain("pdfpage:");
    expect(pageDocument(out, "white")).not.toContain("pdfpage:");
  });
});

describe("page ids for a PDF page", () => {
  it("are asked for without knowing the page's shape", () => {
    expect(pagePictureIds([frame({ kind: "frame", v: 1, pdf: ref })])).toEqual([pdfPageId(ref)]);
  });
});

describe("the page of an invalid PDF name", () => {
  it("is not read", () => {
    expect(pdfOnFrame([frame({ kind: "frame", v: 1, pdf: { ...ref, page: 0 } })])).toBeNull();
    expect(pdfOnFrame([frame({ kind: "frame", v: 1, pdf: { ...ref, page: 101 } })])).toBeNull();
    expect(pdfOnFrame([frame({ kind: "frame", v: 1, pdf: { ...ref, page: 1.5 } })])).toBeNull();
  });
});

describe("drawing a page", () => {
  it("never passes the pixel cap, whatever width is asked", async () => {
    const scales: number[] = [];
    const destroy = vi.fn(async () => undefined);
    const pdf = {
      numPages: 1,
      getPage: async () => ({
        getViewport: ({ scale }: { scale: number }) => ({ width: 100 * scale, height: 5000 * scale }),
        render: ({ viewport }: { viewport: { width: number } }) => {
          scales.push(viewport.width);
          return { promise: Promise.resolve() };
        },
        cleanup: () => undefined,
      }),
    };
    vi.spyOn(HTMLCanvasElement.prototype, "toBlob").mockImplementation((cb) => cb(new Blob(["x"])));
    vi.doMock("@/lib/whiteboard/pdf-pages", () => ({ openPdf: async () => ({ pdf, task: { destroy } }) }));
    vi.resetModules();
    const { loadPdf } = await import("@/lib/whiteboard/pdf-file");

    const file = loadPdf(async () => new Blob(["pdf"]));
    await file.page(1, 1920);
    expect(scales[0]).toBeLessThanOrEqual(renderWidth(100, 5000));
    expect(scales[0] * (scales[0] * 50)).toBeLessThanOrEqual(16_000_000);
    await file.destroy();
    expect(destroy).toHaveBeenCalledTimes(1);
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

describe("pdfRenders — the drawn pages kept near the page shown", () => {
  it("draws a page once, keeps five, and forgets the one used longest ago", async () => {
    const draw = vi.fn(async (asset: string, n: number) => new Blob([`${asset}:${n}`]));
    const renders = pdfRenders(draw);
    for (const n of [1, 2, 3, 4, 5]) await renders.page("a", n, 3840);
    await renders.page("a", 1, 3840); // used again: now the newest
    expect(draw).toHaveBeenCalledTimes(5);

    await renders.page("a", 6, 3840); // a sixth: page 2 goes, page 1 stays
    expect(renders.size()).toBe(5);
    await renders.page("a", 1, 3840);
    expect(draw).toHaveBeenCalledTimes(6);
    await renders.page("a", 2, 3840);
    expect(draw).toHaveBeenCalledTimes(7);
  });

  it("never keeps a failed drawing: the next ask draws again", async () => {
    const draw = vi.fn().mockRejectedValueOnce(new Error("no")).mockResolvedValue(new Blob(["ok"]));
    const renders = pdfRenders(draw);
    await expect(renders.page("a", 1, 3840)).rejects.toThrow();
    await expect(renders.page("a", 1, 3840)).resolves.toBeInstanceOf(Blob);
    expect(draw).toHaveBeenCalledTimes(2);
  });
});

describe("a PDF page carries no template", () => {
  const fakeApi = (elements: BoardElement[]) => {
    let scene = elements;
    const updateScene = vi.fn(({ elements: next }: { elements: BoardElement[] }) => void (scene = next));
    return { api: { getSceneElementsIncludingDeleted: () => scene, getSceneElements: () => scene, updateScene } as unknown as BoardApi, updateScene, scene: () => scene };
  };

  it("choosing a template on a PDF page does nothing", () => {
    const { api, updateScene, scene } = fakeApi([frame({ kind: "frame", v: 1, pdf: ref })]);
    setPageTemplate(api, "grid");
    expect(updateScene).not.toHaveBeenCalled();
    expect(frameTemplate(scene())).toBeNull();
  });

  it("still puts one on any other page", () => {
    const { api, scene } = fakeApi([frame({ kind: "frame", v: 1 })]);
    setPageTemplate(api, "grid");
    expect(frameTemplate(scene())).toBe("grid");
  });

  it("one stored on a PDF page by an older build is not read — not shown chosen, carried to a new page or exported", () => {
    expect(frameTemplate([frame({ kind: "frame", v: 1, pdf: ref, template: "lined" })])).toBeNull();
  });
});
