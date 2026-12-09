import { PDFDocument } from "pdf-lib";
import { beforeEach, describe, expect, it, vi } from "vitest";

/*
| File mode's import (task 6). PDF.js needs a Worker, which jsdom has not, so
| `loadPdf` is answered by pdf-lib here; `trimPdf` is the real one, wrapped so a
| test can hand back a file of another size.
*/
vi.mock("@/lib/whiteboard/pdf-file", async (importOriginal) => {
  const real = await importOriginal<typeof import("@/lib/whiteboard/pdf-file")>();
  return {
    ...real,
    trimPdf: vi.fn(real.trimPdf),
    loadPdf: (bytes: () => Promise<Blob | null>) => {
      const open = (async () => {
        const blob = await bytes();
        return PDFDocument.load(new Uint8Array(await blob!.arrayBuffer()));
      })();
      open.catch(() => undefined);
      return {
        destroy: vi.fn(async () => undefined),
        pages: async () => (await open).getPageCount(),
        size: async (n: number) => {
          const page = (await open).getPage(n - 1);
          const { width, height } = page.getSize();
          return page.getRotation().angle % 180 === 0 ? { width, height } : { width: height, height: width };
        },
        page: vi.fn(),
      };
    },
  };
});

vi.mock("@/lib/whiteboard/api", () => ({
  boards: { requestFile: vi.fn(), completeFile: vi.fn() },
}));

vi.mock("@/lib/api", async (importOriginal) => {
  const real = await importOriginal<typeof import("@/lib/api")>();
  return { ...real, uploadToTicket: vi.fn(async () => undefined) };
});

import { ApiError, uploadToTicket } from "@/lib/api";
import { boards, type BoardPagePayload } from "@/lib/whiteboard/api";
import { trimPdf } from "@/lib/whiteboard/pdf-file";
import { PDF_FILE_MODE_MAX_BYTES, PdfImportRefused, importPdfFile, uploadBoardPdf } from "@/lib/whiteboard/pdf-import";
import { WB } from "@/lib/whiteboard/strings";

const A4 = [595, 842] as const;

async function pdf(pages: number, name = "book.pdf", size: readonly [number, number] = A4): Promise<File> {
  const doc = await PDFDocument.create();
  for (let i = 0; i < pages; i++) doc.addPage([size[0], size[1]]);
  return new File([(await doc.save()) as BlobPart], name, { type: "application/pdf" });
}

async function pageCount(file: File): Promise<number> {
  return (await PDFDocument.load(new Uint8Array(await file.arrayBuffer()))).getPageCount();
}

const page = (n: number) => ({ uuid: `p${n}`, position: n, version: 1, scene: "{}", background_file: null }) as BoardPagePayload;

function deps(over: Partial<Parameters<typeof importPdfFile>[1]> = {}) {
  const base = {
    roomLeft: 300,
    upload: vi.fn(async (_file: File): Promise<{ asset: string } | "too_large"> => ({ asset: "asset-1" })),
    addPages: vi.fn(async (_asset: string, _name: string, screens: number[]) => screens.map((_, i) => page(i + 1))),
    onProgress: vi.fn(),
  };
  // Every override here is a `vi.fn` too.
  return { ...base, ...over } as typeof base;
}

beforeEach(() => vi.clearAllMocks());

