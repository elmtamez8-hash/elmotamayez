import type { Metadata } from "next";
import type { ReactNode } from "react";
import Link from "next/link";
import { notFound, permanentRedirect } from "next/navigation";
import {
  AcademicCapIcon,
  BookIcon,
  ChevronEndIcon,
  ClockIcon,
  OrdersIcon,
  PlayIcon,
  SparkIcon,
  UsersIcon,
} from "@/components/icons";
import { subjectIcon } from "@/components/marketplace/subject-icon";
import { PublicStoreCard } from "@/components/store/PublicStoreCard";
import { CohortList } from "@/components/marketplace/CohortList";
import { CourseCover } from "@/components/marketplace/CourseCover";
import { CourseCurriculum } from "@/components/marketplace/CourseCurriculum";
import { ViewableImage } from "@/components/ui/ImageLightbox";
import {
  CourseOwnedBadge,
  CourseOwnershipProvider,
} from "@/components/marketplace/CourseOwnership";
import { CourseRail } from "@/components/marketplace/CourseRail";
import { CourseTabs } from "@/components/marketplace/CourseTabs";
import { ContactTeacherButton } from "@/components/community/ContactTeacherButton";
import { PrivateSessionRequestForm } from "@/components/courses/PrivateSessionRequestForm";
import { PromoVideoButton } from "@/components/courses/PromoVideoButton";
import { StarRating } from "@/components/marketplace/StarRating";
import { TrustScoreBadge } from "@/components/marketplace/TrustScoreBadge";
import { EmptyState } from "@/components/ui/states/EmptyState";
import { ErrorState } from "@/components/ui/states/ErrorState";
import {
  NotFoundError,
  publicApi,
  type AvailabilityItem,
  type CourseDetail,
} from "@/lib/public-api";
import { counted, courseTypeLabel } from "@/lib/labels";
import { siteUrl } from "@/lib/site";
import { platformName } from "@/lib/platform";
import { JsonLd, absoluteHttpUrl } from "@/components/seo/JsonLd";
import { courseLd } from "@/lib/structured-data";
import { MarkdownText } from "@/components/ui/MarkdownText";
import { htmlToText } from "@/lib/html-text";

type Params = { slug: string };

/**
 * أيقونةٌ من مفرداتِ المشروع — النوعُ مأخوذٌ من المجموعةِ نفسِها لا `ComponentType`.
 *
 * ⚠️ الأيقوناتُ هنا تقبلُ `className` و`title`، و`ComponentType` يقبلُ الأصنافَ
 * أيضاً — فيتّسعُ النوعُ حتى لا يَصِفَ ما يُمرَّرُ فعلاً، ويسقطُ `tsc` عندَ أوّلِ
 * مُسنَدٍ لا يطابقُ التوقيع.
 */
type Glyph = typeof BookIcon;

/*
 * ⚠️ THE ADDRESS IS THE SLUG NOW, AND THE UUID STILL OPENS IT.
 *
 * This said the opposite until 2026-09-06, and it was true when written:
 * `courses.slug` was unique per (workspace_id, slug) — inside one workspace only
 * — so two teachers naming a course «الرياضيات ٣» produced the same slug and a
 * public route with no workspace to read could not tell them apart. The index is
 * platform-wide now, the same key `/teachers/{slug}` has carried since 2026-08.
 *
 * The uuid resolves and 308s to the slug, because every link shared before today
 * is a uuid and serving one page at two addresses splits its ranking between
 * them.
 */
async function loadCourse(key: string): Promise<CourseDetail> {
  try {
    const { data } = await publicApi.course(key);

    return data;
  } catch (error) {
    /*
     * The API answers 404 identically for «no such course», «draft», «teacher
     * not approved» and «workspace withdrew from the marketplace». Preserve that
     * here: a distinct page for any of them confirms the course exists, which is
     * the one thing the identical refusal exists to withhold.
     */
    if (error instanceof NotFoundError) notFound();
    throw error;
  }
}

