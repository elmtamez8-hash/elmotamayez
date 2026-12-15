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
  TEACHER_SCHOOLS_HREF,
  type GeneralLink,
  type Shelf,
  type ShelfBook,
  type ShelfLink,
} from "@/lib/books";
import { userMessage } from "@/lib/errors";
import { counted } from "@/lib/labels";
import { family, GUARDIAN_PERMISSIONS, type GuardianRelation } from "@/lib/notifications";
import { navLabel } from "@/lib/panel-nav";
import { ChildSwitcher, selectableChildren } from "@/components/family/ChildSwitcher";
import { PermissionMissingNote } from "../dashboard/cards/DashboardCard";

/**
 * «كتبي» (spec 041 · US2 · T035) — the student's links and PDF books.
 *
 * Sections in the order FR-017 names: the year's links, the stage's, the PDF
 * books, then the general links of the student's country. What is on the shelf
 * is the server's answer (`BookShelf`); this page draws it and adds no filter.
 * A guardian reads each child's shelf here too (US6 · `GuardianBooks`), and an
 * approved teacher reads theirs grouped by school (US7 · `TeacherShelfView`) —
 * the server's `audience` decides which, never a role read here.
 *
 * ⚠️ A BOOK IS OPENED ON DEMAND, NEVER ON LOAD. `PdfBookViewer` starts fetching
 * the moment it mounts, so mounting one per book would pull every PDF at once.
 */
export default function BooksPage() {
  const { user } = useAuth();
  const title = navLabel("/books", user) ?? "كتبي";

  // US6: a guardian reads their children's shelves, never one of their own —
  // the same predicate `navLabel` names the item «كتب أبنائي» by.
  if (user?.platform_role === "parent") return <GuardianBooks title={title} />;

  return <StudentBooks title={title} />;
}

function StudentBooks({ title }: { title: string }) {
  const [shelf, setShelf] = useState<Shelf | null>(null);
  const [error, setError] = useState<string | null>(null);

  const load = useCallback(() => {
    setError(null);
    setShelf(null);
    books
      .mine()
      .then((res) => setShelf(res.data))
      .catch((err: unknown) => setError(userMessage(err)));
  }, []);

  useEffect(load, [load]);

  return (
    <div className="space-y-6">
      <ShelfView title={title} shelf={shelf} error={error} onRetry={load} />
    </div>
  );
}

/**
 * «كتب أبنائي» (US6 · T061): a child switcher, then that child's shelf — the
 * same sections the child reads, from `GET /books/child`.
 *
 * ⚠️ THE GRANT IS READ FROM THE RELATION before the shelf is asked, the
 * dashboard's rule: a child who withheld `books` gets `PermissionMissingNote`,
 * never a request the server is known to refuse.
 *
 * ⚠️ `?student=` IS READ AFTER MOUNT (the dashboard card links here with it):
 * the page renders on the server first, where there is no `window`.
 */
function GuardianBooks({ title }: { title: string }) {
  const [relations, setRelations] = useState<GuardianRelation[] | null>(null);
  const [relationsError, setRelationsError] = useState<string | null>(null);
  const [selected, setSelected] = useState("");

  const loadRelations = useCallback(() => {
    setRelationsError(null);
    setRelations(null);
    family
      .list()
      .then((res) => setRelations(res.data ?? []))
      .catch((err: unknown) => setRelationsError(userMessage(err)));
  }, []);

  useEffect(loadRelations, [loadRelations]);

  useEffect(() => {
    const wanted = new URLSearchParams(window.location.search).get("student");

    if (wanted) setSelected(wanted);
  }, []);

  if (relationsError !== null) {
    return (
      <div className="space-y-6">
        <PageHeader Icon={BookIcon} title={title} />
        <ErrorState title={relationsError} onRetry={loadRelations} />
      </div>
    );
  }

  if (relations === null) {
    return (
      <div className="space-y-6">
        <PageHeader Icon={BookIcon} title={title} />
        <RowsSkeleton count={4} />
      </div>
    );
  }

  const children = selectableChildren(relations);
  const current = children.find((child) => child.student_uuid === selected) ?? children[0];
  // A child added by name alone has no account, so no school and no shelf (spec
  // edge case «AddChildForm»): said once, never offered in the switcher.
  const nameOnly = relations.filter((relation) => relation.status !== "revoked" && !relation.student_uuid);

  return (
    <div className="space-y-6">
      {nameOnly.length > 0 && (
        <Alert tone="info" title="تظهر الكتب لكل ابن له حساب على المنصّة">
          {`${nameOnly.map((relation) => relation.student_name).join("، ")}: تظهر الكتب بعد أن يكون للابن حساب ويُربَط بحسابك.`}
        </Alert>
      )}

      {current === undefined ? (
        <>
          <PageHeader Icon={BookIcon} title={title} />
          <EmptyState
            Icon={BookIcon}
            title="لا يوجد ابن مرتبط بحساب بعد"
            description="تظهر كتب مدرسة ابنك هنا بعد ربط حسابه واعتماد الربط من صفحة «إدارة المرتبطين»."
          />
        </>
      ) : (
        <>
          <ChildSwitcher
            id="books-child"
            label="الابن المعروضة كتبه"
            options={children}
            value={current.student_uuid as string}
            onChange={setSelected}
          />
          {/* The key remounts per child: no open PDF, report or stale shelf of
              one child survives under another's name. */}
          <ChildShelf key={current.student_uuid} title={title} child={current} />
        </>
      )}
    </div>
  );
}

