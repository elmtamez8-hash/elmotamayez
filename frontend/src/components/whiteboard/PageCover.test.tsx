import { act, fireEvent, render, screen } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";

// The package itself does not load under jsdom; the cover only reads the frame's height.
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

// A template is drawn on a canvas jsdom does not have: its url is faked.
const templateUrl = vi.fn(async (name: string) => `blob:template/${name}`);
vi.mock("@/lib/whiteboard/templates", () => ({ templateUrl: (name: string) => templateUrl(name) }));

import { PageCover, type PdfSource } from "@/components/whiteboard/PageCover";
import type { BoardApi } from "@/lib/whiteboard/excalidraw-api";
import { WB } from "@/lib/whiteboard/strings";

const api = {
  getAppState: () => ({ scrollX: 0, scrollY: 0, zoom: { value: 1 } }),
  getSceneElements: () => [],
  onScrollChange: () => () => undefined,
  onChange: () => () => undefined,
} as unknown as BoardApi;

const ref = (page: number) => ({ asset: "book-uuid", page, name: "book.pdf" });

function deferred() {
  let resolve!: (blob: Blob) => void;
  let reject!: (error: Error) => void;
  const promise = new Promise<Blob>((yes, no) => {
    resolve = yes;
    reject = no;
  });
  return { promise, resolve, reject };
}

/** The rule the cover writes for the board's root. */
const rule = () => document.querySelector("style")?.textContent ?? "";

let made: Map<string, Blob>;
let revoked: string[];

beforeEach(() => {
  const root = document.createElement("div");
  root.className = "wb-board";
  root.innerHTML = '<div class="excalidraw"></div>';
  document.body.appendChild(root);
  made = new Map();
  revoked = [];
  let next = 0;
  // jsdom has neither; each blob gets its own url.
  URL.createObjectURL = vi.fn((blob: Blob) => {
    const url = `blob:test/${++next}`;
    made.set(url, blob);
    return url;
  });
  URL.revokeObjectURL = vi.fn((url: string) => void revoked.push(url));
});

afterEach(() => {
  templateUrl.mockClear();
  document.body.innerHTML = "";
});

