"use client";

import Link from "next/link";

import { useCallback, useEffect, useState } from "react";

import { SessionCard } from "@/components/sessions/SessionCard";
import { Alert } from "@/components/ui/Alert";
import { Button } from "@/components/ui/Button";
import { Card } from "@/components/ui/Card";
import { NumberField, SelectField, TextField } from "@/components/ui/Field";
import { PageHeader } from "@/components/ui/PageHeader";
import { SectionHeading } from "@/components/ui/SectionHeading";
import { ScheduleIcon, SessionsIcon } from "@/components/icons";
import { EmptyState } from "@/components/ui/states/EmptyState";
import { ErrorState } from "@/components/ui/states/ErrorState";
import { RowsSkeleton } from "@/components/ui/states/LoadingSkeleton";
import {
  classSessions,
  type ClassSession,
  type GenerateResult,
  type WorkspaceTeacher,
} from "@/lib/class-sessions";
import { SHORT_NOTICE_HINT } from "@/lib/short-notice";
import { api, fieldErrors } from "@/lib/api";
import { localDateTimeToIso, counted, NOUNS } from "@/lib/labels";
import type { CourseOption } from "@/lib/types";
import { manageCohorts, type CohortOption } from "@/lib/cohorts";
import { userMessage } from "@/lib/errors";
import { useAuth } from "@/lib/auth-context";
import { can, P } from "@/lib/permissions";
import { formatSessionTime, ROOMLESS } from "@/lib/session-format";
import { useViewerTimeZone } from "@/lib/viewer-time-zone";
import { useNewest } from "@/lib/use-newest";

/** The local date, as `YYYY-MM-DD`. */
function today(): string {
  // en-CA writes the local date as YYYY-MM-DD.
  return new Date().toLocaleDateString("en-CA");
}

/**
 * The filter «حصصي» opens with, and the shortcuts that write into it.
 *
 * ⚠️ THE DEFAULT USED TO BE «EVERYTHING, OLDEST FIRST», WHICH IS THE ONE ANSWER
 * NOBODY WANTS. The list was fetched with no parameters at all and paginates at
 * fifty, so a workspace with a year of history opened on the teacher's first
 * ever week — under a heading that says «حصصي», on the screen they reach for to
 * start a lesson that begins in a minute.
 *
 * ⚠️ AND «المجموعة» IS THE COURSE. No group entity exists anywhere in this
 * product — `AnnouncementAudience` and `ConversationKind` both say so in as many
 * words — and every schedulable session has carried a course since 006, so
 * enrolment in it IS the durable set of students. Offering a «مجموعة» picker
 * backed by anything else would be a second answer to a question the course
 * already answers. `subject` is deliberately absent for the opposite reason: the
 * column exists and NOTHING in the product writes it, so a filter on it would
 * return nothing, always.
 *
 * The dates are the BROWSER's. A teacher in another timezone sees the boundary
 * hour of the wrong day, which is a wrong row on a list rather than a wrong
 * answer to anything — the server owns every decision that matters.
 */
type Filters = {
  from: string;
  to: string;
  teacher: string;
  course: string;
  status: string;
  order: "asc" | "desc";
};

const TODAY: Filters = {
  from: "",
  to: "",
  teacher: "",
  course: "",
  status: "",
  order: "asc",
};

/**
 * The three answers a teacher wants without touching a date field.
 *
 * They write into the same state the fields do rather than living beside it: two
 * places holding «which dates» is two answers that disagree the moment somebody
 * edits one of them. Looking BACKWARDS also flips the order — ascending over a
 * past range is the «oldest fifty» defect wearing the other face.
 */
const SHORTCUTS: Record<
  string,
  { label: string; apply: (current: Filters) => Filters }
> = {
  today: {
    label: "اليوم",
    apply: (current) => ({
      ...current,
      from: today(),
      to: today(),
      order: "asc",
    }),
  },
  upcoming: {
    label: "القادمة",
    apply: (current) => ({ ...current, from: today(), to: "", order: "asc" }),
  },
  past: {
    label: "السابقة",
    apply: (current) => ({ ...current, from: "", to: today(), order: "desc" }),
  },
};

