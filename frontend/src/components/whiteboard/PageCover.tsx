"use client";

import { useEffect, useRef, useState } from "react";
import { createPortal } from "react-dom";

import { Alert } from "@/components/ui/Alert";
import { Button } from "@/components/ui/Button";
import type { PdfRef } from "@/lib/whiteboard/custom-data";
import { pageScreens, type BoardApi } from "@/lib/whiteboard/excalidraw-api";
import { BACKGROUNDS, PAGE_HEIGHT, PAGE_WIDTH, PDF_FLOW_GAP, type BoardBackground } from "@/lib/whiteboard/page-model";
import { PDF_SHOWN_WIDTH, pdfFrameScreens } from "@/lib/whiteboard/pdf-file";
import { WB } from "@/lib/whiteboard/strings";
import { templateUrl, type TemplateName } from "@/lib/whiteboard/templates";

/** Draws page `n` of the page's PDF, `width` pixels wide at most (a fake in tests). */
export type PdfSource = {
  page(n: number, width: number, first?: boolean): Promise<Blob>;
  /** Page `n`'s own shape; without it the pages around are not shown. */
  size?(n: number): Promise<{ width: number; height: number }>;
};

type Picture = { url: string; frame: number | null };

/**
 * The drawn PDF pages this cover shows — the page shown, and with `prev` / `next`
 * the pages before and after it (reading straight through) — as blob urls with
 * `frame`, the frame height that page is given (scene units, when its shape is
 * known). One store for all three: a turn to the page after finds its url
 * already decoded, so the class never sees a blank between two pages. A url is
 * revoked the moment its page is no longer one of the three.
 */
function usePdfPictures(source: PdfSource | null, page: number | null, prev: boolean, next: boolean, attempt: number) {
  const held = useRef({ source: null as PdfSource | null, pictures: new Map<number, Picture>() });
  const [, redraw] = useState(0);
  const [failed, setFailed] = useState(false);

  useEffect(() => {
    const store = held.current;
    // Kept: the page shown and the one on each side, whatever `prev`/`next` say
    // this render — a turn may change the page and the flags a render apart, and
    // dropping the page after then would draw it again (a blank in front of the class).
    const wanted = new Set<number>(source && page !== null ? [page - 1, page, page + 1] : []);
    // Another file's page 3 is not this one's: a new file starts empty.
    if (store.source !== source) wanted.clear();
    for (const [n, picture] of store.pictures) {
      if (wanted.has(n)) continue;
      URL.revokeObjectURL(picture.url);
      store.pictures.delete(n);
    }
    store.source = source;
    setFailed(false);
    redraw((n) => n + 1);
    if (!source || page === null) return;
    let alive = true;
    for (const n of [page, page - 1, page + 1]) {
      if (!(n === page || (n === page - 1 ? prev && n >= 1 : next)) || store.pictures.has(n)) continue;
      const around = n !== page;
      if (around && !source.size) continue; // without its shape a page around has no place
      Promise.all([source.page(n, PDF_SHOWN_WIDTH, !around), source.size?.(n).catch(() => null) ?? null]).then(
        ([blob, size]) => {
          // A drawing that arrives after its page left gets no url at all.
          if (!alive || store.pictures.has(n)) return;
          store.pictures.set(n, { url: URL.createObjectURL(blob), frame: size ? pdfFrameScreens(size.width, size.height) * PAGE_HEIGHT : null });
          redraw((v) => v + 1);
        },
        () => alive && !around && setFailed(true), // a page around that cannot be drawn is simply not shown
      );
    }
    return () => {
      alive = false;
    };
  }, [source, page, prev, next, attempt]);

  useEffect(
    () => () => {
      for (const picture of held.current.pictures.values()) URL.revokeObjectURL(picture.url);
      held.current.pictures.clear();
      held.current.source = null;
    },
    [],
  );

  const pictures = held.current.source === source ? held.current.pictures : new Map<number, Picture>();
  const at = (n: number | null) => (n === null ? null : pictures.get(n) ?? null);
  return {
    failed,
    current: at(page)?.url ?? null,
    prev: prev && page !== null ? at(page - 1) : null,
    next: next && page !== null ? at(page + 1) : null,
  };
}

/**
 * The board's colour and template, and the cover over everything outside the page
 * (STUDENTS SEE THIS TAB LIVE).
 *
 * The canvas is transparent: the colour and the template are ONE layer — the
 * background of Excalidraw's own root — tiled in step with the page, inside it
 * and past its edges alike. The cover above the canvas carries the same
 * background with the page cut out (even-odd clip-path), hiding anything drawn
 * outside the page. A scroll or a zoom only sets four CSS variables on the root:
 * no React render at all.
 *
 * A page that IS a PDF page (file mode) shows that page instead of a template:
 * one picture, the page's width wide at its own height, top-aligned, never
 * tiled. Its blob url is made here when the drawing arrives and revoked when
 * the page shown changes.
 */