function ChildShelf({ title, child }: { title: string; child: GuardianRelation }) {
  const studentUuid = child.student_uuid as string;
  const granted = child.permissions.some((permission) => permission.key === "books");
  const [shelf, setShelf] = useState<Shelf | null>(null);
  const [error, setError] = useState<string | null>(null);

  const load = useCallback(() => {
    if (!granted) return;

    setError(null);
    setShelf(null);
    books
      .child(studentUuid)
      .then((res) => setShelf(res.data))
      .catch((err: unknown) => setError(userMessage(err)));
  }, [granted, studentUuid]);

  useEffect(load, [load]);

  if (!granted) {
    return (
      <>
        <PageHeader Icon={BookIcon} title={title} />
        <PermissionMissingNote label={guardianPermissionLabel("books")} />
      </>
    );
  }

  return <ShelfView title={title} shelf={shelf} error={error} onRetry={load} childName={child.student_name} />;
}

function guardianPermissionLabel(key: string): string {
  return GUARDIAN_PERMISSIONS.find((permission) => permission.key === key)?.label ?? key;
}

/**
 * One shelf, drawn — the student's own and a guardian's view of a child's are
 * the same sections (FR-024: «نفس اللي ابنه بيشوفه بالظبط»). `childName` only
 * turns the state sentence to the guardian's voice.
 */
function ShelfView({
  title,
  shelf,
  error,
  onRetry,
  childName,
}: {
  title: string;
  shelf: Shelf | null;
  error: string | null;
  onRetry: () => void;
  childName?: string;
}) {

  if (error !== null) {
    return (
      <>
        <PageHeader Icon={BookIcon} title={title} />
        <ErrorState title={error} onRetry={onRetry} />
      </>
    );
  }

  if (shelf === null) {
    return (
      <>
        <PageHeader Icon={BookIcon} title={title} />
        <RowsSkeleton count={4} />
      </>
    );
  }

  if (shelf.audience === "teacher") return <TeacherShelfView title={title} shelf={shelf} />;

  const note = shelfStateNote(shelf.state, childName);
  const school = shelf.schools[0];
  const yearLinks = school?.links.filter((link) => link.scope === "year") ?? [];
  const stageLinks = school?.links.filter((link) => link.scope === "stage") ?? [];
  const schoolEmpty = school !== undefined && school.links.length === 0 && school.books.length === 0;

  return (
    <>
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
          title={childName === undefined ? "لم تُضَف كتب مدرستك بعد" : `لم تُضَف كتب مدرسة ${childName} بعد`}
          description={
            childName === undefined
              ? "نضيف روابط مدرستك وكتبها قريبًا. تجد تحت الروابط العامة لكل الطلاب إن وُجدت."
              : "نضيف روابط المدرسة وكتبها قريبًا. تجد تحت الروابط العامة لكل الطلاب إن وُجدت."
          }
        />
      )}

      {yearLinks.length > 0 && (
        <Section title={`روابط ${yearLinks[0]?.school_year_name ?? (childName === undefined ? "صفك" : "الصف")}`} count={counted(yearLinks.length, SHELF_NOUNS.links)}>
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

      {school !== undefined && school.books.length > 0 && <BookList books={school.books} />}

      {shelf.general_links.length > 0 && (
        <Section title="روابط عامة لكل الطلاب" count={counted(shelf.general_links.length, SHELF_NOUNS.links)}>
          {shelf.general_links.map((link) => (
            <LinkRow key={link.uuid} link={link} />
          ))}
        </Section>
      )}
    </>
  );
}

/**
 * «كتب مدارسي» (US7 · T066): one block per school the teacher named, each with
 * the links of their stages and the books of their stages and subjects — what
 * the server put on the shelf, nothing filtered here.
 *
 * No «الرابط لا يعمل» button: the report door is the student's and the
 * guardian's (research A10), and it refuses a teacher.
 */