const STATUS_OPTIONS = [
  { value: "scheduled", label: "مجدولة" },
  { value: "live", label: "جارية" },
  { value: "completed", label: "منتهية" },
  { value: "cancelled", label: "ملغاة" },
  { value: "interrupted", label: "انقطعت" },
  { value: "suspended", label: "معلّقة" },
];

/**
 * Whether a shortcut is the range currently showing.
 *
 * Compared on the three fields a shortcut writes and nothing else: a teacher who
 * picked «اليوم» and then narrowed to one course is still looking at today, and
 * un-highlighting the button there would say the shortcut had been left.
 */
function sameRangeAs(current: Filters, candidate: Filters): boolean {
  return (
    current.from === candidate.from &&
    current.to === candidate.to &&
    current.order === candidate.order
  );
}

/**
 * Why the list is empty, in terms of what was actually asked for.
 *
 * ⚠️ THE GENERATOR SENTENCE IS THE WRONG ANSWER FOR EVERY NARROWED VIEW. «ولّد
 * حصصاً من جدول توفّرك» under a course filter tells a teacher with a full week
 * that their calendar is empty, and sends them to create sessions they already
 * have.
 */
function emptyReason(filters: Filters): string {
  if (
    filters.course !== "" ||
    filters.teacher !== "" ||
    filters.status !== ""
  ) {
    return "لا حصص تطابق هذه الفلاتر. جرّب «امسح الفلاتر».";
  }

  if (filters.to !== "" && filters.from === "") return "لا حصص سابقة بعد.";

  if (filters.from !== "" && filters.to === filters.from) {
    return "لا حصص لك اليوم. اختر «القادمة» لترى ما بعدها.";
  }

  return "لا حصص قادمة. ولّد حصصاً من جدول توفّرك الأسبوعي لتظهر هنا.";
}

/** Only what was actually chosen — an empty string is not a filter. */
function queryFrom(filters: Filters): Record<string, string> {
  return Object.fromEntries(
    Object.entries(filters).filter(([, value]) => value !== ""),
  ) as Record<string, string>;
}

/**
 * The teacher's calendar, and the generator that fills it.
 *
 * The weekly availability this reads has been published on the public
 * marketplace since spec 001 with no way to book into it. This screen is the
 * producer that was missing.
 */