describe("PageCover draws a page's PDF page behind the ink", () => {
  it("as a blob url, the page's width wide and its own height tall, drawn once", async () => {
    const blob = new Blob(["page 2"], { type: "image/jpeg" });
    const source: PdfSource = { page: vi.fn(async () => blob) };
    render(<PageCover api={api} background="white" template="grid" pdf={{ ref: ref(2), source }} />);

    await vi.waitFor(() => expect(rule()).toMatch(/background-image: url\(blob:/));
    expect(source.page).toHaveBeenCalledWith(2, expect.any(Number), true);
    expect(rule()).toMatch(/background-size: var\(--wb-w, 0px\) auto/);
    expect(rule()).toMatch(/background-repeat: no-repeat/);
    // The template is ignored on a page that is a PDF page.
    expect(templateUrl).not.toHaveBeenCalled();
    expect(rule()).not.toMatch(/blob:template/);
  });

  it("keeps the page turned to when an earlier page's drawing finishes late", async () => {
    const three = deferred();
    const five = deferred();
    const source: PdfSource = { page: vi.fn((n: number) => (n === 3 ? three.promise : five.promise)) };
    const { rerender } = render(<PageCover api={api} background="white" template={null} pdf={{ ref: ref(3), source }} />);
    rerender(<PageCover api={api} background="white" template={null} pdf={{ ref: ref(5), source }} />);

    const pageFive = new Blob(["page 5"]);
    await act(async () => five.resolve(pageFive));
    await act(async () => three.resolve(new Blob(["page 3"])));

    const shown = /url\((blob:[^)]+)\)/.exec(rule())?.[1];
    expect(shown && made.get(shown)).toBe(pageFive);
    // Page 3's late drawing never got a url of its own to leak.
    expect([...made.values()].every((blob) => blob === pageFive)).toBe(true);
  });

  it("frees the url of the page it no longer shows", async () => {
    const source: PdfSource = { page: vi.fn(async (n: number) => new Blob([`page ${n}`])) };
    const { rerender, unmount } = render(<PageCover api={api} background="white" template={null} pdf={{ ref: ref(1), source }} />);
    await vi.waitFor(() => expect(made.size).toBe(1));
    const first = [...made.keys()][0];

    // Beyond the page on each side (those are kept for a straight-through turn).
    rerender(<PageCover api={api} background="white" template={null} pdf={{ ref: ref(3), source }} />);
    await vi.waitFor(() => expect(made.size).toBe(2));
    expect(revoked).toEqual([first]);

    unmount();
    expect(revoked).toEqual([...made.keys()]);
  });

  it("says so when the page cannot be drawn, and draws it again on «إعادة المحاولة»", async () => {
    const page = vi.fn().mockRejectedValueOnce(new Error("worker died: secret detail")).mockResolvedValue(new Blob(["ok"]));
    render(<PageCover api={api} background="white" template={null} pdf={{ ref: ref(4), source: { page } }} />);

    const alert = await screen.findByRole("alert");
    // The strip the message sits in never blocks the canvas; the message itself is clickable.
    const strip = screen.getByTestId("pdf-failed");
    expect(strip.className).toContain("pointer-events-none");
    expect(alert.closest(".pointer-events-auto")).not.toBeNull();
    expect(alert.textContent).toContain(WB.pdf.failed);
    expect(alert.textContent).not.toContain("secret detail");

    fireEvent.click(screen.getByRole("button", { name: WB.pdf.retry }));
    await vi.waitFor(() => expect(rule()).toMatch(/background-image: url\(blob:/));
    expect(page).toHaveBeenCalledTimes(2);
    expect(screen.queryByRole("alert")).toBeNull();
  });

  it("reading straight through: shows the pages before and after on the cover, and a turn reuses the page after's url", async () => {
    const blobs = new Map<number, Blob>();
    const page = vi.fn(async (n: number) => blobs.set(n, new Blob([`page ${n}`])).get(n)!);
    const urlOf = (n: number) => [...made].find(([, blob]) => blob === blobs.get(n))?.[0];
    // An A4 page: 1920 wide is ~2716 tall — three screens of frame.
    const source: PdfSource = { page, size: vi.fn(async () => ({ width: 595, height: 842 })) };
    const cover = () => document.querySelector<HTMLElement>(".excalidraw > div[aria-hidden]")!;
    const { rerender, unmount } = render(<PageCover api={api} background="white" template={null} pdf={{ ref: ref(2), source, prev: true, next: true }} />);

    await vi.waitFor(() => expect(cover().style.backgroundImage.match(/url\(/g)).toHaveLength(2));
    expect(cover().style.backgroundImage).toContain(urlOf(3));
    expect(cover().style.backgroundImage).toContain(urlOf(1));
    // The page before ends one gap above where its own frame (3 screens) would end.
    expect(cover().style.backgroundPosition).toContain("3288");
    const after = urlOf(3)!;

    page.mockClear();
    rerender(<PageCover api={api} background="white" template={null} pdf={{ ref: ref(3), source, prev: true, next: true }} />);
    // Page 3 is shown at once from what was already drawn; only page 4 is drawn anew, and page 1 is freed.
    await vi.waitFor(() => expect(made.size).toBe(4));
    expect(rule()).toContain(`url(${after})`);
    expect(page.mock.calls.map(([n]) => n)).toEqual([4]);
    expect(revoked).toEqual([urlOf(1)]);

    unmount();
    expect(revoked.sort()).toEqual([...made.keys()].sort());
  });

  it("still draws the template on a page that is not a PDF page", async () => {
    render(<PageCover api={api} background="white" template="grid" pdf={null} />);
    await vi.waitFor(() => expect(rule()).toContain("background-image: url(blob:template/grid)"));
    expect(rule()).toContain("background-size: var(--wb-w, 0px) calc(");
    expect(rule()).not.toMatch(/no-repeat/);
  });
});
