"use client";

import Link from "next/link";
import { useCallback, useEffect, useState } from "react";

import { BookIcon, DocumentIcon, ExternalLinkIcon } from "@/components/icons";
import { useAuth } from "@/lib/auth-context";
import { books, isSafeLink, shelfStateNote, type Shelf } from "@/lib/books";
import { userMessage } from "@/lib/errors";
import { BooksPrompt, promptMode } from "./BooksPrompt";
import { DashboardCard, ROW_CLASS, ROW_LINK_CLASS, RowIcon } from "./DashboardCard";

const SHOWN = 3;

export type ShelfPreviewItem = { key: string; label: string; href: string; external: boolean };

/**
 * The shelf in the page's order — year links, stage links, books, general links
 * — cut to {@link SHOWN}. A book links to `bookHref`, the page that opens it.
 */
export function shelfPreviewItems(shelf: Shelf, bookHref = "/books"): ShelfPreviewItem[] {
  const school = shelf.schools[0];
  const links = (school?.links ?? []).filter((link) => isSafeLink(link.url));
  const general = shelf.general_links.filter((link) => isSafeLink(link.url));

  return [
    ...links.map((link) => ({ key: link.uuid, label: link.title ?? "فتح المجلد", href: link.url, external: true })),
    // A book opens on «كتبي», where the reader is — never a second viewer here.
    ...(school?.books ?? []).map((book) => ({ key: book.uuid, label: book.title, href: bookHref, external: false })),
    ...general.map((link) => ({ key: link.uuid, label: link.title ?? "رابط عام", href: link.url, external: true })),
  ].slice(0, SHOWN);
}

/**
 * «كتب صفّك» on the student's dashboard (spec 041 · US2 · T037).
 *
 * ⚠️ NOT RENDERED AT ALL, AND `/books` NOT ASKED, unless the student's country
 * is one where the school is required (`school_required` on `/auth/me`): an
 * Egyptian student has no shelf, and a card telling them so on every visit is
 * noise (scenario 8). The page itself still answers a typed `/books`.
 *
 * A prompt state carries its fix-it control (US4 · T049, `BooksPrompt`): the
 * school, the year or the track, saved from here — after which the shelf is
 * read again and the card turns into the books.
 */
export function BooksCard() {
  const { user } = useAuth();
  const asked = user?.student_profile?.school_required === true;

  const [shelf, setShelf] = useState<Shelf | null>(null);
  const [error, setError] = useState<string | null>(null);

  const load = useCallback(() => {
    if (!asked) return;

    setError(null);
    setShelf(null);
    books
      .mine()
      .then((res) => setShelf(res.data))
      .catch((err: unknown) => setError(userMessage(err)));
  }, [asked]);

  useEffect(load, [load]);

  if (!asked) return null;

  const items = shelf === null ? [] : shelfPreviewItems(shelf);
  const note = shelf === null ? null : shelfStateNote(shelf.state);
  const mode = shelf === null ? null : promptMode(shelf.state);

  return (
    <DashboardCard
      title="كتب صفّك"
      Icon={BookIcon}
      href="/books"
      loading={shelf === null && error === null}
      error={error}
      onRetry={load}
      empty={
        shelf !== null && note === null && items.length === 0 ? (
          <p className="text-sm text-ink-muted">لم تُضَف كتب مدرستك بعد.</p>
        ) : null
      }
    >
      {note !== null && (
        <p className="mb-3 rounded-xl border border-dashed border-line px-4 py-3 text-sm text-ink-muted">
          <span className="font-bold text-ink">{note.title}. </span>
          {note.body}
        </p>
      )}
      {mode !== null && <BooksPrompt key={mode} mode={mode} onSaved={load} />}
      <ShelfPreview items={items} />
    </DashboardCard>
  );
}

/**
 * The first items of a shelf as dashboard rows — the student's card and the
 * guardian's (`ChildBooksCard`, US6) draw the same list from one spelling.
 */
export function ShelfPreview({ items }: { items: ShelfPreviewItem[] }) {
  return (
    <ul className="space-y-2">
      {items.map((item) => (
        <li key={item.key}>
          {item.external ? (
            <a
              href={item.href}
              target="_blank"
              rel="noopener noreferrer"
              className={`${ROW_CLASS} ${ROW_LINK_CLASS} items-center`}
            >
              <RowIcon icon={<ExternalLinkIcon className="h-4 w-4" />} />
              <span className="min-w-0 flex-1 truncate text-sm font-bold text-ink">{item.label}</span>
            </a>
          ) : (
            <Link href={item.href} className={`${ROW_CLASS} ${ROW_LINK_CLASS} items-center`}>
              <RowIcon icon={<DocumentIcon className="h-4 w-4" />} />
              <span className="min-w-0 flex-1 truncate text-sm font-bold text-ink">{item.label}</span>
            </Link>
          )}
        </li>
      ))}
    </ul>
  );
}
