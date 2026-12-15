"use client";

import { useEffect, useRef, useState } from "react";
import type { PDFDocumentProxy } from "pdfjs-dist";
import { Alert } from "@/components/ui/Alert";
import { Button } from "@/components/ui/Button";
import { ProgressBar } from "@/components/ui/ProgressBar";
import { ErrorState } from "@/components/ui/states/ErrorState";
import { api } from "@/lib/api";
import { userMessage } from "@/lib/errors";
import { arabicNumber } from "@/lib/numerals";
import { openPdf } from "@/lib/whiteboard/pdf-pages";

/**
 * A school book (spec 041), drawn by PDF.js inside the page.
 *
 * ⚠️ NEVER AN `<iframe>` OF A `blob:` URL. Production's CSP has `frame-src`
 * without `blob:` (`docker/nginx.prod.conf`), so the frame is blank there and
 * only there — `npm run dev` has no CSP — and Android Chrome has no in-frame
 * PDF viewer at all (research A1). PDF.js draws on a canvas on every browser.
 *
 * PDF.js fetches the file itself with the session's headers (`api.fileSource`)
 * — the token lives in localStorage, so it must go out as a header — and asks
 * for byte ranges, which the route answers (`response()->file()`, T031), so
 * page one shows before a 50 MB book has arrived. Pages are drawn only as they
 * scroll into view, and the share of the file already in hand shows while the
 * first page waits (`onProgress`).
 */
export function PdfBookViewer({ path, title }: { path: string; title: string }) {
  const [pdf, setPdf] = useState<PDFDocumentProxy | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [attempt, setAttempt] = useState(0);
  // 0–100, or null while the server has not said how big the file is.
  const [progress, setProgress] = useState<number | null>(null);
  const [downloading, setDownloading] = useState(false);
  const [downloadError, setDownloadError] = useState<string | null>(null);

  useEffect(() => {
    let cancelled = false;
    let destroy: (() => Promise<void>) | null = null;
    setPdf(null);
    setError(null);
    setProgress(null);

    (async () => {
      const { pdf: doc, task } = await openPdf(api.fileSource(path), (loaded, total) => {
        if (!cancelled && total > 0) setProgress((loaded / total) * 100);
      });
      destroy = () => task.destroy();
      if (cancelled) return void destroy();
      setPdf(doc);
    })().catch((err: unknown) => {
      if (!cancelled) setError(userMessage(err));
    });

    return () => {
      cancelled = true;
      void destroy?.();
    };
  }, [path, attempt]);

  // Never a swallowed error (`frontend.md`): a failed download says so, in a sentence.
  const download = () => {
    setDownloading(true);
    setDownloadError(null);
    api
      .download(path, `${title}.pdf`)
      .catch((err: unknown) => setDownloadError(userMessage(err)))
      .finally(() => setDownloading(false));
  };

  return (
    <div className="space-y-3">
      <div className="flex items-center justify-between gap-2">
        <h3 className="text-sm font-semibold text-ink">{title}</h3>
        <Button variant="secondary" size="sm" disabled={downloading} onClick={download}>
          {downloading ? "جارٍ التنزيل…" : "تنزيل"}
        </Button>
      </div>

      {downloadError !== null && (
        <Alert tone="danger" title="تعذّر تنزيل الكتاب">
          {downloadError}
        </Alert>
      )}

      {error ? (
        <ErrorState title="تعذّر فتح الكتاب" description={error} onRetry={() => setAttempt((n) => n + 1)} />
      ) : pdf === null ? (
        <div className="space-y-2" role="status">
          <p className="text-sm text-ink-muted">
            {progress === null ? "جارٍ تحميل الكتاب…" : `جارٍ تحميل الكتاب… ${arabicNumber(Math.round(progress))}%`}
          </p>
          {progress !== null && <ProgressBar value={progress} label="تحميل الكتاب" size="sm" />}
        </div>
      ) : (
        <div className="space-y-2">
          {Array.from({ length: pdf.numPages }, (_, i) => (
            <PdfPage key={i} pdf={pdf} number={i + 1} />
          ))}
        </div>
      )}
    </div>
  );
}

function PdfPage({ pdf, number }: { pdf: PDFDocumentProxy; number: number }) {
  const box = useRef<HTMLDivElement>(null);
  const canvas = useRef<HTMLCanvasElement>(null);
  const [visible, setVisible] = useState(false);

  useEffect(() => {
    const el = box.current;
    if (!el || typeof IntersectionObserver === "undefined") return setVisible(true);
    const io = new IntersectionObserver(([entry]) => entry?.isIntersecting && setVisible(true), {
      rootMargin: "600px 0px",
    });
    io.observe(el);
    return () => io.disconnect();
  }, []);

  useEffect(() => {
    if (!visible || !canvas.current || !box.current) return;
    let cancelled = false;
    (async () => {
      const page = await pdf.getPage(number);
      if (cancelled || !canvas.current || !box.current) return;
      const width = box.current.clientWidth || 800;
      const viewport = page.getViewport({ scale: (width * window.devicePixelRatio) / page.getViewport({ scale: 1 }).width });
      canvas.current.width = viewport.width;
      canvas.current.height = viewport.height;
      await page.render({ canvas: canvas.current, viewport }).promise;
      page.cleanup();
    })().catch(() => undefined);
    return () => {
      cancelled = true;
    };
  }, [visible, pdf, number]);

  return (
    <div ref={box} className="min-h-40 overflow-hidden rounded-lg border border-line bg-white">
      <canvas ref={canvas} className="block h-auto w-full" aria-label={`صفحة ${number}`} />
    </div>
  );
}