export async function generateMetadata({
  params,
}: {
  params: Promise<Params>;
}): Promise<Metadata> {
  const { slug } = await params;

  try {
    const course = await loadCourse(slug);
    const title = course.teacher
      ? `${course.title} — ${course.teacher.name}`
      : course.title;
    const description =
      (htmlToText(course.description_html) || null)?.slice(0, 155) ??
      `${course.title}: ${counted(course.lessons_count, {
        one: "درس واحد",
        two: "درسان",
        few: "دروس",
        many: "درساً",
        other: "درس",
      })} على منصّتنا.`;
    // Absolute, for the reason the home page's is: a relative canonical
    // resolves against whichever host the crawler arrived on.
    const url = siteUrl(`/courses/${course.slug ?? course.uuid}`);

    return {
      title,
      description,
      alternates: { canonical: url },
      openGraph: {
        title,
        description,
        url,
        type: "website",
        locale: "ar_QA",
        siteName: await platformName(),
        // The cover when it is an absolute URL, the section's banner otherwise:
        // a share card with no image is a grey strip in every chat app.
        images: [
          {
            url:
              absoluteHttpUrl(course.cover_url) ??
              siteUrl("/marketplace/banner-courses.webp"),
          },
        ],
      },
    };
  } catch {
    return { title: "غير متاح" };
  }
}

/**
 * The teacher's declared hours — or `null`, meaning the question was not
 * answered at all.
 *
 * ⚠️ A SWALLOWED ERROR AND AN EMPTY LIST USED TO READ THE SAME. This returned
 * `[]` from its own `catch`, so a stumbling API drew «لم يعلن المدرّس مواعيد
 * متاحة بعد» — a sentence stating, as a fact about the teacher, something the
 * page never found out. The student then waits for an announcement that was
 * made weeks ago, and no refresh ever suggests itself.
 *
 * A 404 is deliberately NOT that case: it is an ANSWER (the teacher is not
 * publicly listed), no retry can change it, and offering «إعادة المحاولة» over
 * it promises something impossible.
 */
async function loadAvailability(
  course: CourseDetail,
): Promise<AvailabilityItem[] | null> {
  const key = course.teacher?.slug ?? course.teacher?.uuid;

  if (key === undefined) return [];

  try {
    const { data } = await publicApi.teacher(key);

    return data.availability;
  } catch (error) {
    if (error instanceof NotFoundError) return [];

    return null;
  }
}

function hours(seconds: number): string | null {
  const value = Math.round(seconds / 3600);

  if (value <= 0) return null;

  return counted(value, {
    one: "ساعة",
    two: "ساعتان",
    few: "ساعات",
    many: "ساعة",
    other: "ساعة",
  });
}

