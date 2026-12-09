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
import { pdfFrameScreens, pdfPageId, pdfPageOf, pdfRenders, renderQueue, renderWidth, trimPdf } from "@/lib/whiteboard/pdf-file";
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
  it("never go to the picture cache: the page is drawn from the file for each export and not kept", () => {
    expect(pagePictureIds([frame({ kind: "frame", v: 1, pdf: ref })])).toEqual([]);
  });
});

describe("the page of an invalid PDF name", () => {
  it("is not read", () => {
    expect(pdfOnFrame([frame({ kind: "frame", v: 1, pdf: { ...ref, page: 0 } })])).toBeNull();
    expect(pdfOnFrame([frame({ kind: "frame", v: 1, pdf: { ...ref, page: 301 } })])).toBeNull();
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
    // Closed for good: a thumbnail still queued never downloads the file again.
    await expect(file.page(2, 320)).rejects.toThrow();
    await expect(file.pages()).rejects.toThrow();
  });

  it("does not remember a failed download: the next ask fetches again", async () => {
    const pdf = { numPages: 3, getPage: vi.fn() };
    vi.doMock("@/lib/whiteboard/pdf-pages", () => ({ openPdf: async () => ({ pdf, task: { destroy: vi.fn() } }) }));
    vi.resetModules();
    const { loadPdf } = await import("@/lib/whiteboard/pdf-file");
    const bytes = vi.fn().mockRejectedValueOnce(new Error("offline")).mockResolvedValue(new Blob(["pdf"]));

    const file = loadPdf(bytes);
    await expect(file.pages()).rejects.toThrow("offline");
    await expect(file.pages()).resolves.toBe(3);
    expect(bytes).toHaveBeenCalledTimes(2);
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

describe("pdfRenders — the page shown goes first", () => {
  it("asks the drawing of the page shown `first`, and promotes one a prefetch already asked for", async () => {
    const draw = vi.fn(async () => new Blob(["x"]));
    const promote = vi.fn();
    const renders = pdfRenders(draw, promote);
    await renders.page("a", 3, 3840); // a neighbour, drawn ahead
    expect(draw).toHaveBeenLastCalledWith("a", 3, 3840, false);
    await renders.page("a", 3, 3840, true); // now shown: the same drawing, moved to the front if it still waits
    expect(draw).toHaveBeenCalledTimes(1);
    expect(promote).toHaveBeenCalledWith("a", 3, 3840);
    await renders.page("a", 4, 3840, true);
    expect(draw).toHaveBeenLastCalledWith("a", 4, 3840, true);
  });
});

describe("renderQueue — one drawing at a time per PDF", () => {
  const gate = () => {
    let open!: () => void;
    const shut = new Promise<void>((resolve) => (open = resolve));
    return { shut, open };
  };
  const flush = () => new Promise((resolve) => setTimeout(resolve, 0));

  it("never draws two at once, and the page shown jumps ahead of every prefetch still waiting", async () => {
    const queue = renderQueue();
    const order: string[] = [];
    let running = 0;
    let most = 0;
    const first = gate();
    const job = (name: string, wait?: Promise<void>) => async () => {
      running++;
      most = Math.max(most, running);
      order.push(name);
      await wait;
      running--;
      return new Blob([name]);
    };

    const all = [
      queue.add("1", job("1", first.shut)), // drawing now
      queue.add("2", job("2")),
      queue.add("3", job("3")),
      queue.add("4", job("4")),
    ];
    queue.promote("3"); // turned to page 3 while it waited
    all.push(queue.add("9", job("9"), true)); // the page shown, asked first
    expect(queue.waiting()).toBe(4);
    first.open();
    await Promise.all(all);

    expect(order).toEqual(["1", "9", "3", "2", "4"]);
    expect(most).toBe(1);
  });

  it("gives the same drawing to a second ask while it waits, and moves it to the front when that ask is `first`", async () => {
    const queue = renderQueue();
    const hold = gate();
    const order: string[] = [];
    const job = (name: string, wait?: Promise<void>) => async () => {
      order.push(name);
      await wait;
      return new Blob([name]);
    };
    const a = queue.add("a", job("a", hold.shut));
    const b = queue.add("b", job("b"));
    const c = queue.add("c", job("c"));
    const again = queue.add("c", job("c-again"), true);
    expect(again).toBe(c);
    hold.open();
    await Promise.all([a, b, c]);
    expect(order).toEqual(["a", "c", "b"]);
  });

  it("lets a failed drawing fail alone: the ones behind it still draw", async () => {
    const queue = renderQueue();
    const broken = queue.add("1", async () => {
      throw new Error("toBlob gave null");
    });
    const next = queue.add("2", async () => new Blob(["2"]));
    await expect(broken).rejects.toThrow("toBlob gave null");
    await expect(next).resolves.toBeInstanceOf(Blob);
  });

  it("refuses what still waits once closed, and anything asked after", async () => {
    const queue = renderQueue();
    const hold = gate();
    const running = queue.add("1", async () => {
      await hold.shut;
      return new Blob(["1"]);
    });
    const waiting = queue.add("2", vi.fn(async () => new Blob(["2"])));
    queue.close();
    await expect(waiting).rejects.toThrow();
    await expect(queue.add("3", async () => new Blob(["3"]))).rejects.toThrow();
    hold.open();
    await expect(running).resolves.toBeInstanceOf(Blob);
    await flush();
    expect(queue.waiting()).toBe(0);
  });

  it("drops only the waiting drawings asked for, never the one drawing", async () => {
    const queue = renderQueue();
    const hold = gate();
    const running = queue.add("a:1", async () => {
      await hold.shut;
      return new Blob(["1"]);
    });
    const stale = queue.add("a:2", vi.fn(async () => new Blob(["2"])));
    const kept = queue.add("b:2", async () => new Blob(["b"]));
    queue.drop((key) => key.startsWith("a:"));
    await expect(stale).rejects.toThrow();
    hold.open();
    await expect(running).resolves.toBeInstanceOf(Blob);
    await expect(kept).resolves.toBeInstanceOf(Blob);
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
