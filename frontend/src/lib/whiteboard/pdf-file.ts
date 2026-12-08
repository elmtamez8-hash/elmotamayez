import { openPdf } from "@/lib/whiteboard/pdf-pages";
import { PAGE_HEIGHT, PAGE_WIDTH } from "@/lib/whiteboard/page-model";

/**
 * A PDF kept whole on the server and drawn IN THE BROWSER, one page at a time
 * (file mode). Pure helpers here; the picture of a page goes in at export time
 * only (`withPdfImages` in `excalidraw-api.ts`) — the id below is never saved
 * in a page's `fileIds`.
 */

/** The most pixels one drawn page may have. */
const MAX_PIXELS = 16_000_000;

/** The id a PDF page's picture goes by in the picture cache: `pdfpage:<asset>:<page>:v1`. */
export function pdfPageId(ref: { asset: string; page: number }): string {
  return `pdfpage:${ref.asset}:${ref.page}:v1`;
}

export function pdfPageOf(id: string): { asset: string; page: number } | null {
  const match = /^pdfpage:([^:]+):(\d+):v1$/.exec(id);
  return match ? { asset: match[1], page: Number(match[2]) } : null;
}

/**
 * How wide a page is drawn: twice the board's page width, but never so many
 * pixels that the page passes 16 million (a tall A4 is narrower than a wide slide).
 */
export function renderWidth(width: number, height: number): number {
  return Math.floor(Math.min(2 * PAGE_WIDTH, Math.sqrt((MAX_PIXELS * width) / height)));
}

/** The width a PDF page is asked for on the live board: `page()` clamps it to the pixel cap. */
export const PDF_SHOWN_WIDTH = 2 * PAGE_WIDTH;

/** The width a PDF page is drawn at for the pages list's small picture (`pageThumbnail` is ≤ 320 px). */
export const PDF_THUMB_WIDTH = 320;

/**
 * The drawn pages kept for the live board: the page shown and the two on each
 * side, five at most. A page used again is the newest; past five, the one used
 * longest ago is forgotten. A drawing that failed is never kept, so the next ask
 * («إعادة المحاولة») draws it again. Blobs only: the url of the page SHOWN is
 * `PageCover`'s, made when it is shown and revoked when it is not.
 */
export function pdfRenders(
  draw: (asset: string, page: number, width: number, first: boolean) => Promise<Blob>,
  promote: (asset: string, page: number, width: number) => void = () => undefined,
  max = 5,
) {
  const kept = new Map<string, Promise<Blob>>();
  return {
    /** `first`: the page SHOWN — drawn before any prefetch still waiting, even one asked for earlier. */
    page(asset: string, page: number, width: number, first = false): Promise<Blob> {
      const key = `${asset}:${page}:${width}`;
      let drawn = kept.get(key);
      if (drawn) {
        kept.delete(key);
        if (first) promote(asset, page, width);
      } else {
        const attempt = draw(asset, page, width, first);
        attempt.catch(() => {
          if (kept.get(key) === attempt) kept.delete(key);
        });
        drawn = attempt;
      }
      kept.set(key, drawn);
      while (kept.size > max) kept.delete(kept.keys().next().value as string);
      return drawn;
    },
    size: () => kept.size,
  };
}

/** The screens a page of this shape needs at the board's width — as `withPagePicture` counts them. */
export function pdfFrameScreens(width: number, height: number): number {
  const scaled = Math.round((height * PAGE_WIDTH) / Math.max(1, width));
  return Math.max(1, Math.ceil(scaled / PAGE_HEIGHT));
}

/**
 * A PDF's drawings, ONE AT A TIME: five drawn at once near the 16M-pixel cap was
 * ~320 MB of canvases, past what an iPad's Safari gives a tab (a blank page or a
 * null `toBlob`, in front of the class). A job asked `first` (the page shown) goes
 * ahead of every job still waiting; asked again while it waits, a job is the same
 * job, and `first` moves it to the front. A failed job never holds back the ones
 * behind it. `close()` refuses everything still waiting and anything asked later.
 */
export function renderQueue() {
  type Job = { key: string; run: () => Promise<Blob>; resolve: (blob: Blob) => void; reject: (error: unknown) => void; done: Promise<Blob> };
  let waiting: Job[] = [];
  let busy = false;
  let closed = false;

  const toFront = (job: Job) => {
    waiting = [job, ...waiting.filter((other) => other !== job)];
  };
  const pump = async () => {
    if (busy) return;
    busy = true;
    try {
      for (let job = waiting.shift(); job; job = waiting.shift()) {
        try {
          job.resolve(await job.run());
        } catch (error) {
          job.reject(error);
        }
      }
    } finally {
      busy = false;
    }
  };

  return {
    add(key: string, run: () => Promise<Blob>, first = false): Promise<Blob> {
      if (closed) return Promise.reject(new Error("The PDF was closed."));
      const queued = waiting.find((job) => job.key === key);
      if (queued) {
        if (first) toFront(queued);
        return queued.done;
      }
      let resolve!: (blob: Blob) => void;
      let reject!: (error: unknown) => void;
      const done = new Promise<Blob>((ok, fail) => {
        resolve = ok;
        reject = fail;
      });
      const job = { key, run, resolve, reject, done };
      if (first) waiting.unshift(job);
      else waiting.push(job);
      void pump();
      return done;
    },
    /** A job still waiting goes to the front; one drawing or drawn is left alone. */
    promote(key: string): void {
      const queued = waiting.find((job) => job.key === key);
      if (queued) toFront(queued);
    },
    close(): void {
      closed = true;
      const refused = waiting;
      waiting = [];
      for (const job of refused) job.reject(new Error("The PDF was closed."));
    },
    /** Refuses the jobs still waiting whose key matches; one drawing is left alone. */
    drop(match: (key: string) => boolean): void {
      const refused = waiting.filter((job) => match(job.key));
      waiting = waiting.filter((job) => !match(job.key));
      for (const job of refused) job.reject(new Error("The drawing is no longer wanted."));
    },
    waiting: () => waiting.length,
  };
}