describe("importPdfFile", () => {
  it("uploads a 3-page file once and adds its pages in one request", async () => {
    const d = deps();
    const out = await importPdfFile(await pdf(3), d);

    expect(d.upload).toHaveBeenCalledTimes(1);
    expect(d.addPages).toHaveBeenCalledTimes(1);
    expect(d.addPages).toHaveBeenCalledWith("asset-1", "book", [3, 3, 3]);
    expect(out).toEqual({ pages: [page(1), page(2), page(3)] });
  });

  it("uploads only the first 300 pages of a 320-page file", async () => {
    const d = deps();
    await importPdfFile(await pdf(320, "long.pdf", [1920, 1080]), d);

    expect(d.upload).toHaveBeenCalledTimes(1);
    expect(await pageCount(d.upload.mock.calls[0][0])).toBe(300);
    expect(d.addPages.mock.calls[0][2]).toHaveLength(300);
    expect(await importPdfFile(await pdf(320, "long.pdf", [1920, 1080]), deps())).toMatchObject({ capped: 300 });
    expect(await importPdfFile(await pdf(3), deps())).not.toHaveProperty("capped");
    // A board already holding a page: the long file fills the room left instead of being refused.
    expect(await importPdfFile(await pdf(320, "long.pdf", [1920, 1080]), deps({ roomLeft: 299 }))).toMatchObject({ capped: 299 });
  });

  it("uploads nothing when the board has no room for the file", async () => {
    const d = deps({ roomLeft: 2 });

    await expect(importPdfFile(await pdf(3), d)).rejects.toThrow(new PdfImportRefused(WB.pdf.noRoom(2)));
    expect(d.upload).not.toHaveBeenCalled();
    expect(d.addPages).not.toHaveBeenCalled();
  });

  it("falls back to pictures, with no upload, when the trimmed file is over 20 MB", async () => {
    vi.mocked(trimPdf).mockResolvedValueOnce(new File([new Uint8Array(21 * 1024 * 1024)], "big.pdf", { type: "application/pdf" }));
    const d = deps();

    expect(await importPdfFile(await pdf(3), d)).toEqual({ fallback: true });
    expect(d.upload).not.toHaveBeenCalled();
    expect(d.onProgress).toHaveBeenCalledWith(expect.objectContaining({ note: WB.pdf.tooBig }));
    expect(PDF_FILE_MODE_MAX_BYTES).toBe(20 * 1024 * 1024);
  });

  it("falls back to pictures when the server calls the file too large", async () => {
    const d = deps({ upload: vi.fn(async () => "too_large" as const) });

    expect(await importPdfFile(await pdf(3), d)).toEqual({ fallback: true });
    expect(d.addPages).not.toHaveBeenCalled();
    expect(d.onProgress).toHaveBeenCalledWith(expect.objectContaining({ note: WB.pdf.tooBig }));
  });

  it("refuses bytes that are not a PDF, with no upload", async () => {
    const d = deps();
    const file = new File(["not a pdf at all"], "fake.pdf", { type: "application/pdf" });

    await expect(importPdfFile(file, d)).rejects.toThrow(new PdfImportRefused(WB.errors.corrupt));
    expect(d.upload).not.toHaveBeenCalled();
  });

  it("falls back when pdf-lib cannot copy a file PDF.js opened (an owner-password PDF)", async () => {
    vi.mocked(trimPdf).mockRejectedValueOnce(new Error("EncryptedPDFError"));
    const warn = vi.spyOn(console, "warn").mockImplementation(() => undefined);
    const d = deps();

    expect(await importPdfFile(await pdf(3), d)).toEqual({ fallback: true });
    expect(d.upload).not.toHaveBeenCalled();
    // Not «big»: the file is small, pdf-lib just cannot copy it. The reason goes to the console.
    expect(d.onProgress).not.toHaveBeenCalledWith(expect.objectContaining({ note: WB.pdf.tooBig }));
    expect(warn).toHaveBeenCalledWith(expect.any(String), expect.objectContaining({ message: "EncryptedPDFError" }));
    warn.mockRestore();
  });

  it("never asks the server for more than 20 screens for one page", async () => {
    const d = deps();
    await importPdfFile(await pdf(1, "scroll.pdf", [100, 10_000]), d);

    expect(d.addPages.mock.calls[0][2]).toEqual([20]);
  });

  it("keeps a name the server takes: never empty, at most 255 characters", async () => {
    const d = deps();
    await importPdfFile(await pdf(1, ".pdf"), d);
    await importPdfFile(await pdf(1, `${"ب".repeat(300)}.pdf`), d);

    expect(d.addPages.mock.calls[0][1]).toBe("PDF");
    expect(d.addPages.mock.calls[1][1]).toHaveLength(255);
  });
});

describe("uploadBoardPdf", () => {
  it("reserves, sends and completes the file, and answers its asset", async () => {
    vi.mocked(boards.requestFile).mockResolvedValueOnce({ file: { uuid: "a-1" }, upload: { url: "u", method: "PUT", headers: {} } });
    vi.mocked(boards.completeFile).mockResolvedValueOnce({ uuid: "a-1", status: "ready" });
    const file = await pdf(1);

    expect(await uploadBoardPdf("board", "tab", file)).toEqual({ asset: "a-1" });
    expect(boards.requestFile).toHaveBeenCalledWith("board", { tab: "tab", filename: "book.pdf", size: file.size });
    expect(uploadToTicket).toHaveBeenCalledTimes(1);
  });

  it("answers too_large when the server refuses the size before any bytes", async () => {
    vi.mocked(boards.requestFile).mockRejectedValueOnce(new ApiError("big", 422, { code: "too_large" }));

    expect(await uploadBoardPdf("board", "tab", await pdf(1))).toBe("too_large");
    expect(uploadToTicket).not.toHaveBeenCalled();
  });

  it("lets every other refusal through", async () => {
    vi.mocked(boards.requestFile).mockRejectedValueOnce(new ApiError("locked", 423, { code: "locked" }));

    await expect(uploadBoardPdf("board", "tab", await pdf(1))).rejects.toBeInstanceOf(ApiError);
  });
});