export default async function CoursePage({
  params,
  searchParams,
}: {
  params: Promise<Params>;
  searchParams?: Promise<{ tab?: string | string[] }>;
}) {
  const { slug } = await params;
  const course = await loadCourse(slug);

  /*
   * 308 to the canonical slug when the visitor arrived on the old uuid URL —
   * the same block `teachers/[slug]` has carried since 2026-08, and for the same
   * reason: serving one course at two addresses splits its ranking between them,
   * so the search engine has to be told which of the two to keep.
   *
   * ⚠️ COMPARED AFTER DECODING. A slug is ASCII today, but the comparison is
   * what decides whether a redirect fires, and an encoded segment that never
   * equals its own decoded form is an infinite redirect to itself.
   */
  if (course.slug && decodeURIComponent(slug) !== course.slug) {
    // The open tab survives the hop: the dashboard links a course by its uuid
    // straight to «حصة خاصة» (journey audit 2026-10-21).
    const tab = (await searchParams)?.tab;
    permanentRedirect(
      `/courses/${course.slug}${typeof tab === "string" ? `?tab=${encodeURIComponent(tab)}` : ""}`,
    );
  }

  /*
   * The teacher's declared hours, read from the endpoint that already publishes
   * them (`PublicFieldAllowlist::AVAILABILITY`, live since 001). A second copy on
   * the course payload would be a second answer to «متى هو متاح؟» that drifts
   * from the one their own page shows the first time either is edited.
   *
   * A failure here costs the request form and nothing else — the curriculum, the
   * groups and the price are all already loaded, and taking the whole page down
   * over a section a signed-out visitor cannot use is the `Promise.all` defect
   * the dashboard already paid for.
   *
   * ⚠️ THE SHELF IS READ BESIDE IT, AND ONLY BECAUSE NEITHER CAN REJECT: the
   * shelf swallows its own failure (the page renders without it) and
   * `loadAvailability` answers every error with `null`/`[]`. Both wait for the
   * redirect above, so a uuid URL no longer reads a shelf it then throws away.
   */
  const [courseStore, availability] = await Promise.all([
    publicApi
      .storeItems({ course: course.uuid })
      .then((page) => page.data)
      .catch(() => []),
    loadAvailability(course),
  ]);

  /*
   * ⚠️ الصفرُ يسقطُ من الشريطِ ولا يُنطَق. `hours()` تُعيدُ `null` عندَ الصفرِ
   * منذُ كُتِبَت، ولنفسِ السبب: «لا طلاب» على كورسٍ جديدٍ إعلانٌ ضدَّ صاحبِه،
   * و«٠ طالباً» — وهو ما كان يُطبَع — أسوأُ منه.
   */
  /*
   * كم درساً يفتحُه المدرّسُ قبلَ الشراء — محسوبٌ من الشجرةِ لا من عمودٍ ثانٍ.
   *
   * الحالتانِ تُعَدّانِ معاً: ما يُفتَحُ الآنَ بلا حساب (`is_open`) وما هو
   * مجّانيٌّ لمن يُنشئُ حساباً (`free_with_account`). الفرقُ بينهما يظهرُ على
   * الصفِّ نفسِه في الشجرة، أمّا هنا فالسؤالُ واحد: «هل أجرّبُ قبلَ أن أدفع؟».
   */
  const previewCount = course.curriculum.reduce(
    (total, section) =>
      total +
      section.chapters.reduce(
        (inSection, chapter) =>
          inSection +
          chapter.items.filter(
            (item) => item.is_open === true || item.free_with_account === true,
          ).length,
        0,
      ),
    0,
  );

  const facts = [
    course.lessons_count > 0 && {
      key: "lessons",
      Icon: BookIcon,
      text: counted(course.lessons_count, {
        one: "درس واحد",
        two: "درسان",
        few: "دروس",
        many: "درساً",
        other: "درس",
      }),
    },
    hours(course.duration_seconds) !== null && {
      key: "hours",
      Icon: ClockIcon,
      text: hours(course.duration_seconds) as string,
    },
    course.enrolled_count > 0 && {
      key: "students",
      Icon: UsersIcon,
      text: counted(course.enrolled_count, {
        one: "طالب واحد",
        two: "طالبان",
        few: "طلاب",
        many: "طالباً",
        other: "طالب",
      }),
    },
    /*
      ⚠️ الرقمُ مشتقٌّ من الشجرةِ نفسِها، ولا عمودَ له في الحمولة.
      المنهجُ محمَّلٌ على هذه الصفحةِ بالفعل، و`previewCount` يعدُّ الصفوفَ التي
      وسمَها الخادمُ مفتوحة — فلا يمكنُ للرقمِ أن يخالفَ ما تحتَه. عدّادٌ يرسلُه
      الخادمُ منفصلاً هو جوابٌ ثانٍ عن سؤالٍ واحد، يختلفُ عن الأوّلِ أوّلَ مرّةٍ
      يتغيّرُ فيها شرطُ الفتحِ في أحدِ الموضعَين.

      والصفرُ يسقطُ كبقيّةِ الشريط: «لا دروس مجّانيّة» إعلانٌ ضدَّ الكورس.
    */
    previewCount > 0 && {
      key: "previews",
      Icon: SparkIcon,
      /*
        ⚠️ «مفتوحة» لا «معاينة»، ولنفسِ سببِ الشارةِ على الصفِّ نفسِه: بعضُ
        هذه الدروسِ لا يفتحُه هذا الموقعُ بضغطةٍ اليومَ ولا بعدَ تسجيلِ الدخول،
        فكلمةُ «معاينة» تَعِدُ بتجربةٍ لا تُسلَّم. والعددُ حقيقةٌ عن الكورسِ
        يقرّرُ بها المشتري، وهي صحيحةٌ كما هي.
      */
      text: counted(previewCount, {
        one: "درس مفتوح مجّاناً",
        two: "درسان مفتوحان مجّاناً",
        few: "دروس مفتوحة مجّاناً",
        many: "درساً مفتوحاً مجّاناً",
        other: "درس مفتوح مجّاناً",
      }),
    },
  ].filter(
    (fact): fact is { key: string; Icon: Glyph; text: string } =>
      typeof fact === "object",
  );

  return (
    /*
      ⛔ THE PROVIDER WRAPS THE WHOLE PAGE BECAUSE TWO PLACES ASK ONE QUESTION —
      the rail and the syllabus — and the badge on the cover is a third. A fetch
      per consumer is the same request three times on a page most readers open
      signed out. See `CourseOwnership` for why a SERVER page needs this at all.
    */
    <CourseOwnershipProvider courseUuid={course.uuid}>
      <div className="mx-auto flex max-w-6xl flex-col gap-8 px-4 py-8 sm:px-6">
        {/* The same canonical `generateMetadata` names. */}
        <JsonLd
          data={courseLd(
            course,
            siteUrl(`/courses/${course.slug ?? course.uuid}`),
            await platformName(),
          )}
        />
        {/*
          الغلافُ شريطٌ عريضٌ لا مربّعٌ جانبيّ: صفحةُ الكورسِ تُفتَحُ لقرار،
          وأوّلُ ما يُرى يجبُ أن يكونَ الكورسَ نفسَه.
        */}
        <div className="flex flex-col">
          <div className="relative aspect-[21/9] w-full overflow-hidden rounded-3xl bg-primary sm:aspect-[21/7]">
            {/* The hero crops the cover to a band; pressed, the whole picture
                opens in the page's viewer. No cover, nothing to enlarge. */}
            {course.cover_url !== null ? (
              <ViewableImage src={course.cover_url} alt={`غلاف ${course.title}`} layout="fill">
                <CourseCover
                  title={course.title}
                  coverUrl={course.cover_url}
                  subject={course.subject}
                  variant="hero"
                />
              </ViewableImage>
            ) : (
              <CourseCover title={course.title} coverUrl={null} subject={course.subject} variant="hero" />
            )}

            <CourseOwnedBadge />
          </div>

          {/*
            ⚠️ الترويسةُ لوحٌ عنّابيٌّ يركبُ حافّةَ الغلاف، لا سطرٌ تحتَه.
            العنوانُ أوّلُ ما يُقرَأُ بعدَ الصورة، فيُعطى وزنَ الصفحةِ كلِّها.
            و`ring-surface` هو ما يفصلُه عن غلافٍ مولَّدٍ لا صورةَ له — بدونِه
            يذوبُ العنّابيُّ في العنّابيّ.

            ⚠️ ولا شاراتٍ فوقَ العنوان: النوعُ والمادّةُ في سطرِ الحقائقِ تحتَه،
            مع بقيّةِ ما يُقرَّرُ به. العنوانُ يحملُ وزنَه بلا لافتةٍ تعلوه.
          */}
          <header className="bg-squares relative isolate z-10 mx-3 -mt-10 flex flex-col gap-5 overflow-hidden rounded-3xl bg-primary p-6 text-white shadow-xl shadow-primary/20 ring-4 ring-surface sm:mx-8 sm:-mt-16 sm:p-10">
            <HeroMark subject={course.subject} />

            <h1 className="max-w-4xl text-balance text-3xl font-extrabold leading-tight text-white sm:text-4xl lg:text-5xl">
              {course.title}
            </h1>

            {/* ⚠️ الحقيقةُ أيقونةٌ وكلمة، والصفرُ يسقطُ ولا يُنطَق — انظر `facts`. */}
            <ul className="flex flex-wrap items-center gap-2 text-sm">
              <li className="rounded-full bg-accent px-3.5 py-1.5 font-extrabold text-accent-foreground shadow-md shadow-primary-ink/20">
                {courseTypeLabel(course.type)}
              </li>
              {course.subject && (
                <li className="rounded-full bg-white/15 px-3.5 py-1.5 font-bold text-white ring-1 ring-white/25">
                  {course.subject.name}
                </li>
              )}
              {facts.map(({ key, Icon, text }) => (
                <li
                  key={key}
                  className="flex items-center gap-1.5 rounded-full bg-white/10 px-3.5 py-1.5 font-semibold text-white ring-1 ring-white/15"
                >
                  <span aria-hidden="true">
                    <Icon />
                  </span>
                  <bdi>{text}</bdi>
                </li>
              ))}
            </ul>

            <StarRating value={course.average_rating} tone="overlay" />
          </header>
        </div>

        <div className="grid gap-8 lg:grid-cols-[minmax(0,1fr)_20rem] lg:items-start">
          <div className="flex min-w-0 flex-col gap-9">

            {/*
              The promo video (018 · US1). Mounted only when there is an approved
              one: the button is ABSENT, never disabled — a disabled control
              promises something and then refuses it, leaving the visitor hunting
              for what she did wrong. The server already collapses «no video» and
              «awaiting review» into null, so this page has one condition to read.

              And no booking call to action underneath it: the entrance below has
              been on this page since 023, and a second one is a duplicate of a
              live door.
            */}
            {/*
              Spec 040 — the course's «حصة تجريبية», the recorded lesson its
              teacher chose for anybody to watch. Present only when the server's
              `trial` says the guest door will serve it (same rule), so the
              button never leads to a 404.
            */}
            {course.trial != null && (
              <Link
                href={`/courses/${course.slug ?? course.uuid}/trial`}
                className="group flex items-center gap-4 rounded-3xl border border-line bg-surface-raised p-4 shadow-sm transition duration-300 ease-out hover:-translate-y-0.5 hover:border-primary/40 hover:shadow-lg hover:shadow-primary/10 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary motion-reduce:transition-none motion-reduce:hover:translate-y-0 sm:p-5"
              >
                <span
                  aria-hidden="true"
                  className="grid h-12 w-12 shrink-0 place-items-center rounded-2xl bg-accent text-accent-foreground transition duration-300 group-hover:scale-110 motion-reduce:group-hover:scale-100"
                >
                  <PlayIcon className="h-6 w-6" />
                </span>
                <span className="min-w-0 flex-1">
                  <span className="block font-extrabold text-ink">شاهد حصة تجريبية مجاناً</span>
                  <span className="block truncate text-sm text-ink-muted">«{course.trial.title}» — بلا حساب وبلا حجز</span>
                </span>
                <ChevronEndIcon className="h-5 w-5 shrink-0 text-primary-ink transition-transform duration-300 group-hover:-translate-x-1 motion-reduce:transition-none" />
              </Link>
            )}

            {course.promo_video_id !== null && (
              <section className="flex flex-col gap-3">
                <PromoVideoButton videoId={course.promo_video_id} courseTitle={course.title} />
              </section>
            )}

            {/*
              ⚠️ ثلاثةُ أقسامٍ صارت شريطاً واحداً، والمنهجُ **بقيَ تحتَه مفتوحاً**.
              الثلاثةُ أجوبةٌ قصيرةٌ عن «ما هو» و«متى» و«وحدي؟» يُقرَأُ منها واحدٌ
              في المرّة؛ والمنهجُ هو ما تُفتَحُ الصفحةُ لأجلِه، ودفنُه خلفَ نقرةٍ
              يجعلُ أطولَ قسمٍ وأهمَّه أقلَّها ظهوراً.

              و`#groups` — الرابطُ الذي تُلصِقُه صفحةُ المدرّسِ بكلِّ بطاقةِ كورس —
              يفتحُ تبويبَ المجموعات، فلا يصيرُ مرساةً إلى لوحٍ مخفيّ.
            */}
            <CourseTabs
              groupCount={course.cohorts.length}
              about={
                !course.description_html ? null : (
                  // Markdown written in the rich editor, rendered by the server.
                  <MarkdownText html={course.description_html} className="max-w-[62ch] text-[0.95rem]" />
                )
              }
              groups={
                course.type === "individual" && course.cohorts.length === 0 ? null : course.cohorts.length > 0 ? (
                  <CohortList
                    courseUuid={course.uuid}
                    cohorts={course.cohorts}
                    isFull={course.is_full}
                  />
                ) : (
                  <EmptyState
                    title="لا مواعيد معلَنة بعد"
                    description="لم يفتح المدرّس مجموعات لهذا الكورس حتى الآن. تابع صفحته لتعرف حين يفتح موعداً."
                  />
                )
              }
              privateSession={
                availability === null ? (
                  /*
                   * ⚠️ NOT `ErrorState`'S DEFAULT COPY. It says «تحقّق من اتصالك»,
                   * and this fetch happened on the SERVER — the visitor's own
                   * connection demonstrably works, they are reading the page it
                   * produced.
                   */
                  <ErrorState
                    title="تعذّر تحميل مواعيد المدرّس"
                    description="حدث خطأ أثناء جلب المواعيد المتاحة. أعد المحاولة بعد قليل."
                  />
                ) : availability.length > 0 ? (
                  <PrivateSessionRequestForm
                    courseUuid={course.uuid}
                    availability={availability}
                    minutes={course.private_session_minutes}
                    leadMinutes={course.private_session_min_lead_minutes}
                    subscriptionAvailable={course.private_subscription_available}
                  />
                ) : (
                  <EmptyState
                    title="لا مواعيد للحصص الخاصة"
                    description="لم يعلن المدرّس مواعيد متاحة بعد. تابع صفحته لتعرف حين يفتح موعداً."
                  />
                )
              }
            />

            <section className="flex flex-col gap-4">
              <SectionHeading Icon={BookIcon}>المنهج</SectionHeading>

              {course.curriculum.length > 0 ? (
                <CourseCurriculum
                  sections={course.curriculum}
                  courseSlug={course.slug ?? undefined}
                />
              ) : (
                <EmptyState
                  title="لم تُنشر دروس بعد"
                  description="سيظهر محتوى الكورس هنا فور نشر المدرّس أوّل درس."
                />
              )}
            </section>

            {/* The books and notes sold with this course, when any are listed. */}
            {courseStore.length > 0 && (
              <section className="flex flex-col gap-4">
                <SectionHeading Icon={OrdersIcon}>كتب ومذكّرات هذا الكورس</SectionHeading>
                <div className="grid gap-6 sm:grid-cols-2">
                  {courseStore.slice(0, 4).map((item) => (
                    <PublicStoreCard key={item.uuid} item={item} />
                  ))}
                </div>
                <Link
                  href={`/store?course=${encodeURIComponent(course.uuid)}`}
                  className="group inline-flex w-fit items-center gap-1.5 rounded-full bg-primary-soft px-4 py-2 text-sm font-extrabold text-primary-ink transition hover:bg-primary hover:text-white focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary motion-reduce:transition-none"
                >
                  كل منتجات الكورس في المتجر
                  <ChevronEndIcon className="h-4 w-4 transition-transform duration-300 ease-out group-hover:-translate-x-1 motion-reduce:transition-none" />
                </Link>
              </section>
            )}
          </div>

          {/* ⚠️ لاصقٌ على الشاشاتِ الواسعةِ وحدَها. عمودٌ لاصقٌ على الهاتفِ يأكلُ
              نصفَ الشاشة، فيهبطُ هنا إلى مكانِه في التدفّقِ ويُمرَّرُ كأيِّ قسم. */}
          <div className="lg:sticky lg:top-24">
            <CourseRail
              courseUuid={course.uuid}
              isFull={course.is_full}
              freeEnrollment={course.free_enrollment}
              enrolmentOpen={course.enrolment_open}
              privateSubscriptionAvailable={course.private_subscription_available}
              // Each group's `is_joinable` is the server's verdict per row; this
              // asks whether any row carries it, and restates no rule.
              joinableGroup={course.cohorts.some((cohort) => cohort.is_joinable)}
              teacher={course.teacher}
              startingPrice={course.starting_price ?? null}
            />
            {/* «تواصل مع المدرّس» (2026-09-28) — a question before paying, or
                after. The message goes to the teacher's whole team. */}
            {course.contact !== null && course.contact !== undefined && (
              <div className="mt-4">
                <ContactTeacherButton
                  workspaceUuid={course.contact.workspace_uuid}
                  course={course.contact.course}
                  contactName={course.contact.name}
                />
              </div>
            )}
          </div>
        </div>
      </div>
    </CourseOwnershipProvider>
  );
}