/**
 * ⚠️ ONE QUEUE FOR EVERY PDF OF THE TAB, not one per file: a board with three PDFs
 * drew three pages at once — the ~320 MB of canvases `renderQueue` exists to avoid.
 */
const drawings = renderQueue();
let opened = 0;

/**
 * Open once per file, on the worker `pdf-pages.ts` already builds. `bytes`
 * answers the file's bytes (null when they are gone) and runs on first use.
 */
export function loadPdf(bytes: () => Promise<Blob | null>) {
  const id = `${++opened}:`; // this file's jobs in the shared queue
  let doc: ReturnType<typeof openPdf> | null = null;
  // The bytes, kept only until the file opens: a failed OPEN tries again without
  // downloading 20 MB again; a failed download is asked again.
  let download: Promise<Blob> | null = null;
  let destroyed = false;
  const fetchBytes = () => {
    download ??= bytes().then((blob) => {
      if (!blob) throw new Error("The PDF file is not available.");
      return blob;
    });
    download.catch(() => (download = null));
    return download;
  };
  const open = () => {
    // Closed: nothing reopens it (a queued thumbnail must not download the file again).
    if (destroyed) return Promise.reject(new Error("The PDF was closed."));
    if (!doc) {
      const attempt = (async () => openPdf(new Uint8Array(await (await fetchBytes()).arrayBuffer())))();
      doc = attempt;
      attempt.then(
        () => (download = null),
        // A failed open is tried again by the next ask.
        () => {
          if (doc === attempt) doc = null;
        },
      );
    }
    return doc;
  };

  return {
    /** Frees the document (the worker stays: it is the tab's). */
    async destroy(): Promise<void> {
      destroyed = true;
      drawings.drop((key) => key.startsWith(id));
      download = null;
      const current = doc;
      doc = null;
      if (current) await current.then(({ task }) => task.destroy(), () => undefined);
    },

    async pages(): Promise<number> {
      return (await open()).pdf.numPages;
    },

    async size(n: number): Promise<{ width: number; height: number }> {
      const page = await (await open()).pdf.getPage(n);
      const { width, height } = page.getViewport({ scale: 1 });
      page.cleanup();
      return { width, height };
    },

    /**
     * Page `n` as a JPEG (quality 0.85), `width` pixels wide at most: never past
     * `renderWidth`'s pixel cap. Drawn through the file's one queue (`renderQueue`).
     */
    page(n: number, width: number, first = false): Promise<Blob> {
      if (destroyed) return Promise.reject(new Error("The PDF was closed."));
      return drawings.add(`${id}${n}:${width}`, () => draw(n, width), first);
    },

    /** The drawing of page `n` at `width`, if still waiting, goes next. */
    promote(n: number, width: number): void {
      drawings.promote(`${id}${n}:${width}`);
    },

    /**
     * Drawings at `width` still waiting for a page not in `pages` are dropped: a
     * teacher turning pages fast queued five 16-megapixel drawings per turn, and
     * the queue drew every one of them before the page now shown.
     */
    keepOnly(width: number, pages: ReadonlySet<number>): void {
      drawings.drop((key) => {
        if (!key.startsWith(id)) return false;
        const [n, w] = key.slice(id.length).split(":").map(Number);
        return w === width && !pages.has(n);
      });
    },
  };

  async function draw(n: number, width: number): Promise<Blob> {
    const page = await (await open()).pdf.getPage(n);
    const base = page.getViewport({ scale: 1 });
    const viewport = page.getViewport({ scale: Math.min(width, renderWidth(base.width, base.height)) / base.width });
    const canvas = document.createElement("canvas");
    canvas.width = Math.round(viewport.width);
    canvas.height = Math.round(viewport.height);
    // "print": the "display" intent waits for animation frames a hidden tab never gives.
    await page.render({ canvas, viewport, intent: "print" }).promise;
    const blob = await new Promise<Blob | null>((resolve) => canvas.toBlob(resolve, "image/jpeg", 0.85));
    page.cleanup();
    canvas.width = 0;
    if (!blob) throw new Error("A PDF page could not be drawn.");
    return blob;
  }
}

/** The first `max` pages of a PDF as a file of their own; a file no longer than that comes back as it is. */
export async function trimPdf(file: File, max: number): Promise<File> {
  const { PDFDocument } = await import("pdf-lib");
  const source = await PDFDocument.load(await file.arrayBuffer());
  if (source.getPageCount() <= max) return file;
  const kept = await PDFDocument.create();
  const pages = await kept.copyPages(source, Array.from({ length: max }, (_, i) => i));
  for (const page of pages) kept.addPage(page);
  return new File([(await kept.save()) as BlobPart], file.name, { type: "application/pdf" });
}
