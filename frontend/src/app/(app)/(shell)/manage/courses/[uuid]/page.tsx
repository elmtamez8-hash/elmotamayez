"use client";

import { use, useCallback, useEffect, useState } from "react";
import { api } from "@/lib/api";
import { useAuth } from "@/lib/auth-context";
import { lessonTypeLabel } from "@/lib/labels";
import { P, can } from "@/lib/permissions";
import type { Course } from "@/lib/types";
import Link from "next/link";
import { Alert } from "@/components/ui/Alert";
import { Badge, StatusBadge } from "@/components/ui/Badge";
import { Button } from "@/components/ui/Button";
import { Card } from "@/components/ui/Card";
import { SectionHeading } from "@/components/ui/SectionHeading";
import { CoursesIcon } from "@/components/icons";
import { CourseJoinLink } from "@/components/courses/CourseJoinLink";
import { CoursePublicReach } from "@/components/courses/CoursePublicReach";
import { TransferCourse } from "@/components/courses/TransferCourse";
import { RowsSkeleton } from "@/components/ui/states/LoadingSkeleton";
import { ErrorState } from "@/components/ui/states/ErrorState";
import { EmptyState } from "@/components/ui/states/EmptyState";
import { MarkdownText } from "@/components/ui/MarkdownText";

/**
 * ⚠️ MIRRORS `CourseSectionResource` FIELD FOR FIELD, AND UNTIL NOW IT DID NOT.
 *
 * It declared `id: number` on a section and on a chapter, plus an
 * `is_published: boolean` the server has never sent — three fields that do not
 * exist in the payload. Models here expose `uuid` and never the serial key
 * (`HasUuid`, and the resource says so in a comment of its own), so `section.id`
 * was `undefined` for every row on every course.
 *
 * ⚠️ AND A LOCAL TYPE IS EXACTLY WHY `tsc` COULD NOT SEE IT. A hand-written
 * shape beside the fetch is an ASSERTION about a response, not a reading of one:
 * it type-checks perfectly against itself while describing a payload nobody
 * sends. The only symptom was React's duplicate-key warning in the console —
 * `key={undefined}` on every section — which says nothing about the cause and
 * appears on a screen that otherwise renders correctly.
 */
interface CourseDetail extends Course {
  sections?: Array<{
    uuid: string;
    title: string;
    order: number;
    status: string;
    chapters?: Array<{
      uuid: string;
      title: string;
      order: number;
      status: string;
      lessons?: Array<{
        uuid: string;
        title: string;
        type: string;
        order: number;
        status: string;
        is_preview: boolean;
        is_high_value: boolean;
        duration_seconds: number;
      }>;
    }>;
  }>;
}

