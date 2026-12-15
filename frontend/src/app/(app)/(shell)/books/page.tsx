"use client";

import { useCallback, useEffect, useState } from "react";

import { BookIcon, DocumentIcon, ExternalLinkIcon } from "@/components/icons";
import { PdfBookViewer } from "@/components/schools/PdfBookViewer";
import { Alert } from "@/components/ui/Alert";
import { Badge } from "@/components/ui/Badge";
import { Button } from "@/components/ui/Button";
import { PageHeader } from "@/components/ui/PageHeader";
import { EmptyState } from "@/components/ui/states/EmptyState";
import { ErrorState } from "@/components/ui/states/ErrorState";
import { RowsSkeleton } from "@/components/ui/states/LoadingSkeleton";
import { useAuth } from "@/lib/auth-context";
import {
  books,
  formatBookSize,
  isSafeLink,
  SHELF_NOUNS,
  shelfItems,
  shelfStateNote,
  type GeneralLink,
  type Shelf,
  type ShelfBook,
  type ShelfLink,
} from "@/lib/books";
import { userMessage } from "@/lib/errors";
import { counted } from "@/lib/labels";
import { navLabel } from "@/lib/panel-nav";

/**
 * «كتبي» (spec 041 · US2 · T035) — the student's links and PDF books.
 *
 * Sections in the order FR-017 names: the year's links, the stage's, the PDF
 * books, then the general links of the student's country. What is on the shelf
 * is the server's answer (`BookShelf`); this page draws it and adds no filter.
 *
 * ⚠️ A BOOK IS OPENED ON DEMAND, NEVER ON LOAD. `PdfBookViewer` starts fetching
 * the moment it mounts, so mounting one per book would pull every PDF at once.
 */
export default function BooksPage() {
  const { user } = useAuth();
  const [shelf, setShelf] = useState<Shelf | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [open, setOpen] = useState<string | null>(null);

  const load = useCallback(() => {
    setError(null);
    setShelf(null);
    books
      .mine()
      .then((res) => setShelf(res.data))
      .catch((err: unknown) => setError(userMessage(err)));
  }, []);

  useEffect(load, [load]);

  const title = navLabel("/books", user) ?? "كتبي";

  if (error !== null) {
    return (
      <div className="space-y-6">
        <PageHeader Icon={BookIcon} title={title} />
        <ErrorState title={error} onRetry={load} />
      </div>
    );
  }

  if (shelf === null) {
    return (
      <div className="space-y-6">
        <PageHeader Icon={BookIcon} title={title} />
        <RowsSkeleton count={4} />
      </div>
    );
  }

  const note = shelfStateNote(shelf.state);
  const school = shelf.schools[0];
  const yearLinks = school?.links.filter((link) => link.scope === "year") ?? [];
  const stageLinks = school?.links.filter((link) => link.scope === "stage") ?? [];
  const schoolEmpty = school !== undefined && school.links.length === 0 && school.books.length === 0;

  return (
    <div className="space-y-6">
      <PageHeader
        Icon={BookIcon}
        title={title}
        description={school !== undefined ? `${school.name} · ${counted(shelfItems(shelf), SHELF_NOUNS.items)}` : undefined}
      />

      {note !== null && (
        <Alert tone={note.tone} title={note.title}>
          {note.body}
        </Alert>
      )}

      {schoolEmpty && (
        // FR-016 / scenario 7: the school is right, the admin has not added its
        // books yet — and the general links below still show.
        <EmptyState
          Icon={BookIcon}
          title="لم تُضَف كتب مدرستك بعد"
          description="نضيف روابط مدرستك وكتبها قريبًا. تجد تحت الروابط العامة لكل الطلاب إن وُجدت."
        />
      )}

      {yearLinks.length > 0 && (
        <Section title={`روابط ${yearLinks[0]?.school_year_name ?? "صفك"}`} count={counted(yearLinks.length, SHELF_NOUNS.links)}>
          {yearLinks.map((link) => (
            <LinkRow key={link.uuid} link={link} />
          ))}
        </Section>
      )}

      {stageLinks.length > 0 && (
        <Section title="روابط المرحلة" count={counted(stageLinks.length, SHELF_NOUNS.links)}>
          {stageLinks.map((link) => (
            <LinkRow key={link.uuid} link={link} />
          ))}
        </Section>
      )}

      {school !== undefined && school.books.length > 0 && (
        <Section title="كتب PDF" count={counted(school.books.length, SHELF_NOUNS.books)}>
          {school.books.map((book) => (
            <BookRow
              key={book.uuid}
              book={book}
              open={open === book.uuid}
              onToggle={() => setOpen((current) => (current === book.uuid ? null : book.uuid))}
            />
          ))}
        </Section>
      )}

      {shelf.general_links.length > 0 && (
        <Section title="روابط عامة لكل الطلاب" count={counted(shelf.general_links.length, SHELF_NOUNS.links)}>
          {shelf.general_links.map((link) => (
            <LinkRow key={link.uuid} link={link} />
          ))}
        </Section>
      )}
    </div>
  );
}