/**
 * عنوانُ قسمٍ بأيقونتِه.
 *
 * ⚠️ الأيقونةُ `aria-hidden` دائماً: الكلمةُ إلى جانبِها تقولُ ما تقولُه، وإعلانُها
 * مرّتَينِ ضجيجٌ على قارئِ الشاشة — قاعدةُ ملفِّ الأيقوناتِ نفسِها.
 */
function SectionHeading({ Icon, children }: { Icon: Glyph; children: ReactNode }) {
  return (
    <h2 className="flex items-center gap-3 text-2xl font-extrabold text-ink">
      <span
        className="grid h-10 w-10 shrink-0 place-items-center rounded-xl bg-primary-soft text-primary-ink"
        aria-hidden="true"
      >
        <Icon className="h-5 w-5" />
      </span>
      {children}
    </h2>
  );
}

/**
 * علامةُ المادّةِ باهتةً كبيرةً في ركنِ الترويسة — زخرفةٌ لا معلومة.
 *
 * ⚠️ `subjectIcon()` لا خريطةٌ ثانية (القاعدةُ في `CourseCover`)، و`aria-hidden`
 * لأنّ المادّةَ مكتوبةٌ نصّاً في سطرِ الحقائقِ على بُعدِ سطرَين.
 */
function HeroMark({ subject }: { subject: CourseDetail["subject"] }) {
  const Mark = subject ? subjectIcon(subject) : AcademicCapIcon;

  return (
    <span
      aria-hidden="true"
      className="pointer-events-none absolute -bottom-8 -end-6 -z-10 text-white opacity-10"
    >
      <Mark className="h-44 w-44 sm:h-56 sm:w-56" />
    </span>
  );
}