function TeacherShelfView({ title, shelf }: { title: string; shelf: Shelf }) {
  const note = shelfStateNote(shelf.state, undefined, "teacher");

  return (
    <>
      <PageHeader
        Icon={BookIcon}
        title={title}
        description={shelf.schools.length > 0 ? counted(shelfItems(shelf), SHELF_NOUNS.items) : undefined}
      />

      {note !== null && (
        <Alert tone={note.tone} title={note.title}>
          <p>{note.body}</p>
          {shelf.state === "needs_school" && (
            <div className="mt-3">
              <Button href={TEACHER_SCHOOLS_HREF} size="sm">
                اختر مدارسك
              </Button>
            </div>
          )}
        </Alert>
      )}

      {shelf.schools.map((school) => (
        <section key={school.uuid} className="space-y-4" aria-labelledby={`school-${school.uuid}`}>
          <h2 id={`school-${school.uuid}`} className="text-xl font-extrabold text-ink">
            {school.name}
          </h2>

          {school.links.length === 0 && school.books.length === 0 ? (
            <EmptyState
              Icon={BookIcon}
              title="لا كتب لموادك ومراحلك في هذه المدرسة بعد"
              description="نضيف روابط المدرسة وكتبها قريبًا."
            />
          ) : (
            <>
              {school.links.length > 0 && (
                <Section title="روابط المدرسة" count={counted(school.links.length, SHELF_NOUNS.links)}>
                  {school.links.map((link) => (
                    <LinkRow key={link.uuid} link={link} reportable={false} />
                  ))}
                </Section>
              )}

              {school.books.length > 0 && <BookList books={school.books} showYear />}
            </>
          )}
        </section>
      ))}
    </>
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
function LinkRow({ link, reportable = true }: { link: ShelfLink | GeneralLink; reportable?: boolean }) {
  const [reporting, setReporting] = useState(false);
  const [reported, setReported] = useState(false);
  const [problem, setProblem] = useState<string | null>(null);
  const label = link.title ?? "فتح المجلد";
  const track = "track_name" in link ? link.track_name : null;
  // A teacher's link spans several years, so its year is named beside it.
  const year = !reportable && "school_year_name" in link ? link.school_year_name : null;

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
        {year !== null && <Badge tone="neutral">{year}</Badge>}
        {track !== null && <Badge tone="info">{track}</Badge>}
        {!reportable ? null : reported ? (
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

/** A book with no subject serves every subject (FR-015), so every filter keeps it. */
const ALL_SUBJECTS = "كل المواد";

/**
 * «كتب PDF» with one filter button per subject, drawn once the books span two
 * or more subjects. The filter is display only: the server already chose what
 * is on the shelf (`BookShelf`), this narrows what the reader is looking at.
 */
function BookList({ books: list, showYear = false }: { books: ShelfBook[]; showYear?: boolean }) {
  const [open, setOpen] = useState<string | null>(null);
  const [subject, setSubject] = useState<string | null>(null);
  const subjects = [...new Set(list.map((book) => book.subject_name).filter((name): name is string => name !== null))].sort(
    (left, right) => left.localeCompare(right, "ar"),
  );
  const shown = subject === null ? list : list.filter((book) => book.subject_name === subject || book.subject_name === null);

  return (
    <Section title="كتب PDF" count={counted(shown.length, SHELF_NOUNS.books)}>
      {subjects.length > 1 && (
        <li className="flex flex-wrap gap-2" role="group" aria-label="تصفية الكتب بالمادة">
          <Button size="sm" variant={subject === null ? "primary" : "secondary"} pressed={subject === null} onClick={() => setSubject(null)}>
            الكل
          </Button>
          {subjects.map((name) => (
            <Button
              key={name}
              size="sm"
              variant={subject === name ? "primary" : "secondary"}
              pressed={subject === name}
              onClick={() => {
                setSubject(name);
                setOpen(null);
              }}
            >
              {name}
            </Button>
          ))}
        </li>
      )}
      {shown.map((book) => (
        <BookRow
          key={book.uuid}
          book={book}
          open={open === book.uuid}
          onToggle={() => setOpen((current) => (current === book.uuid ? null : book.uuid))}
          showYear={showYear}
        />
      ))}
    </Section>
  );
}

function BookRow({
  book,
  open,
  onToggle,
  showYear = false,
}: {
  book: ShelfBook;
  open: boolean;
  onToggle: () => void;
  /** A teacher's books span several years (US7); a student's are all their own year's. */
  showYear?: boolean;
}) {
  return (
    <li className="rounded-2xl border border-line p-3">
      <div className="flex flex-wrap items-center gap-3">
        <DocumentIcon className="h-5 w-5 shrink-0 text-primary-ink" />
        <div className="min-w-0 flex-1">
          <p className="truncate font-bold text-ink">{book.title}</p>
          <p className="text-xs text-ink-muted">
            {[showYear ? book.school_year_name : null, book.track_name, formatBookSize(book.size_bytes)].filter(Boolean).join(" · ")}
          </p>
        </div>
        <Badge tone={book.subject_name === null ? "neutral" : "info"}>{book.subject_name ?? ALL_SUBJECTS}</Badge>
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
