import { parseScene, type BoardPagePayload } from "@/lib/whiteboard/api";
import type { PdfRef } from "@/lib/whiteboard/custom-data";
import { pdfOnFrame } from "@/lib/whiteboard/page-model";

/**
 * The board's pages, restored for the canvas only when first READ.
 *
 * Opening a board used to run Excalidraw's `restoreElements` (with text
 * re-measured) on every page before the first one showed — the slow part of a
 * 100-page board. A page is now parsed at once (plain JSON) and restored the
 * first time it is shown, saved or drawn as a thumbnail; the pictures of every
 * page are still read up front, from the parsed scene, so a class never waits
 * for one (T072).
 *
 * A `Map` so every reader in the canvas keeps its `get` / `set` / `delete`.
 * ⚠️ WALKING IT RESTORES EVERY PAGE FIRST (`values`, `entries`, `forEach`,
 * `size`, `new Map(store)`): a copy of only the pages shown so far was a board
 * PDF with blank pages (caught in review).
 *
 * A page can also be PENDING: the board opens on its first screen and the rest
 * arrive behind it (`fill`). A pending page reads as absent (`get` → undefined),
 * and walking the store while any is pending THROWS — the same blank-PDF bug,
 * one level down. Wait for `pending() === 0` first.
 *
 * ⚠️ A page that ARRIVES is kept as its JSON text and parsed when first read:
 * parsing all of them in `fill` was one 0.85 s freeze on a 4× slowed CPU (27
 * pages, 7.8 MB, measured 2026-12-08). Their pictures are read with
 * `pictureIdsSoon`, one page per task.
 */
export class PageStore<E> extends Map<string, readonly E[]> {
  /** Pages not restored yet: their elements, or their scene text not parsed yet. */
  private parsed = new Map<string, readonly unknown[] | string>();
  private waiting = new Set<string>();
  private restore: (elements: readonly unknown[]) => readonly E[] = () => [];

  static of<E>(pages: BoardPagePayload[], restore: (elements: readonly unknown[]) => readonly E[]): PageStore<E> {
    const store = new PageStore<E>();
    store.restore = restore;
    for (const page of pages) {
      if (page.scene === null) store.waiting.add(page.uuid);
      else store.parsed.set(page.uuid, parseScene(page).elements);
    }
    return store;
  }

  /** Pages that arrived after the opening; only a page still pending is written. Returns those. */
  fill<P extends BoardPagePayload>(pages: readonly P[]): P[] {
    const filled = pages.filter((page) => this.waiting.has(page.uuid) && page.scene !== null);
    for (const page of filled) {
      this.waiting.delete(page.uuid);
      this.parsed.set(page.uuid, page.scene!);
    }
    return filled;
  }

  /** How many pages have not arrived yet. */
  pending(): number {
    return this.waiting.size;
  }

  /** The pages whose scene is here already (none pending), so the rest of the board need not carry it. Walks nothing. */
  held(): string[] {
    return [...this.parsed.keys(), ...super.keys()];
  }

  isPending(uuid: string): boolean {
    return this.waiting.has(uuid);
  }

  /** A page's parsed elements, not restored (parsing its text on first ask). */
  private elementsOf(uuid: string): readonly unknown[] | undefined {
    const held = this.parsed.get(uuid);
    if (typeof held !== "string") return held;
    const elements = parseScene({ uuid, position: 0, version: 0, scene: held, background_file: null }).elements;
    this.parsed.set(uuid, elements);
    return elements;
  }

  override get(uuid: string): readonly E[] | undefined {
    const waiting = this.elementsOf(uuid);
    if (waiting !== undefined) {
      this.parsed.delete(uuid);
      super.set(uuid, this.restore(waiting));
    }
    return super.get(uuid);
  }

  override has(uuid: string): boolean {
    return this.parsed.has(uuid) || super.has(uuid);
  }

  override set(uuid: string, elements: readonly E[]): this {
    this.parsed?.delete(uuid); // `parsed` is not there yet while `Map`'s own constructor runs
    this.waiting?.delete(uuid);
    return super.set(uuid, elements);
  }

  override delete(uuid: string): boolean {
    const waiting = this.parsed.delete(uuid) || this.waiting.delete(uuid);
    return super.delete(uuid) || waiting;
  }

  private restoreAll(): void {
    if (this.waiting.size > 0) throw new Error(`${this.waiting.size} pages have not arrived: wait for them before walking the board`);
    for (const uuid of [...this.parsed.keys()]) this.get(uuid);
  }

  override get size(): number {
    this.restoreAll();
    return super.size;
  }

  override entries(): MapIterator<[string, readonly E[]]> {
    this.restoreAll();
    return super.entries();
  }

  override values(): MapIterator<readonly E[]> {
    this.restoreAll();
    return super.values();
  }

  override keys(): MapIterator<string> {
    this.restoreAll();
    return super.keys();
  }

  override [Symbol.iterator](): MapIterator<[string, readonly E[]]> {
    return this.entries();
  }

  override forEach(fn: (value: readonly E[], key: string, map: Map<string, readonly E[]>) => void, thisArg?: unknown): void {
    this.restoreAll();
    super.forEach(fn, thisArg);
  }

  /** Whether the page was restored already — a thumbnail key may read it only then. */
  isRestored(uuid: string): boolean {
    return super.has(uuid);
  }

  /** The PDF page a page is (its frame's `customData.pdf`), read without restoring it; null for any other page. */
  pdfOf(uuid: string): PdfRef | null {
    const held = this.parsed.get(uuid);
    // ponytail: a text that never says "pdf" names no PDF — skipped unparsed, so the page list never parses every page.
    if (typeof held === "string" && !held.includes('"pdf"')) return null;
    const elements = this.elementsOf(uuid) ?? super.get(uuid); // super: no restore
    return elements ? pdfOnFrame(elements as Parameters<typeof pdfOnFrame>[0]) : null;
  }

  /**
   * Every PDF the pages are pages of (all of them, or those named), each once,
   * read without restoring a page. A page not arrived yet names none: the caller
   * asks again for the pages `fill` brings.
   */
  pdfAssets(only?: readonly string[]): string[] {
    const uuids = only ?? [...this.parsed.keys(), ...super.keys()]; // super: no restore
    return [...new Set(uuids.flatMap((uuid) => this.pdfOf(uuid)?.asset ?? []))];
  }

  /** Every picture the pages use (all of them, or those named, in that order), restored or not. */
  pictureIds(only?: readonly string[]): string[] {
    const ids = (elements: readonly unknown[]) =>
      (elements as { type?: string; fileId?: string | null; isDeleted?: boolean }[]).flatMap((e) =>
        e.type === "image" && !e.isDeleted && e.fileId && !e.fileId.startsWith("template:") ? [e.fileId] : [],
      );
    if (only) return only.flatMap((uuid) => ids(this.elementsOf(uuid) ?? super.get(uuid) ?? [])); // super: no restore
    return [...[...this.parsed.keys()].flatMap((uuid) => ids(this.elementsOf(uuid)!)), ...[...super.values()].flatMap((elements) => ids(elements))]; // super: no restore
  }

  /** `pictureIds(only)`, parsing one page per task so the screen keeps drawing between them. */
  async pictureIdsSoon(only: readonly string[]): Promise<string[]> {
    const found: string[] = [];
    for (const uuid of only) {
      found.push(...this.pictureIds([uuid]));
      await new Promise((resolve) => setTimeout(resolve, 0));
    }
    return found;
  }
}