export default function CourseDetailPage({
  params,
}: {
  params: Promise<{ uuid: string }>;
}) {
  const { uuid } = use(params);
  const { user } = useAuth();
  const mayPublish = can(user, P.coursesPublish);

  const [course, setCourse] = useState<CourseDetail | null>(null);
  const [loading, setLoading] = useState(true);
  const [failed, setFailed] = useState(false);
  const [moved, setMoved] = useState(false);

  const load = useCallback(() => {
    setLoading(true);
    setFailed(false);

    api
      .get<CourseDetail>(`/courses/${uuid}`)
      .then(setCourse)
      .catch(() => setFailed(true))
      .finally(() => setLoading(false));
  }, [uuid]);

  useEffect(load, [load]);

  if (loading) return <RowsSkeleton count={4} />;
  if (failed || !course) return <ErrorState onRetry={load} />;

  return (
    <div className="space-y-6">
      {/* Here, not in `TransferCourse`: the reload unmounts it and lands on top. */}
      {moved && course.teacher && (
        <Alert tone="success" title={`انتقل الكورس إلى ${course.teacher.name}`}>
          يصل إشعار باسم المدرّس الجديد إلى طلاب الكورس.
        </Alert>
      )}

      {/* A soft tint, not a saturated fill. Saturated blocks are reserved for
          status in this product — the pass/fail banner and the verified
          certificate — and a decorative one competes with them. */}
      <div className="rounded-2xl bg-primary-soft p-8">
        <h2 className="mb-2 text-3xl font-bold text-ink">{course.title}</h2>
        <MarkdownText html={course.description_html} className="mb-4 max-w-2xl" />
        <div className="flex flex-wrap items-center gap-3">
          {/* Whether students can see the course at all. Without it a teacher
              who published every item read the tree as live while the course
              itself was still a draft. */}
          <StatusBadge status={course.status} />
          {/* The publish button lives on the edit page; a new teacher looked for
              it here and found only «مسودّة» (journey audit 2026-10-21). */}
          {course.status === "draft" && mayPublish && (
            <Link
              href={`/manage/courses/${uuid}/edit`}
              className="text-sm font-bold text-primary-ink underline underline-offset-4"
            >
              انشر الكورس
            </Link>
          )}
          {/* No price; «مجاني» only when the teacher ticked it — see the list. */}
          {course.is_free && <Badge tone="success">مجاني</Badge>}
          <span className="text-sm text-ink-muted">
            {course.is_sequential ? "تسلسل إجباري للدروس" : "ترتيب مرن للدروس"}
          </span>
        </div>
      </div>

      {/* Published but unreachable is the state a teacher cannot see from here
          otherwise — the badge above says «منشور» either way. */}
      <CoursePublicReach course={course} />

      {/* The way INTO a free course, and the only one when it is private. The
          server's own answer decides who sees it; a paid course is entered
          through its plan, and a draft by nobody. */}
      {course.can_change_visibility === true && course.is_free && course.status === "published" && (
        <CourseJoinLink courseUuid={course.uuid} />
      )}

      {/*
        Spec 040 — optional, ENCOURAGED (owner decision 2026-10-09): a published
        course without a «حصة تجريبية» says so here, to its teacher only, with
        the way to fix it. It never blocks publishing.
      */}
      {course.can_choose_trial === true && course.status === "published" && course.trial_status == null && (
        <Alert tone="info" title="كورسك بدون حصة تجريبية">
          الطلاب يحجزون أكثر حين يرون شرحك قبل الاشتراك. اختر درس فيديو من الكورس
          واجعله «الحصة التجريبية لهذا الكورس» من محرّر الدرس، فيشاهده أي زائر مجاناً.{" "}
          <Link href={`/manage/courses/${uuid}/content`} className="font-bold text-primary-ink underline underline-offset-4">
            اختر الحصة التجريبية
          </Link>
        </Alert>
      )}

      {/*
        No enrol and no purchase button. This page lives under /manage — it is
        the teacher's view of a course they own, and offering them their own
        course for sale was a student screen copied into an author's one. The
        student path is /enrollments and /learn.
      */}
      <div className="flex flex-wrap gap-3">
        {/* First, and primary: content is what a course is. The other two edit
            its wrapper. */}
        <Button href={`/manage/courses/${uuid}/content`}>محتوى الكورس</Button>

        <Button href={`/manage/courses/${uuid}/edit`} variant="secondary">
          تعديل الكورس
        </Button>

        {/* THIS course's papers — `/exams?course=` filters on the server
            (`ExamController::index`). It opened the whole list, every course
            mixed, under a button that says «of the course». */}
        <Button href={`/manage/exams?course=${uuid}`} variant="secondary">
          اختبارات الكورس
        </Button>

        {/*
          ⚠️ THE ONLY WAY IN. A surface nothing links to is a surface that was not
          delivered — and this one carries the list of sessions Q3 is hiding from
          every student of the course, which is a consequence the teacher did not
          choose and can see nowhere else.
        */}
        <Button href={`/manage/courses/${uuid}/cohorts`} variant="secondary">
          مجموعات الكورس
        </Button>
      </div>

      {/*
        An empty course used to render nothing at all below the header, which
        reads as a page that failed rather than a course with no content yet.

        The copy has been wrong twice. It first sent the teacher to /admin,
        where CourseResource has no RelationManagers and no section could be
        created either; then it admitted the surface did not exist. Now it
        does, so the empty state does what an empty state should: name the
        absence and point at the one control that fixes it.
      */}
      {(!course.sections || course.sections.length === 0) && (
        <EmptyState
          title="لا محتوى منشور في هذا الكورس بعد"
          description="هذه الصفحة تعرض ما يراه طلابك. مسودّاتك — إن وُجدت — تظهر في صفحة المحتوى، ومن هناك تنشرها. وتسجيلات الحصص المباشرة تظهر تلقائياً بعد نشرها."
          action={<Button href={`/manage/courses/${uuid}/content`}>افتح محتوى الكورس</Button>}
        />
      )}

      {course.sections && course.sections.length > 0 && (
        <Card as="section">
          <div className="mb-4">
            <SectionHeading id="course-content" Icon={CoursesIcon} title="محتوى الكورس" />
          </div>
          <div className="space-y-4">
            {course.sections.map((section) => (
              <div key={section.uuid}>
                <h4 className="mb-2 text-sm font-medium text-ink">{section.title}</h4>

                {section.chapters?.map((chapter) => (
                  // ms-*, not ml-*: the indent has to grow from the right in RTL.
                  <div key={chapter.uuid} className="ms-4 space-y-1">
                    <p className="text-xs text-ink-muted">{chapter.title}</p>

                    <ul className="ms-4 space-y-1">
                      {chapter.lessons?.map((lesson) => (
                        <li key={lesson.uuid} className="flex items-center gap-2 text-sm">
                          <span aria-hidden="true" className="text-ink-muted">
                            ·
                          </span>
                          <span
                            className={
                              lesson.is_preview ? "text-primary-ink" : "text-ink-muted"
                            }
                          >
                            {lesson.title}
                          </span>
                          <span className="text-xs text-ink-muted">
                            ({lessonTypeLabel(lesson.type)})
                          </span>
                          {lesson.is_preview && <Badge tone="info">معاينة مجانية</Badge>}
                          {/*
                            ⚠️ IT SAID «الفيديو» AND POINTED AT A VIDEO-ONLY PAGE
                            — FOR EVERY ITEM, WHATEVER ITS TYPE. Opening an
                            article from this list therefore offered to upload a
                            video for it, and the server refused with «هذا النوع
                            من العناصر لا يحمل ملفاً خاصاً به»: a correct answer
                            to a request the screen invented.

                            The authoring surface renders by the item's own type,
                            so it is the only correct destination for a link that
                            does not know which type it is looking at.
                          */}
                          <Link
                            href={`/manage/courses/${course.uuid}/content?lesson=${lesson.uuid}`}
                            className="text-xs text-primary-ink underline"
                          >
                            تحرير
                          </Link>
                        </li>
                      ))}
                    </ul>
                  </div>
                ))}
              </div>
            ))}
          </div>
        </Card>
      )}

      {user?.acts_for_whole_academy === true && course.teacher !== undefined && (
        <TransferCourse
          courseUuid={course.uuid}
          teacher={course.teacher}
          onMoved={() => {
            setMoved(true);
            load();
          }}
        />
      )}
    </div>
  );
}
