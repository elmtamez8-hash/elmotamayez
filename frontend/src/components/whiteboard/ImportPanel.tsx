"use client";

import { Button } from "@/components/ui/Button";
import { WB } from "@/lib/whiteboard/strings";

/** Where an import the teacher started stands, as the panel shows it. */
export type ImportView =
  | { phase: "idle" }
  | { phase: "reading"; note?: string }
  | { phase: "converting"; page: number; total: number; note?: string }
  | { phase: "done"; pages: number; capped?: number; note?: string }
  | { phase: "failed"; message: string };

/**
 * «استيراد» (story 4): a PDF or a picture, added as pages after the page shown.
 * The progress line and the error are the board's status strip (`ImportStatus`), not shown here too. Pure — the board owns the one file input and reads the file, so closing this
 * menu never stops an import; the button only asks the board to open it.
 */
export function ImportPanel({ view, onChoose }: { view: ImportView; onChoose: () => void }) {
  const busy = view.phase === "reading" || view.phase === "converting";

  return (
    <div className="flex flex-col gap-1.5 text-sm">
      <Button variant="secondary" size="sm" disabled={busy} onClick={onChoose}>
        {WB.importing.choose}
      </Button>
      <p className="text-xs text-ink-muted">{WB.importing.hint}</p>
    </div>
  );
}

/** The progress line and the error of an import, wherever the board shows them. */
export function ImportStatus({ view }: { view: ImportView }) {
  if (view.phase === "idle") return null;
  if (view.phase === "failed") {
    return (
      <p role="alert" className="text-xs text-danger-ink">
        {view.message}
      </p>
    );
  }
  return (
    <p role="status" className="text-xs">
      {/* Why a PDF is being added as pictures: kept beside every step of that import. */}
      {view.note && `${view.note} `}
      {view.phase === "reading" && WB.importing.reading}
      {view.phase === "converting" && WB.importing.converting(view.page, view.total)}
      {view.phase === "done" && WB.importing.done(view.pages)}
      {view.phase === "done" && view.capped !== undefined && ` ${WB.importing.capped(view.capped)}`}
    </p>
  );
}