export default function ManageSessionsPage() {
  const zone = useViewerTimeZone();
  const { user, loading: authLoading } = useAuth();
  /*
    ⛔ AN ACCOUNT WITH NO TEACHER PROFILE CANNOT HOST, AND IT WAS TOLD SO LAST
    (2026-09-26). A workspace owner who never went through the teacher
    application saw both forms whole, filled them, and read «لا يوجد ملفّ مدرّس
    لحسابك» only after pressing the button — the server derives the host from the
    signed-in account (`resolveTeacherProfile`), so there was never anything the
    forms could have done. `teacher_profile_uuid` on `/auth/me` is the same
    `$user->teacherProfile` relation that refusal reads. Decided only once the
    session is known: `user` is null on the first paint for everybody.
  */
  const cannotHost = !authLoading && user !== null && user.teacher_profile_uuid == null;
  const [sessions, setSessions] = useState<ClassSession[]>([]);
  // Opens on today, which is what the shortcut of the same name writes.
  const [filters, setFilters] = useState<Filters>(() =>
    SHORTCUTS.today.apply(TODAY),
  );
  const [loading, setLoading] = useState(true);
  const [failed, setFailed] = useState(false);

  const [from, setFrom] = useState("");
  const [to, setTo] = useState("");
  /*
   * ⚠️ THERE IS NO «WHICH TEACHER» FIELD ANY MORE, AND THAT IS THE PRODUCT SHAPE.
   * This platform is one independent teacher per workspace — not an academy with
   * staff underneath — so the server derives the profile from the signed-in user
   * (`StoreClassSessionRequest::resolveTeacherProfile`). A picker here asked a
   * teacher to identify themselves from a list of one, and it did worse than that:
   * it lived in the generator card while GATING the create button of the card
   * below, so the one-off form's four fields could all be filled and the button
   * stayed grey with nothing saying why.
   *
   * `teachers` survives for the FILTER at the bottom, which is a different
   * question — «whose sessions am I looking at» — and is already hidden when the
   * workspace has only one.
   */
  const [teachers, setTeachers] = useState<WorkspaceTeacher[]>([]);
  /*
   * ⚠️ AND THE COURSE WAS NEVER ASKED FOR AT ALL. The server has required it since
   * spec 006 — the session price is a property of the course, so a session with no
   * course has no price and can never consume a credit — while this screen neither
   * offered the field nor sent it. Every submission was 422 on a field the operator
   * could not see.
   */
  const [courseUuid, setCourseUuid] = useState("");
  const [courseList, setCourseList] = useState<CourseOption[]>([]);
  // «No courses» is said only once the list has answered — not on the first paint.
  const [coursesLoaded, setCoursesLoaded] = useState(false);
  const noCourses = coursesLoaded && courseList.length === 0;
  const [generating, setGenerating] = useState(false);
  const [result, setResult] = useState<GenerateResult | null>(null);
  const [error, setError] = useState("");
  const [errors, setErrors] = useState<Record<string, string>>({});

  // The one-off form. It shares only the course with the generator above; the
  // teacher is no longer asked for on either.
  const [oneOff, setOneOff] = useState({
    title: "",
    startsAt: "",
    duration: "60",
    seats: "1",
    cohortUuid: "",
  });
  /*
    ⚠️ THE GROUPS OF THE CHOSEN COURSE. A group lesson must name one from the
    moment it is created — before that rule, every group session made here was
    born with no group, and the teacher's first group then removed all of them
    from every student's discovery list at a stroke.
  */
  const [cohorts, setCohorts] = useState<CohortOption[]>([]);
  const [creating, setCreating] = useState(false);
  const [oneOffError, setOneOffError] = useState("");
  const [oneOffErrors, setOneOffErrors] = useState<Record<string, string>>({});
  // The start of the session just created — the list below may be filtered to a
  // day it is not on, so without this a 201 looked exactly like nothing happening.
  const [createdAt, setCreatedAt] = useState("");

  // Loaded once. A failure here leaves the pickers empty and the buttons
  // disabled, which is the honest state — it must not blank the calendar below.
  useEffect(() => {
    classSessions
      .workspaceTeachers()
      .then((response) => setTeachers(response.data))
      .catch(() => setTeachers([]));

    api
      .get<{ data: CourseOption[] }>("/courses/options")
      .then((response) => {
        setCourseList(response.data);
        setCoursesLoaded(true);
      })
      .catch(() => setCourseList([]));
  }, []);

  // Refetched per course, and cleared first: a stale list from the previous
  // course is a picker offering groups the server will refuse.
  useEffect(() => {
    setCohorts([]);
    setOneOff((current) => ({ ...current, cohortUuid: "" }));

    if (courseUuid === "") return;

    manageCohorts
      .list(courseUuid)
      .then((response) => setCohorts((response.data ?? []).filter((c) => c.status !== "archived")))
      .catch(() => setCohorts([]));
  }, [courseUuid]);

  const newest = useNewest();
  const load = useCallback(() => {
    setLoading(true);
    setFailed(false);

    newest(classSessions.list(queryFrom(filters)))
      .then((response) => setSessions(response.data ?? []))
      .catch(() => setFailed(true))
      .finally(() => setLoading(false));
  }, [filters, newest]);

  useEffect(load, [load]);

  const generate = async () => {
    setGenerating(true);
    setError("");
    setErrors({});
    setResult(null);

    try {
      setResult(
        await classSessions.generate({
          course_uuid: courseUuid,
          from,
          to,
        }),
      );
      load();
    } catch (err: unknown) {
      setErrors(fieldErrors(err));
      setError(userMessage(err));
    } finally {
      setGenerating(false);
    }
  };

  const createOne = async () => {
    setOneOffError("");
    setOneOffErrors({});
    setCreatedAt("");

    /*
      ⛔ THE BUTTON USED TO BE GREY UNTIL EVERY FIELD WAS FULL, AND SAID NOTHING
      (2026-09-26). A teacher pressing «إنشاء الحصة» before the group field had
      even appeared — no course chosen yet, so no groups to list — got a dead
      button and no reason. It is pressable now, and a press names what is
      missing, beside each field and in one sentence under the button (the
      course field lives in the card above, out of sight).
    */
    const missing: Record<string, string> = {};

    if (courseUuid === "") {
      missing.course_uuid = noCourses
        ? "لا كورس لديك بعد — أنشئ كورساً أولاً، فالحصة تتبع كورساً."
        : "اختر الكورس من الحقل أعلى الصفحة.";
    }
    if (oneOff.title.trim() === "") missing.title = "اكتب عنوان الحصة.";
    if (oneOff.startsAt === "") missing.starts_at = "اختر موعد البدء.";
    if (Number(oneOff.seats) > 1 && oneOff.cohortUuid === "") {
      missing.cohort_uuid =
        courseUuid !== "" && cohorts.length === 0
          ? "حصة المجموعة تحتاج مجموعة، ولا مجموعة في هذا الكورس بعد."
          : "اختر المجموعة التي تنتمي إليها الحصة.";
    }

    if (Object.keys(missing).length > 0) {
      setOneOffErrors(missing);
      setOneOffError(Object.values(missing).join(" "));
      if (missing.course_uuid !== undefined) {
        setErrors((current) => ({ ...current, course_uuid: missing.course_uuid }));
      }

      return;
    }

    setCreating(true);

    const seats = Number(oneOff.seats);
    const startsAt = localDateTimeToIso(oneOff.startsAt, zone);

    try {
      await classSessions.create({
        course_uuid: courseUuid,
        title: oneOff.title,
        // Declared, never inferred from the seat count (FR-001أ) — but one seat
        // has exactly one meaning, and making the teacher say it twice invites
        // the pair to disagree.
        type: seats === 1 ? "individual" : "group",
        // Sent only for a group lesson: the server refuses one without it, and
        // an individual slot has no group to name yet.
        ...(seats === 1 ? {} : { cohort_uuid: oneOff.cohortUuid }),
        // ⚠️ CONVERTED, NEVER SENT RAW. The input's value is a naive wall clock
        // and the API runs on UTC, so the string alone moved a lesson by the
        // operator's own offset — three hours, on the screen that schedules it.
        starts_at: startsAt,
        duration_minutes: Number(oneOff.duration),
        seats_total: seats,
      });

      setOneOff({ title: "", startsAt: "", duration: "60", seats: "1", cohortUuid: "" });
      setCreatedAt(startsAt);
      // Show the upcoming range so the new session is in the list; the filter
      // change reloads it. ponytail: a session created in the past is not shown.
      setFilters((current) => SHORTCUTS.upcoming.apply(current));
    } catch (err: unknown) {
      setOneOffErrors(fieldErrors(err));
      setOneOffError(userMessage(err));
    } finally {
      setCreating(false);
    }
  };

  return (
    <div className="space-y-6">
      <PageHeader Icon={SessionsIcon} title="حصصي" />

      {cannotHost ? (
        <Alert tone="warning" title="لا يمكن إنشاء حصص من هذا الحساب بعد">
          الحصة تُنشأ باسم مدرّس، ولا يوجد ملفّ مدرّس لحسابك — يُنشأ الملفّ حين
          يُعتمد طلب انضمامك مدرّساً على المنصّة. تواصل مع إدارة المنصّة لإنشائه،
          وبعدها يظهر هنا توليد الحصص من جدول توفّرك وإنشاء حصة واحدة. الحصص
          الموجودة تبقى معروضة أسفله.
        </Alert>
      ) : (
      <>
      <Card>
        <div className="mb-4">
          <SectionHeading id="generate-sessions" Icon={ScheduleIcon} title="توليد حصص من جدول التوفّر" />
        </div>

        {/*
          ⚠️ صفٌّ للكورسِ وصفٌّ للمَدى، لا شبكةٌ واحدةٌ تُوزّعُ الثلاثةَ بالترتيب.
          بعمودَينِ متساويَينِ كانَ الكورسُ يقتسمُ السطرَ مع «من تاريخ» ويهبطُ
          «إلى تاريخ» وحدَه إلى السطرِ التالي — فطرفا مدًى واحدٍ منفصلانِ بينما
          حقلٌ لا علاقةَ له بهما يقفُ بجانبِ أحدِهما. والقراءةُ تتبعُ المعنى:
          «أيُّ كورس» سؤالٌ قائمٌ بذاتِه، و«من … إلى» سؤالٌ واحدٌ بطرفَين.

          ⚠️ ولا `className` على حقلٍ من `components/ui/`: مظهرُ تلك العائلةِ
          مجموعةٌ مغلقةٌ من الصيغ، فامتدادُ العمودِ يعيشُ في الحاويةِ لا في
          الحقل — وهذا هو سببُ الشبكتَينِ بدلَ `md:col-span-2`.
        */}
        <div className="space-y-4">
          {/* Every session belongs to a course (its price lives there), so with
              none the two forms below can only fail — say so before they are filled. */}
          {noCourses && (
            <Alert tone="warning" title="لا كورس لديك بعد">
              الحصة تتبع كورساً، فأنشئ كورسك الأول ثم عُد إلى هنا.{" "}
              {can(user, P.coursesCreate) && (
                <Link
                  href="/manage/courses/new"
                  className="rounded font-semibold underline focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary"
                >
                  أنشئ كورساً
                </Link>
              )}
            </Alert>
          )}
          <SelectField
            id="course_uuid"
            label="الكورس"
            value={courseUuid}
            onChange={setCourseUuid}
            placeholder="اختر الكورس"
            options={courseList.map((course) => ({
              value: course.uuid,
              label: course.title,
            }))}
            error={errors.course_uuid}
          />

          <div className="grid grid-cols-1 gap-4 md:grid-cols-2">
            <TextField
              id="from"
              label="من تاريخ"
              type="date"
              value={from}
              onChange={setFrom}
              error={errors.from}
            />
            <TextField
              id="to"
              label="إلى تاريخ"
              type="date"
              value={to}
              onChange={setTo}
              error={errors.to}
            />
          </div>
        </div>

        <div className="mt-4 flex items-center gap-3">
          <Button
            onClick={generate}
            loading={generating}
            disabled={from === "" || to === "" || courseUuid === ""}
          >
            توليد
          </Button>
          {/* Reached from here rather than from the nav: freezing is an action
              on the calendar, not a section of the product. Gated on
              `freeze.manage`, the permission `POST /freeze-periods` asks — not
              on `sessions.manage`, which an assistant holds without it. */}
          {can(user, P.freezeManage) && (
            <Button href="/manage/freeze" variant="secondary">
              فترات التجميد
            </Button>
          )}
        </div>

        {error !== "" && (
          <div className="mt-4">
            <Alert tone="danger" title="تعذّر التوليد">
              {error}
            </Alert>
          </div>
        )}

        {result !== null && (
          <div className="mt-4 space-y-3">
            {/*
              ⚠️ ZERO IS NOT A SUCCESS, AND SAYING «تمّ التوليد» OVER IT IS THE
              WHOLE COMPLAINT. Reported from production: the generator answered
              «تمّ التوليد — أُنشئت 0 حصة» in a green box. The cause was that the
              teacher had no `availability_slots` at all, and nothing on the screen
              said so — so the only reading left was that the button is broken.

              `skipped` is empty in that case too: there was no candidate slot to
              skip. An empty schedule produces an empty everything, which is why
              the COUNT itself has to carry the message.

              ⚠️ AND IT NOW LINKS SOMEWHERE, WHICH IT DELIBERATELY DID NOT UNTIL
              2026-09-06. This comment used to say a link would be dead, and it was
              right: `availability_slots` had readers here and on the public teacher
              page, and its one writer ran once, at application submission. The
              editor exists now (`/settings/profile` · `PUT /teacher/availability`),
              so the sentence names the cause AND the way to fix it — which is what
              «لم تُنشَأ أيّ حصة» could never do before.
            */}
            {result.created.length === 0 ? (
              <Alert tone="warning" title="لم تُنشَأ أيّ حصة">
                لا مواعيد في جدول التوفّر ضمن هذا النطاق، فلم يكن هناك ما
                يُولَّد منه.{" "}
                <Link
                  href="/settings/profile"
                  className="font-semibold underline"
                >
                  حدِّث مواعيدك الأسبوعية
                </Link>{" "}
                ثم أعد التوليد، أو استخدم «حصة واحدة» أسفله لتحديد موعد بعينه.
              </Alert>
            ) : (
              <Alert tone="success" title="تمّ التوليد">
                أُنشئت {counted(result.created.length, NOUNS.sessions)}.
              </Alert>
            )}

            {/* Never swallowed: a teacher who is not told what was skipped
                believes their week is full when half of it was never created. */}
            {result.skipped.length > 0 && (
              <Alert tone="warning" title="مواعيد تُخطّيت">
                <ul className="space-y-1">
                  {result.skipped.map((item) => (
                    <li key={item.starts_at}>
                      <bdi>{item.starts_at}</bdi> — {item.reason}
                    </li>
                  ))}
                </ul>
              </Alert>
            )}
          </div>
        )}
      </Card>

      <Card>
        <div className="mb-4">
          <SectionHeading
            id="single-session"
            Icon={SessionsIcon}
            title="حصة واحدة"
            description={
              <>
                خارج الجدول الأسبوعي — موعد بعينه لمرة واحدة. التداخل مع حصة
                أخرى مرفوض، وكذلك أي موعد داخل فترة تجميد.
              </>
            }
          />
        </div>

        <div className="grid grid-cols-1 gap-4 md:grid-cols-2">
          <TextField
            id="one_off_title"
            label="عنوان الحصة"
            value={oneOff.title}
            onChange={(title) => setOneOff({ ...oneOff, title })}
            error={oneOffErrors.title}
          />
          <TextField
            id="one_off_starts_at"
            label="موعد البدء"
            type="datetime-local"
            value={oneOff.startsAt}
            onChange={(startsAt) => setOneOff({ ...oneOff, startsAt })}
            error={oneOffErrors.starts_at}
          />
          <NumberField
            id="one_off_duration"
            label="مدة الحصة (دقيقة)"
            value={oneOff.duration}
            onChange={(duration) => setOneOff({ ...oneOff, duration })}
            error={oneOffErrors.duration_minutes}
          />
          <NumberField
            id="one_off_seats"
            label="عدد المقاعد"
            value={oneOff.seats}
            onChange={(seats) => setOneOff({ ...oneOff, seats })}
            error={oneOffErrors.seats_total}
            hint="مقعد واحد يعني حصة فردية."
          />
        </div>

        {/*
          ⚠️ SHOWN ONLY FOR A GROUP LESSON, AND REQUIRED THERE. One seat is a
          private hour whose one-seat group cannot exist until somebody books
          it; more than one is a class, and a class belongs to a group from the
          moment it is created — otherwise the teacher's first group hides it
          from every student, and the «حصص محجوبة» panel refuses to file it once
          it has been taught.
        */}
        {Number(oneOff.seats) > 1 && (
          <div className="mt-4">
            {cohorts.length === 0 ? (
              <Alert tone="warning" title="لا مجموعة في هذا الكورس بعد">
                حصة المجموعة تنتمي إلى مجموعة منذ إنشائها.{" "}
                {courseUuid !== "" && (
                  <Link
                    href={`/manage/courses/${courseUuid}/cohorts`}
                    className="rounded underline focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary"
                  >
                    أنشئ مجموعة لهذا الكورس
                  </Link>
                )}
              </Alert>
            ) : (
              <SelectField
                id="one_off_cohort"
                label="المجموعة"
                value={oneOff.cohortUuid}
                onChange={(cohortUuid) => setOneOff({ ...oneOff, cohortUuid })}
                placeholder="اختر مجموعة"
                options={cohorts.map((cohort) => ({ value: cohort.uuid, label: cohort.name }))}
                error={oneOffErrors.cohort_uuid}
                required
              />
            )}
            <p className="mt-3 text-xs text-ink-muted">{SHORT_NOTICE_HINT}</p>
          </div>
        )}

        <div className="mt-4">
          <Button onClick={createOne} loading={creating}>
            إنشاء الحصة
          </Button>
        </div>

        {createdAt !== "" && (
          <div className="mt-4">
            <Alert tone="success" title="تمّ إنشاء الحصة">
              موعدها {formatSessionTime(createdAt, zone)}، وتظهر الآن في «القادمة» أسفله.
            </Alert>
          </div>
        )}

        {oneOffError !== "" && (
          <div className="mt-4">
            <Alert tone="danger" title="تعذّر الإنشاء">
              {oneOffError}
            </Alert>
          </div>
        )}
      </Card>
      </>
      )}

      {/*
        The filters sit ABOVE the list and below the two forms, which is where the
        teacher's eye lands after scrolling past them.

        The shortcuts are BUTTONS and the rest are fields: three mutually
        exclusive ranges switched several times an hour are a segmented control,
        and a dropdown makes each switch two taps. They write into the same state
        the fields below do, so the dates always show what is actually being
        asked for.
      */}
      <Card>
        <div
          className="flex flex-wrap gap-2"
          role="group"
          aria-label="مدى سريع"
        >
          {Object.entries(SHORTCUTS).map(([key, shortcut]) => (
            <Button
              key={key}
              size="sm"
              variant={
                sameRangeAs(filters, shortcut.apply(filters))
                  ? "primary"
                  : "ghost"
              }
              onClick={() => setFilters(shortcut.apply(filters))}
            >
              {shortcut.label}
            </Button>
          ))}

          {/* An escape from every narrowing at once. A teacher who has filtered
              themselves down to nothing should not have to undo four fields to
              find out that is what happened. */}
          <Button size="sm" variant="ghost" onClick={() => setFilters(TODAY)}>
            امسح الفلاتر
          </Button>
        </div>

        <div className="mt-4 grid grid-cols-1 gap-4 md:grid-cols-3">
          <TextField
            id="filter_from"
            label="من تاريخ"
            type="date"
            value={filters.from}
            onChange={(value) => setFilters({ ...filters, from: value })}
          />
          <TextField
            id="filter_to"
            label="إلى تاريخ"
            type="date"
            value={filters.to}
            onChange={(value) => setFilters({ ...filters, to: value })}
          />
          <SelectField
            id="filter_order"
            label="الترتيب"
            value={filters.order}
            onChange={(value) =>
              setFilters({
                ...filters,
                order: value === "desc" ? "desc" : "asc",
              })
            }
            options={[
              { value: "asc", label: "الأقدم أولاً" },
              { value: "desc", label: "الأحدث أولاً" },
            ]}
          />

          {/* ⚠️ ONLY WHEN THERE IS MORE THAN ONE. A workspace with a single
              teacher is the common case, and a picker with one option is a
              control that can only ever mean «yes». */}
          {teachers.length > 1 && (
            <SelectField
              id="filter_teacher"
              label="المدرّس"
              value={filters.teacher}
              onChange={(value) => setFilters({ ...filters, teacher: value })}
              placeholder="كل المدرّسين"
              options={teachers.map((teacher) => ({
                value: teacher.uuid,
                label: teacher.name,
              }))}
            />
          )}

          {/* «المجموعة» — the course is the durable set of students, and this
              product has no other. */}
          <SelectField
            id="filter_course"
            label="المجموعة (الكورس)"
            value={filters.course}
            onChange={(value) => setFilters({ ...filters, course: value })}
            placeholder="كل المجموعات"
            options={courseList.map((course) => ({
              value: course.uuid,
              label: course.title,
            }))}
          />

          <SelectField
            id="filter_status"
            label="الحالة"
            value={filters.status}
            onChange={(value) => setFilters({ ...filters, status: value })}
            placeholder="كل الحالات"
            options={STATUS_OPTIONS}
          />
        </div>
      </Card>

      {loading ? (
        <RowsSkeleton />
      ) : failed ? (
        <ErrorState onRetry={load} />
      ) : sessions.length === 0 ? (
        /*
          ⚠️ THE EMPTY STATE ANSWERS THE FILTER THAT IS SHOWING. «ولّد حصصاً من
          جدول توفّرك» under a course filter tells a teacher with a full week that
          their calendar is empty, which is a different and false statement — and
          sends them to generate sessions they already have.
        */
        <EmptyState title="لا حصص هنا" description={emptyReason(filters)} />
      ) : (
        <div className="grid grid-cols-1 gap-4 md:grid-cols-2">
          {sessions.map((session) => (
            <SessionCard
              key={session.uuid}
              session={session}
              href={`/manage/sessions/${session.uuid}`}
              /*
                ⚠️ THE SLOT WAS ALREADY THERE AND NOTHING WAS PUT IN IT. Starting a
                lesson meant: drawer → «حصصي» → scroll past two full forms →
                find today among an unfiltered list → open the detail page → «دخول
                الغرفة». Five taps and a hunt, for something that begins in a
                minute. The same `room_closed` condition the detail page uses, so
                there is one answer to "is this room still open" and not two.
              */
              action={
                session.room_closed || ROOMLESS.has(session.status) ? undefined : (
                  <Button href={`/sessions/${session.uuid}/room`} size="sm">
                    دخول الغرفة
                  </Button>
                )
              }
            />
          ))}
        </div>
      )}
    </div>
  );
}
