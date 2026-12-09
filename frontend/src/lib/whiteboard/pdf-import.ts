import type { ImportView } from "@/components/whiteboard/ImportPanel";
import { ApiError, uploadToTicket } from "@/lib/api";
import { boards, type BoardPagePayload } from "@/lib/whiteboard/api";
import { loadPdf, pdfFrameScreens, trimPdf } from "@/lib/whiteboard/pdf-file";
import { PDF_MAX_PAGES } from "@/lib/whiteboard/page-model";
import { WB } from "@/lib/whiteboard/strings";

/**
 * File mode's import: a PDF uploaded ONCE, whole, and every page of it added
 * as a PDF page in one request (`boards.addPdfPages`). A file past
 * `PDF_FILE_MODE_MAX_BYTES` once trimmed, one the server calls `too_large`, or
 * one pdf-lib cannot copy answers `{ fallback: true }`: the caller then runs
 * the old picture import (`pdfPages`), which stays for those (owner decision).
 * A refusal to show (`noRoom`, `corrupt`) is thrown as `PdfImportRefused`.
 */

/** The largest file (after trimming to 100 pages) kept whole as a PDF. */
export const PDF_FILE_MODE_MAX_BYTES = 20 * 1024 * 1024;

/** The most screens the server takes for one page (`screens.*` max 20). */
const MAX_SCREENS = 20;

/** The longest name the server takes (`name` max 255). */
const MAX_NAME = 255;

/** A refusal shown as it is: `message` is already the Arabic sentence. */
export class PdfImportRefused extends Error {
  constructor(message: string) {
    super(message);
    this.name = "PdfImportRefused";
  }
}

export type PdfImportDeps = {
  /** `board.max_pages - board.pages.length`. */
  roomLeft: number;
  upload(file: File): Promise<{ asset: string } | "too_large">;
  addPages(asset: string, name: string, screens: number[]): Promise<BoardPagePayload[]>;
  onProgress(view: ImportView): void;
};

export async function importPdfFile(file: File, deps: PdfImportDeps): Promise<{ pages: BoardPagePayload[]; capped?: number } | { fallback: true }> {
  deps.onProgress({ phase: "reading" });
  // `note`: why it goes in as pictures — only a size says «كبير»; a file pdf-lib cannot copy says nothing.
  const fallback = (note?: string) => {
    if (note) deps.onProgress({ phase: "reading", note });
    return { fallback: true } as const;
  };

  const doc = loadPdf(async () => file);
  let screens: number[];
  let count: number;
  let taken: number;
  try {
    try {
      count = await doc.pages();
    } catch (error) {
      // The teacher reads «corrupt»; the reason (a network error reads the same) goes to the console.
      console.warn("[whiteboard] PDF did not open", error);
      throw new PdfImportRefused(WB.errors.corrupt);
    }
    if (count < 1) throw new PdfImportRefused(WB.errors.corrupt);

    // The server refuses the whole file when it does not fit, so nothing is uploaded for it.
    // A file longer than one import takes is cut anyway: it fills the room the board has.
    taken = count > PDF_MAX_PAGES ? Math.min(PDF_MAX_PAGES, deps.roomLeft) : count;
    if (taken < 1 || taken > deps.roomLeft) throw new PdfImportRefused(WB.pdf.noRoom(deps.roomLeft));

    screens = [];
    for (let n = 1; n <= taken; n++) {
      const { width, height } = await doc.size(n);
      screens.push(Math.min(MAX_SCREENS, pdfFrameScreens(width, height)));
    }
  } finally {
    await doc.destroy();
  }

  let kept: File;
  try {
    kept = await trimPdf(file, taken);
  } catch (error) {
    // PDF.js opened it and pdf-lib cannot copy it (an owner-password PDF):
    // the picture import reads it as it always did — and it is not «big».
    console.warn("[whiteboard] PDF could not be kept whole; opening it as pictures", error);
    return fallback();
  }
  if (kept.size > PDF_FILE_MODE_MAX_BYTES) return fallback(WB.pdf.tooBig);

  const uploaded = await deps.upload(kept);
  if (uploaded === "too_large") return fallback(WB.pdf.tooBig);

  const pages = await deps.addPages(uploaded.asset, pdfName(file.name), screens);
  // `capped`: the file was longer than one import takes, as the picture import says it.
  return count > taken ? { pages, capped: taken } : { pages };
}

/** The name the pages carry: the file's, without `.pdf`, never empty, at most 255 characters. */
function pdfName(filename: string, max = MAX_NAME): string {
  return Array.from(filename.replace(/\.pdf$/i, "").trim()).slice(0, max).join("") || "PDF";
}

/**
 * Upload a whole PDF to a board: reserve → bytes → complete, as a picture goes
 * (`uploadBoardImage`), but kept a PDF. The server's size refusal, made before
 * any bytes, answers `"too_large"`; every other refusal is thrown.
 */
export async function uploadBoardPdf(boardUuid: string, tab: string, file: File): Promise<{ asset: string } | "too_large"> {
  let ticket: Awaited<ReturnType<typeof boards.requestFile>>;
  try {
    // `filename` is max 255 on the server too, `.pdf` included.
    ticket = await boards.requestFile(boardUuid, { tab, filename: `${pdfName(file.name, MAX_NAME - 4)}.pdf`, size: file.size });
  } catch (error) {
    if (error instanceof ApiError && (error.body as { code?: string } | null)?.code === "too_large") return "too_large";
    throw error;
  }
  // A file picked by its `.pdf` name alone may carry no type; the bytes go up as a PDF.
  await uploadToTicket(ticket.upload, file.type === "application/pdf" ? file : new File([file], file.name, { type: "application/pdf" }));
  const settled = await boards.completeFile(boardUuid, ticket.file.uuid);
  if (settled.status !== "ready") throw new PdfImportRefused(WB.errors.corrupt);
  return { asset: ticket.file.uuid };
}
