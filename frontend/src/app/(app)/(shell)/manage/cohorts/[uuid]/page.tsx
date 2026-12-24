"use client";

import { use, useCallback, useEffect, useState } from "react";
import Link from "next/link";

import { MessageStudentButton } from "@/components/community/MessageStudentButton";
import { CohortRoster } from "@/components/courses/CohortRoster";
import { Alert } from "@/components/ui/Alert";
import { Badge } from "@/components/ui/Badge";
import { Button } from "@/components/ui/Button";
import { Card } from "@/components/ui/Card";
import { ConfirmButton } from "@/components/ui/ConfirmButton";
import { NumberField, TextField, TextareaField } from "@/components/ui/Field";
import { EmptyState } from "@/components/ui/states/EmptyState";
import { ErrorState } from "@/components/ui/states/ErrorState";
import { RowsSkeleton } from "@/components/ui/states/LoadingSkeleton";
import {
  ClockIcon,
  HistoryIcon,
  MembersIcon,
  ScheduleIcon,
  SessionsIcon,
  SettingsIcon,
  SparkIcon,
  UsersIcon,
} from "@/components/icons";
import { PageHeader } from "@/components/ui/PageHeader";
import { SectionHeading } from "@/components/ui/SectionHeading";
import { StatTile } from "@/components/ui/StatTile";
import { classSessions, type ClassSession } from "@/lib/class-sessions";
import { SHORT_NOTICE_HINT } from "@/lib/short-notice";
import {
  cohortEventLabel,
  manageCohorts,
  type CohortHistoryEvent,
  type ManagedCohort,
} from "@/lib/cohorts";
import { userMessage } from "@/lib/errors";
import { formatDate, formatDateTime, localDateTimeToIso, statusLabel, statusTone, counted, NOUNS } from "@/lib/labels";
import { useViewerTimeZone } from "@/lib/viewer-time-zone";
import { useAuth } from "@/lib/auth-context";
import { P, can } from "@/lib/permissions";
import { arabicNumber } from "@/lib/numerals";

/**
 * One group: its week, its students, its history, and its own settings.
 *
 * ⚠️ THE PAGE EXISTS BECAUSE THE TIMETABLE HAD NOWHERE TO BE EDITED FROM. The
 * course's groups screen could create a group and assign a batch of existing
 * sessions to it, and that was all: there was no way to ADD a date to a group,
 * and no way to see the dates it already had beyond three summary labels.
 *
 * ⚠️ AND «FROM MY WEEKLY SCHEDULE» GENERATES SESSIONS, IT DOES NOT REFERENCE
 * SLOTS. `SetAvailability` deletes and recreates every row on each save, so a
 * slot's uuid changes whenever the teacher rewrites their week — a group that
 * pointed at slot uuids would lose its timetable at the first edit. What is
 * stored is a dated session with its own hour, which no later change to the
 * weekly pattern can reach back and move.
 */