export function PageCover({
  api,
  background,
  template,
  pdf = null,
}: {
  api: BoardApi;
  background: BoardBackground;
  template: TemplateName | null;
  /** `prev` / `next`: the board pages around are this PDF's pages before and after. */
  pdf?: { ref: PdfRef; source: PdfSource; prev?: boolean; next?: boolean } | null;
}) {
  const [root, setRoot] = useState<HTMLElement | null>(null);
  const [image, setImage] = useState<string | null>(null);
  const [attempt, setAttempt] = useState(0);

  // Excalidraw's own root is the containing block the scroll numbers are in; it
  // exists once the api does (no frame wait — a background tab runs no frames).
  useEffect(() => setRoot(document.querySelector<HTMLElement>(".wb-board .excalidraw")), [api]);

  useEffect(() => {
    if (!root) return;
    const sync = () => {
      const { scrollX, scrollY, zoom } = api.getAppState();
      root.style.setProperty("--wb-x", `${scrollX * zoom.value}px`);
      root.style.setProperty("--wb-z", `${zoom.value}`);
      root.style.setProperty("--wb-y", `${scrollY * zoom.value}px`);
      root.style.setProperty("--wb-w", `${PAGE_WIDTH * zoom.value}px`);
      // The page's REAL height: it grows downward in screens.
      root.style.setProperty("--wb-h", `${pageScreens(api) * PAGE_HEIGHT * zoom.value}px`);
    };
    sync();
    // A scroll, and a scene change: switching to a page of another height scrolls
    // to the same spot, and Excalidraw sends no scroll event for that.
    const offScroll = api.onScrollChange(sync);
    const offChange = api.onChange((_, appState) => {
      if (appState.cursorButton !== "down") sync(); // a stroke never changes the frame
    });
    return () => {
      offScroll();
      offChange();
    };
  }, [api, root]);

  const pdfAsset = pdf?.ref.asset ?? null;
  const pdfPage = pdf?.ref.page ?? null;
  const pdfSource = pdf?.source ?? null;
  const pictures = usePdfPictures(pdfSource, pdfPage, pdf?.prev ?? false, pdf?.next ?? false, attempt);
  const pdfImage = pictures.current;
  const pdfFailed = pictures.failed;

  useEffect(() => {
    // A PDF page carries no template: the two never share a page.
    if (!template || pdfAsset) return setImage(null);
    let alive = true;
    void templateUrl(template).then((url) => alive && setImage(url));
    return () => {
      alive = false;
    };
  }, [template, pdfAsset]);


  if (!root) return null;
  const x = "var(--wb-x, 0px)";
  const y = "var(--wb-y, 0px)";
  const right = "calc(var(--wb-x, 0px) + var(--wb-w, 0px))";
  const bottom = "calc(var(--wb-y, 0px) + var(--wb-h, 0px))";
  // The PDF page keeps its own shape at the page's width, top-aligned, once.
  const layer = pdf
    ? `background-image: ${pdfImage ? `url(${pdfImage})` : "none"};
          background-size: var(--wb-w, 0px) auto;
          background-repeat: no-repeat;`
    : `background-image: ${image ? `url(${image})` : "none"};
          background-size: var(--wb-w, 0px) calc(var(--wb-w, 0px) * ${PAGE_HEIGHT / PAGE_WIDTH});`;
  // The cover carries the pages around the one shown (straight-through reading):
  // ink is never drawn there — whatever lies outside the frame stays hidden as before.
  const z = "var(--wb-z, 1)";
  const aroundLayers = [
    pictures.next && { url: pictures.next.url, top: `calc(${bottom} + ${PDF_FLOW_GAP} * ${z} * 1px)` },
    pictures.prev?.frame && { url: pictures.prev.url, top: `calc(${y} - ${pictures.prev.frame + PDF_FLOW_GAP} * ${z} * 1px)` },
  ].filter((layer): layer is { url: string; top: string } => !!layer);
  const coverBackground =
    aroundLayers.length === 0
      ? { background: "inherit" }
      : {
          backgroundColor: BACKGROUNDS[background].canvas,
          backgroundImage: aroundLayers.map((layer) => `url(${layer.url})`).join(", "),
          backgroundPosition: aroundLayers.map((layer) => `${x} ${layer.top}`).join(", "),
          backgroundSize: aroundLayers.map(() => "var(--wb-w, 0px) auto").join(", "),
          backgroundRepeat: "no-repeat",
        };
  return (
    <>
      <style>{`
        .wb-board .excalidraw {
          background-color: ${BACKGROUNDS[background].canvas};
          ${layer}
          background-position: ${x} ${y};
        }
      `}</style>
      {pdf &&
        pdfFailed &&
        createPortal(
          <div data-testid="pdf-failed" className="pointer-events-none absolute inset-x-0 top-4 flex justify-center px-4" style={{ zIndex: 4 }}>
            {/* Only the message takes the pointer: the strip around it stays the canvas's. */}
            <div className="pointer-events-auto">
              <Alert tone="danger" title={WB.pdf.failed}>
                <Button size="sm" variant="secondary" onClick={() => setAttempt((n) => n + 1)}>
                  {WB.pdf.retry}
                </Button>
              </Alert>
            </div>
          </div>,
          root,
        )}
      {createPortal(
        <div
          aria-hidden
          className="pointer-events-none absolute inset-0"
          style={{
            zIndex: 3,
            ...coverBackground,
            clipPath: `polygon(evenodd, 0 0, 100% 0, 100% 100%, 0 100%, 0 0, ${x} ${y}, ${right} ${y}, ${right} ${bottom}, ${x} ${bottom}, ${x} ${y})`,
          }}
        />,
        root,
      )}
    </>
  );
}