function Section({ title, count, children }: { title: string; count: string; children: React.ReactNode }) {
  return (
    <section className="rounded-3xl border border-line bg-surface-raised p-5 shadow-sm">
      <div className="mb-4 flex items-center justify-between gap-3">
        <h2 className="text-lg font-extrabold text-ink">{title}</h2>
        <span className="text-sm text-ink-muted">{count}</span>
      </div>
      <ul className="space-y-2">{children}</ul>
    </section>
  );
}

/**
 * One link, and its «اللينك مش شغال» report.
 *
 * ⚠️ DRAWN ONLY FOR `https:` (research A3), with `rel="noopener noreferrer"`:
 * the panel refuses any other scheme, and this is the second fence.
 */
function LinkRow({ link }: { link: ShelfLink | GeneralLink }) {
  const [reporting, setReporting] = useState(false);
  const [reported, setReported] = useState(false);
  const [problem, setProblem] = useState<string | null>(null);
  const label = link.title ?? "فتح المجلد";
  const track = "track_name" in link ? link.track_name : null;

  if (!isSafeLink(link.url)) return null;

  const report = () => {
    setReporting(true);
    setProblem(null);
    books
      .report(link.uuid)
      .then(() => setReported(true))
      .catch((err: unknown) => setProblem(userMessage(err)))
      .finally(() => setReporting(false));
  };

  return (
    <li className="rounded-2xl border border-line p-3">
      <div className="flex flex-wrap items-center gap-3">
        <a
          href={link.url}
          target="_blank"
          rel="noopener noreferrer"
          className="flex min-w-0 flex-1 items-center gap-2 rounded font-bold text-primary-ink underline-offset-4 hover:underline focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary"
        >
          <ExternalLinkIcon className="h-4 w-4 shrink-0" />
          <span className="truncate">{label}</span>
        </a>
        {track !== null && <Badge tone="info">{track}</Badge>}
        {reported ? (
          <span className="text-xs text-ink-muted" role="status">
            وصلنا بلاغك، شكرًا.
          </span>
        ) : (
          <Button variant="ghost" size="sm" disabled={reporting} onClick={report}>
            الرابط لا يعمل
          </Button>
        )}
      </div>
      {problem !== null && <p className="mt-2 text-sm text-danger-ink">{problem}</p>}
    </li>
  );
}

function BookRow({ book, open, onToggle }: { book: ShelfBook; open: boolean; onToggle: () => void }) {
  return (
    <li className="rounded-2xl border border-line p-3">
      <div className="flex flex-wrap items-center gap-3">
        <DocumentIcon className="h-5 w-5 shrink-0 text-primary-ink" />
        <div className="min-w-0 flex-1">
          <p className="truncate font-bold text-ink">{book.title}</p>
          <p className="text-xs text-ink-muted">
            {[book.subject_name, book.track_name, formatBookSize(book.size_bytes)].filter(Boolean).join(" · ")}
          </p>
        </div>
        <Button variant={open ? "secondary" : "primary"} size="sm" onClick={onToggle} expanded={open}>
          {open ? "إغلاق الكتاب" : "اقرأ الكتاب"}
        </Button>
      </div>
      {open && (
        <div className="mt-3">
          <PdfBookViewer path={books.fileUrl(book.uuid)} title={book.title} />
        </div>
      )}
    </li>
  );
}
