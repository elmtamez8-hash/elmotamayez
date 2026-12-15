"use client";

import { useCallback, useEffect, useState } from "react";

import { BookIcon } from "@/components/icons";
import { books, shelfStateNote, type Shelf } from "@/lib/books";
import { userMessage } from "@/lib/errors";
import { ShelfPreview, shelfPreviewItems } from "./BooksCard";
import type { ChildCardProps } from "./ChildCardProps";
import { DashboardCard } from "./DashboardCard";

/** The page that opens this child's shelf — the card's inbound link to «كتب أبنائي». */
export function childBooksHref(studentUuid: string): string {
  return `/books?student=${encodeURIComponent(studentUuid)}`;
}

/**
 * «كتب كريم» on the guardian's dashboard (spec 041 · US6 · T061).
 *
 * Drawn inside `ChildCards` under the key `books`, so the grant gate and
 * `PermissionMissingNote` are the ones every child card already has: without
 * the permission this card is never mounted and `/books/child` never asked.
 *
 * ⚠️ NOTHING AT ALL FOR `not_offered` — a child outside a required country has
 * no shelf, and a card saying so on every visit is noise (the student card's
 * rule, scenario 8).
 *
 * ⚠️ NO `BooksPrompt`. The school, the year and the track are the CHILD's to
 * pick (US6-4); the note says what is missing and whose step it is.
 */
export function ChildBooksCard({ studentUuid, studentName }: ChildCardProps) {
  const [shelf, setShelf] = useState<Shelf | null>(null);
  const [error, setError] = useState<string | null>(null);

  const load = useCallback(() => {
    setError(null);
    setShelf(null);
    books
      .child(studentUuid)
      .then((res) => setShelf(res.data))
      .catch((err: unknown) => setError(userMessage(err)));
  }, [studentUuid]);

  useEffect(load, [load]);

  if (shelf?.state === "not_offered") return null;

  const href = childBooksHref(studentUuid);
  const items = shelf === null ? [] : shelfPreviewItems(shelf, href);
  const note = shelf === null ? null : shelfStateNote(shelf.state, studentName);

  return (
    <DashboardCard
      title={`كتب ${studentName}`}
      Icon={BookIcon}
      href={href}
      loading={shelf === null && error === null}
      error={error}
      onRetry={load}
      empty={
        shelf !== null && note === null && items.length === 0 ? (
          <p className="text-sm text-ink-muted">{`لم تُضَف كتب مدرسة ${studentName} بعد.`}</p>
        ) : null
      }
    >
      {note !== null && (
        <p className="mb-3 rounded-xl border border-dashed border-line px-4 py-3 text-sm text-ink-muted">
          <span className="font-bold text-ink">{note.title}. </span>
          {note.body}
        </p>
      )}
      <ShelfPreview items={items} />
    </DashboardCard>
  );
}
