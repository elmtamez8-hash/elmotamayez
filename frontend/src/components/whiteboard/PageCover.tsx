"use client";

import { useEffect, useState } from "react";
import { createPortal } from "react-dom";

import { Alert } from "@/components/ui/Alert";
import { Button } from "@/components/ui/Button";
import type { PdfRef } from "@/lib/whiteboard/custom-data";
import { pageScreens, type BoardApi } from "@/lib/whiteboard/excalidraw-api";
import { BACKGROUNDS, PAGE_HEIGHT, PAGE_WIDTH, type BoardBackground } from "@/lib/whiteboard/page-model";
import { PDF_SHOWN_WIDTH } from "@/lib/whiteboard/pdf-file";
import { WB } from "@/lib/whiteboard/strings";
import { templateUrl, type TemplateName } from "@/lib/whiteboard/templates";

/** Draws page `n` of the page's PDF, `width` pixels wide at most (a fake in tests). */
export type PdfSource = { page(n: number, width: number): Promise<Blob> };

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
  pdf?: { ref: PdfRef; source: PdfSource } | null;
}) {
  const [root, setRoot] = useState<HTMLElement | null>(null);
  const [image, setImage] = useState<string | null>(null);
  const [pdfImage, setPdfImage] = useState<string | null>(null);
  const [pdfFailed, setPdfFailed] = useState(false);
  const [attempt, setAttempt] = useState(0);

  // Excalidraw's own root is the containing block the scroll numbers are in; it
  // exists once the api does (no frame wait — a background tab runs no frames).
  useEffect(() => setRoot(document.querySelector<HTMLElement>(".wb-board .excalidraw")), [api]);

  useEffect(() => {
    if (!root) return;
    const sync = () => {
      const { scrollX, scrollY, zoom } = api.getAppState();
      root.style.setProperty("--wb-x", `${scrollX * zoom.value}px`);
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

  useEffect(() => {
    // A PDF page carries no template: the two never share a page.
    if (!template || pdfAsset) return setImage(null);
    let alive = true;
    void templateUrl(template).then((url) => alive && setImage(url));
    return () => {
      alive = false;
    };
  }, [template, pdfAsset]);

  useEffect(() => {
    // Students watch this tab: the page before never stays behind this page's ink.
    setPdfImage(null);
    setPdfFailed(false);
    if (!pdfSource || pdfPage === null) return;
    let alive = true;
    let url: string | null = null;
    pdfSource.page(pdfPage, PDF_SHOWN_WIDTH).then(
      (blob) => {
        // A drawing that arrives after the page turned gets no url at all.
        if (!alive) return;
        url = URL.createObjectURL(blob);
        setPdfImage(url);
      },
      () => alive && setPdfFailed(true),
    );
    return () => {
      alive = false;
      if (url) URL.revokeObjectURL(url);
    };
  }, [pdfSource, pdfAsset, pdfPage, attempt]);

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
            background: "inherit",
            clipPath: `polygon(evenodd, 0 0, 100% 0, 100% 100%, 0 100%, 0 0, ${x} ${y}, ${right} ${y}, ${right} ${bottom}, ${x} ${bottom}, ${x} ${y})`,
          }}
        />,
        root,
      )}
    </>
  );
}