export default function ManageCohortPage({
  params,
}: {
  params: Promise<{ uuid: string }>;
}) {
  const zone = useViewerTimeZone();
  const { uuid: cohortUuid } = use(params);
  const { user } = useAuth();
  /*
    ⚠️ THE GROUP IS `courses.update` AND ITS DATES ARE `sessions.manage`. An
    assistant holds the first and not the second (`RolePermissionMatrix` keeps
    the calendar's writes with the teacher), so «أضِف مواعيد» answered 403 and
    every session row linked into `/manage/sessions/{uuid}`, which the sidebar
    gate refuses them. A reader of the calendar (`sessions.view`) opens the
    session's own page instead; anybody else reads the row without a link.
  */
  const mayManageSessions = can(user, P.sessionsManage);
  const sessionHref = (session: ClassSession): string | null =>
    mayManageSessions
      ? `/manage/sessions/${session.uuid}`
      : can(user, P.sessionsView)
        ? `/sessions/${session.uuid}`
        : null;

  const [group, setGroup] = useState<
    (ManagedCohort & { course: { uuid: string; title: string } | null }) | null
  >(null);
  const [sessions, setSessions] = useState<ClassSession[]>([]);
  const [history, setHistory] = useState<CohortHistoryEvent[]>([]);

  const [loading, setLoading] = useState(true);
  const [failed, setFailed] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);
  const [note, setNote] = useState<string | null>(null);

  const [editing, setEditing] = useState(false);
  const [edit, setEdit] = useState({ name: "", description: "", capacity: "" });

  const today = new Date().toISOString().slice(0, 10);
  const [range, setRange] = useState({ from: today, to: today });
  const [oneOff, setOneOff] = useState({ title: "", startsAt: "", duration: "60" });

  const load = useCallback(() => {
    setLoading(true);
    setFailed(false);

    manageCohorts
      .show(cohortUuid)
      .then(setGroup)
      .catch(() => setFailed(true))
      .finally(() => setLoading(false));

    // Bounded from today onwards: a group in its second term has hundreds of
    // past lessons, and the question this page asks is «when do we meet next».
    classSessions
      .list({ cohort: cohortUuid, from: today, order: "asc" })
      .then((r) => setSessions(r.data ?? []))
      .catch(() => setSessions([]));

    manageCohorts
      .history(cohortUuid)
      .then((r) => setHistory(r.data ?? []))
      .catch(() => setHistory([]));
  }, [cohortUuid, today]);

  useEffect(load, [load]);

  /**
   * After an add or a removal on the roster: the counts and the log move, the
   * rest of the page does not — and a full `load()` would swap the whole page
   * for a skeleton and take the roster's success notice with it.
   */
  // Failures are ignored on purpose: this is a background redraw, and the
  // roster has already said whether the write itself landed.
  const refreshAfterRosterChange = () => {
    manageCohorts
      .show(cohortUuid)
      .then(setGroup)
      .catch(() => undefined);
    manageCohorts
      .history(cohortUuid)
      .then((r) => setHistory(r.data ?? []))
      .catch(() => undefined);
  };

  const run = (promise: Promise<unknown>, done?: () => void) => {
    setBusy(true);
    setError(null);
    setNote(null);

    promise
      .then(() => {
        load();
        done?.();
      })
      .catch((e: unknown) => setError(userMessage(e)))
      .finally(() => setBusy(false));
  };

  if (loading) return <RowsSkeleton count={4} />;
  if (failed || group === null) return <ErrorState onRetry={load} />;

  const courseUuid = group.course?.uuid ?? "";

  return (
    <div className="space-y-6">
      <div className="flex flex-wrap items-center gap-2 text-sm text-ink-muted">
        {courseUuid !== "" && (
          <>
            <Link
              href={`/manage/courses/${courseUuid}/cohorts`}
              className="rounded transition hover:text-primary-ink focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary"
            >
              ← مجموعات «{group.course?.title}»
            </Link>
          </>
        )}
      </div>

      <PageHeader
        Icon={UsersIcon}
        title={group.name}
        description={
          group.description !== null && group.description !== "" ? group.description : undefined
        }
        actions={
        <>
          <Badge tone={statusTone(group.status)}>{statusLabel(group.status)}</Badge>
          {group.is_full && <Badge tone="danger">مكتملة</Badge>}
          {group.status !== "archived" && (
            <Button
              size="sm"
              variant="ghost"
              iconStart={<SettingsIcon className="h-4 w-4" />}
              onClick={() => {
                setEditing((was) => !was);
                setEdit({
                  name: group.name,
                  description: group.description ?? "",
                  capacity: group.capacity === null ? "" : String(group.capacity),
                });
              }}
            >
              تعديل
            </Button>
          )}
        </>
        }
      />

      {/*
        ⛔ WHY THIS GROUP IS NOT ON SALE (٠٣٦ · FR-014). Without the sentence the
        teacher reads the absence as a mistake of theirs and goes looking for a
        setting that was never the problem — and in one of the three cases there
        is no setting at all, because the platform has not priced the plan yet.

        ⛔ THE SERVER SENDS THE VERDICT AND THE WORDS. Re-deriving «is this on
        sale» here from the status and the seat count is the two-spellings defect
        that made a paid-for recording unreachable in ٠١٨; and the sentence is
        the backend's because the three cases are its own enum.

        `tone="warning"` rather than `danger`: nothing is broken, and one of the
        three resolves itself without the teacher doing anything.
      */}
      {group.absence_reason !== undefined && (
        <div className="animate-float-in">
          <Alert tone="warning" title={group.absence_reason.label}>
            {group.absence_reason.remedy ?? "لا إجراء مطلوب منك — المنصّة تُسعّر الباقة."}
          </Alert>
        </div>
      )}

      {error !== null && (
        <div className="animate-float-in">
          <Alert tone="danger" title="تعذّر تنفيذ الإجراء">
            {error}
          </Alert>
        </div>
      )}

      {note !== null && (
        <div className="animate-float-in">
          <Alert tone="info" title={note} />
        </div>
      )}

      {editing && (
        <Card>
          <div className="animate-float-in space-y-3">
            <SectionHeading id="group-details" Icon={SettingsIcon} title="بيانات المجموعة" />
            <TextField
              id="group-name"
              label="الاسم"
              value={edit.name}
              onChange={(value) => setEdit({ ...edit, name: value })}
            />
            <TextareaField
              id="group-description"
              label="الوصف"
              rows={2}
              value={edit.description}
              onChange={(value) => setEdit({ ...edit, description: value })}
              hint="سطر يقرؤه الطالب وهو يختار بين المجموعات."
            />
            <NumberField
              id="group-capacity"
              label="السعة"
              min={1}
              value={edit.capacity}
              onChange={(value) => setEdit({ ...edit, capacity: value })}
              hint="اتركه فارغاً لبلا حدّ."
            />
            <div className="flex flex-wrap gap-2">
              <Button
                size="sm"
                loading={busy}
                loadingLabel="جارٍ الحفظ"
                disabled={edit.name.trim() === ""}
                onClick={() =>
                  run(
                    manageCohorts.update(cohortUuid, {
                      name: edit.name.trim(),
                      /* Empty means «no description», a value and not an
                         omission: sending nothing would leave the old text
                         standing with no way to clear it. */
                      description: edit.description.trim() === "" ? null : edit.description.trim(),
                      /* ⚠️ AND AN EMPTY CAPACITY IS `null`, NEVER `0`: zero is a
                         group nobody may ever join. */
                      capacity: edit.capacity.trim() === "" ? null : Number(edit.capacity),
                    }),
                    () => setEditing(false),
                  )
                }
              >
                احفظ
              </Button>
              <Button size="sm" variant="ghost" onClick={() => setEditing(false)}>
                إلغاء
              </Button>

              <span className="grow" />

              {group.status === "open" && (
                <Button
                  size="sm"
                  variant="ghost"
                  onClick={() => run(manageCohorts.update(cohortUuid, { status: "closed" }))}
                >
                  أغلِق الانضمام
                </Button>
              )}
              {group.status === "closed" && (
                <Button
                  size="sm"
                  variant="ghost"
                  onClick={() => run(manageCohorts.update(cohortUuid, { status: "open" }))}
                >
                  افتح الانضمام
                </Button>
              )}

              {/* ⚠️ ARMED, BECAUSE ARCHIVING CANNOT BE TAKEN BACK — there is no
                  delete and no un-archive. */}
              <ConfirmButton
                variant="danger"
                size="sm"
                confirmLabel="تأكيد الأرشفة"
                onConfirm={() => run(manageCohorts.archive(cohortUuid))}
              >
                أرشِف
              </ConfirmButton>
            </div>
          </div>
        </Card>
      )}

      <div className="grid grid-cols-1 gap-4 sm:grid-cols-3">
        <StatTile Icon={MembersIcon} label="الطلاب" value={arabicNumber(group.members_count)} />
        <StatTile
          Icon={SessionsIcon}
          label="حصص قادمة"
          value={arabicNumber(sessions.length)}
        />
        <StatTile
          Icon={SparkIcon}
          label="المقاعد"
          value={group.capacity === null ? "بلا حدّ" : counted(group.seats_left ?? 0, NOUNS.seatsAvailable)}
          hint={group.capacity === null ? undefined : `من ${group.capacity}`}
        />
      </div>

      {/*
        ⚠️ ADDING DATES IS TWO CONTROLS, NOT ONE, BECAUSE THEY ANSWER DIFFERENT
        QUESTIONS. «من جدولي الأسبوعيّ» repeats the teacher's weekly pattern over
        a range — the ordinary way a term is filled — and «موعد واحد» is the
        make-up lesson that falls outside it. Folding the second into the first
        would mean editing the weekly schedule to add one Tuesday.
      */}
      {mayManageSessions && (
        <Card>
          <div className="mb-4">
            <SectionHeading
              id="group-add-dates"
              Icon={ScheduleIcon}
              title="أضِف مواعيد لهذه المجموعة"
              description="يولِّد حصصاً من جدول توفّرك الأسبوعيّ داخل المدى. المواعيد المتداخلة أو الواقعة في فترة تجميد تُتخطّى ويُقال لك أيّها."
            />
          </div>

          <div className="grid grid-cols-1 gap-4 md:grid-cols-2">
            <TextField
              id="generate-from"
              label="من تاريخ"
              type="date"
              value={range.from}
              onChange={(from) => setRange({ ...range, from })}
            />
            <TextField
              id="generate-to"
              label="إلى تاريخ"
              type="date"
              value={range.to}
              onChange={(to) => setRange({ ...range, to })}
            />
          </div>

          <div className="mt-4">
            <Button
              loading={busy}
              loadingLabel="جارٍ التوليد"
              disabled={courseUuid === "" || range.from === "" || range.to === "" || range.to <= range.from}
              onClick={() =>
                run(
                  classSessions
                    .generate({
                      course_uuid: courseUuid,
                      from: range.from,
                      to: range.to,
                      cohort_uuid: cohortUuid,
                      type: "group",
                      // The group's own ceiling, or a sensible open number when it
                      // declared none — the seat count is the session's, and a
                      // group with no limit is not a session with no seats.
                      seats_total: group.capacity ?? 30,
                      title: group.name,
                    })
                    .then((result) => {
                      setNote(
                        `أُنشِئت ${counted(result.created.length, NOUNS.sessions)}` +
                          (result.skipped.length > 0
                            ? ` · تُخطّيت ${arabicNumber(result.skipped.length)} (تداخل أو تجميد)`
                            : ""),
                      );
                    }),
                )
              }
            >
              ولِّد المواعيد
            </Button>
          </div>

          <div className="mt-6 border-t border-line pt-4">
            <div className="mb-3">
              <SectionHeading
                id="group-one-off"
                level={4}
                Icon={ClockIcon}
                title="أو موعد واحد خارج الجدول"
              />
            </div>
            <div className="grid grid-cols-1 gap-4 md:grid-cols-3">
              <TextField
                id="one-off-title"
                label="عنوان الحصة"
                value={oneOff.title}
                onChange={(title) => setOneOff({ ...oneOff, title })}
              />
              <TextField
                id="one-off-starts"
                label="موعد البدء"
                type="datetime-local"
                value={oneOff.startsAt}
                onChange={(startsAt) => setOneOff({ ...oneOff, startsAt })}
              />
              <NumberField
                id="one-off-duration"
                label="المدة (دقيقة)"
                min={5}
                value={oneOff.duration}
                onChange={(duration) => setOneOff({ ...oneOff, duration })}
              />
            </div>
            <p className="mt-3 text-xs text-ink-muted">{SHORT_NOTICE_HINT}</p>
            <div className="mt-4">
              <Button
                variant="secondary"
                loading={busy}
                loadingLabel="جارٍ الإضافة"
                disabled={courseUuid === "" || oneOff.title === "" || oneOff.startsAt === ""}
                onClick={() =>
                  run(
                    classSessions.create({
                      course_uuid: courseUuid,
                      title: oneOff.title,
                      type: "group",
                      cohort_uuid: cohortUuid,
                      // ⚠️ CONVERTED, NEVER SENT RAW. The input's value is a naive
                      // wall clock and the API runs on UTC, so the string alone
                      // moves the lesson by the operator's own offset.
                      starts_at: localDateTimeToIso(oneOff.startsAt, zone),
                      duration_minutes: Number(oneOff.duration),
                      seats_total: group.capacity ?? 30,
                    }),
                    () => setOneOff({ title: "", startsAt: "", duration: "60" }),
                  )
                }
              >
                أضِف الموعد
              </Button>
            </div>
          </div>
        </Card>
      )}

      <Card>
        <div className="mb-3">
          <SectionHeading id="group-upcoming" Icon={SessionsIcon} title="مواعيد المجموعة القادمة" />
        </div>

        {sessions.length === 0 ? (
          <EmptyState
            title="لا مواعيد قادمة"
            description={
              mayManageSessions
                ? "ولِّد مواعيد من جدولك الأسبوعيّ أعلاه، أو أضِف موعداً واحداً."
                : "يضيف المدرّس مواعيد هذه المجموعة، وتظهر هنا حين تُجدوَل."
            }
          />
        ) : (
          <ul className="space-y-2">
            {sessions.map((session, index) => {
              const href = sessionHref(session);

              return (
                <li
                  key={session.uuid}
                  className="animate-float-in flex flex-wrap items-center justify-between gap-3 rounded-xl border border-line bg-surface p-3"
                  style={{ animationDelay: `${Math.min(index, 8) * 30}ms` }}
                >
                  {/*
                    ⚠️ العنوانُ نفسُه هو الرابط، وكانت الكلمةَ «تعديل» وحدَها في
                    آخرِ السطر. الحصّةُ لها شاشةٌ كاملةٌ — الحضورُ والغرفةُ
                    والتسجيلُ والإلغاء — و«تعديل» تَعِدُ بحقلٍ واحد، فلا شيءَ في
                    الصفِّ كان يقولُ إنّ للحصّةِ مكاناً يُدخَلُ إليه. وهدفُ الضغطِ
                    صارَ العنوانَ والتاريخَ معاً بدلَ كلمةٍ من خمسةِ أحرف.
                  */}
                  {href !== null ? (
                    <Link
                      href={href}
                      className="min-w-0 rounded focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary"
                    >
                      <p className="truncate text-sm font-medium text-ink underline-offset-4 hover:underline">
                        {session.title}
                      </p>
                      <p className="text-xs text-ink-muted">{formatDateTime(session.starts_at, zone)}</p>
                    </Link>
                  ) : (
                    <div className="min-w-0">
                      <p className="truncate text-sm font-medium text-ink">{session.title}</p>
                      <p className="text-xs text-ink-muted">{formatDateTime(session.starts_at, zone)}</p>
                    </div>
                  )}
                  <div className="flex items-center gap-2">
                    <Badge tone={statusTone(session.status)}>{statusLabel(session.status)}</Badge>
                    {/* Changing a date is the session's own screen — a second
                        spelling of «change the time» here would be one more place
                        the overlap and freeze rules could disagree. */}
                    {href !== null && (
                      <Link
                        href={href}
                        className="rounded text-xs text-primary-ink underline focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary"
                      >
                        افتح الحصة
                      </Link>
                    )}
                  </div>
                </li>
              );
            })}
          </ul>
        )}
      </Card>

      <div className="grid grid-cols-1 gap-4 lg:grid-cols-2">
        <Card>
          {/* The SectionHeading look spelled by hand: the count sits in a `<bdi>`,
              and that component's title is a plain string. */}
          <h3 className="mb-3 flex items-center gap-2 text-lg font-bold text-ink">
            <span className="grid h-8 w-8 shrink-0 place-items-center rounded-lg bg-primary-soft text-primary-ink">
              <MembersIcon className="h-4 w-4" />
            </span>
            <span>
              الطلاب (<bdi>{arabicNumber(group.members_count)}</bdi>)
            </span>
          </h3>

          {/* One roster, the same controls as the course's groups screen — two
              lists of one group, one with «إخراج» and one without, is the drift
              this page would otherwise start. */}
          <CohortRoster
            cohortUuid={cohortUuid}
            courseUuid={courseUuid}
            archived={group.status === "archived"}
            onChanged={refreshAfterRosterChange}
            rowActions={(member) => (
              <MessageStudentButton studentUuid={member.uuid} studentName={member.name} />
            )}
          />
        </Card>

        <Card>
          <div className="mb-3">
            <SectionHeading id="group-history" Icon={HistoryIcon} title="سجلّ العضوية" />
          </div>

          {history.length === 0 ? (
            <p className="text-sm text-ink-muted">لا حركة على هذه المجموعة بعد.</p>
          ) : (
            <ol className="space-y-2">
              {history.slice(0, 20).map((row) => (
                <li key={row.uuid} className="border-s-2 border-line ps-3 text-xs">
                  <p className="text-ink">
                    {row.student?.name ?? "طالب"} — {cohortEventLabel(row.event)}
                    {row.event === "transferred" && row.from_cohort?.name != null && (
                      <> من «{row.from_cohort.name}»</>
                    )}
                  </p>
                  {/* ⚠️ THE REASON IS SHOWN WHEN THERE IS ONE. A rejection has to
                      carry one and the student reads it; a log that dropped it
                      would leave the teacher unable to see what the student was
                      told. */}
                  {row.reason !== null && <p className="text-ink-muted">{row.reason}</p>}
                  <p className="text-ink-muted">{formatDate(row.created_at)}</p>
                </li>
              ))}
            </ol>
          )}
        </Card>
      </div>
    </div>
  );
}
