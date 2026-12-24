"use client";

import { Suspense, useCallback, useEffect, useRef, useState } from "react";
import { useSearchParams } from "next/navigation";
import Link from "next/link";

import { TransferDestination } from "@/components/billing/TransferDestination";
import { Alert } from "@/components/ui/Alert";
import { Button } from "@/components/ui/Button";
import { Card } from "@/components/ui/Card";
import { PageHeader } from "@/components/ui/PageHeader";
import { SectionHeading } from "@/components/ui/SectionHeading";
import { CoursesIcon, CreditsIcon, TagIcon, UploadIcon } from "@/components/icons";
import { Field, SelectField } from "@/components/ui/Field";
import { EmptyState } from "@/components/ui/states/EmptyState";
import { ErrorState } from "@/components/ui/states/ErrorState";
import { RowsSkeleton } from "@/components/ui/states/LoadingSkeleton";
import { useAuth } from "@/lib/auth-context";
import { dashboardAudience } from "@/lib/dashboard-audience";
import { userMessage } from "@/lib/errors";
import { family } from "@/lib/notifications";
import type { GuardianRelation } from "@/lib/notifications";
import { formatDate, formatMinorMoney } from "@/lib/labels";
import { SESSION_TYPE_LABELS, planShape, plans as plansApi, type Plan, type Subscription } from "@/lib/plans";
import type { CourseDetail } from "@/lib/public-api";
import {
  chosenCohort,
  sessionTypeFor,
  subscribe,
  type SubscriptionMode,
  type SubscriptionOrder,
} from "@/lib/subscribe";
import { CohortScheduleSlots } from "@/components/courses/CohortScheduleSlots";

/**
 * The one subscription screen (027 · FR-006 · FR-007 · FR-010).
 *
 * ⚠️ IT ASKS FOR NO ENROLMENT AND NO BALANCE, AND THAT IS THE WHOLE POINT.
 * Every purchase screen in the product built its picker out of something the
 * buyer already owned — `/billing/purchase` from the enrolments, `/plans` from
 * the balances — so a student with neither read «ابدأ بالتسجيل في واحد» and was
 * sent to a catalogue that returned them here. A picker built from what the new
 * buyer does not yet have is a circular lock, and it held the product's entire
 * revenue path.
 *
 * ⚠️ AND THE WHOLE STATE IS IN THE ADDRESS. The course page is public and server
 * rendered; it cannot know who is reading it. So the choice travels as
 * `?course=…&cohort=…` (or `&mode=private`), which is also what lets the shell
 * carry a signed-out visitor through sign-in and put them back here with the
 * group they picked still chosen.
 */
function SubscribeScreen() {
  const params = useSearchParams();
  const courseUuid = params.get("course") ?? "";
  const cohortUuid = params.get("cohort");
  const mode: SubscriptionMode = cohortUuid !== null ? "cohort" : "private";
  const wantedPlan = params.get("plan");

  const { user } = useAuth();
  /*
   * ⚠️ **`dashboardAudience`، لا `platform_role === "parent"`.** الترجمةُ من
   * قيمةِ الخادمِ إلى «أيُّ تخطيطٍ يخصُّك» مكتوبةٌ مرّةً واحدةً هناك، ومقارنةٌ
   * حرفيّةٌ هنا تهجئةٌ ثانيةٌ تفترقُ عن الشريطِ الجانبيِّ عندَ أوّلِ تعديل.
   */
  const isGuardian = dashboardAudience(user) === "guardian";

  const [course, setCourse] = useState<CourseDetail | null>(null);
  const [plans, setPlans] = useState<Plan[]>([]);
  /** أبناءُ هذا الوصيِّ الذين له عليهم صلاحيّةُ الدفعِ ولهم حسابٌ فعلاً. */
  const [children, setChildren] = useState<GuardianRelation[]>([]);
  const [studentUuid, setStudentUuid] = useState("");
  const [state, setState] = useState<"loading" | "ready" | "error" | "no-course">("loading");
  const [problem, setProblem] = useState<string | null>(null);

  const [planUuid, setPlanUuid] = useState("");
  const [receipt, setReceipt] = useState<File | null>(null);
  const [method, setMethod] = useState("bank_transfer");
  const [sending, setSending] = useState(false);
  const [placed, setPlaced] = useState<SubscriptionOrder | null>(null);
  /*
   * ⛔ **الطلبُ الذي وُلِدَ ثمّ تعثَّرَ إيصالُه — ولا تُقالُ عنه «لم يُرسل».**
   * الإرسالُ خطوتان بالضرورة: `POST /billing/subscriptions` ثمّ
   * `POST /orders/{uuid}/receipt`، ولا نقطةَ نهايةٍ مُدمَجةٌ ولا يجوزُ أن تكون
   * (انظرِ التعليقَ في `submit`). فحينَ تنجحُ الأولى وتُخفِقُ الثانيةُ كانَ
   * المُلتَقَطُ واحداً فتُقالُ الجملةُ نفسُها — «لم يُرسل الطلب» — عن طلبٍ
   * مكتوبٍ يقعدُ في طابورِ الموظّفِ بلا إيصال.
   *
   * قِيسَ على الإنتاج ٢٠٢٦-٠٩-١٦: `201` ثمّ `422` (الصورةُ فوقَ عشرةِ ميغابايت)
   * ⇐ الطلبُ #٩ موجودٌ `pending` والشاشةُ تقولُ إنّ شيئاً لم يُرسَل.
   *
   * ⚠️ **ووجودُه هنا يمنعُ الطلبَ الثاني**: إعادةُ الإرسالِ ترفعُ الإيصالَ على
   * الطلبِ نفسِه ولا تُنشئُ غيرَه. وبدونِه كلُّ محاولةٍ تُولِّدُ صفّاً جديداً في
   * الطابور — أو تُرفَضُ بجملةِ «لديك طلبٌ قائم» بعدَ أن قِيلَ للقارئِ لتوِّه إنّ
   * طلبَه لم يُرسَل، وهي أسوأُ من الأولى.
   */
  const [awaitingReceipt, setAwaitingReceipt] = useState<SubscriptionOrder | null>(null);
  const problemRef = useRef<HTMLDivElement>(null);

  const load = useCallback(async () => {
    /*
     * ⚠️ NOT AN ERROR, AND IT USED TO SAY ONE (reported 2026-09-24): «تعذّر
     * تحميل البيانات» over «لا كورس في هذا الرابط» told somebody who opened
     * /subscribe from a menu or a bookmark that something had broken, with a
     * retry button that could only fail again. Nothing broke — a subscription
     * starts on a course page, and the page says so and points there.
     */
    if (courseUuid === "") {
      setState("no-course");

      return;
    }

    setState("loading");

    try {
      const [detail, offers] = await Promise.all([
        subscribe.course(courseUuid),
        subscribe.plans(courseUuid, sessionTypeFor(mode), cohortUuid),
      ]);

      setCourse(detail.data);
      setPlans(offers.data);

      /*
       * `?plan=` — the plan the buyer already pressed «اشترِ» on in `/plans`.
       * Preselected only when the server's list for THIS mode and group still
       * contains it: a plan withdrawn or priced out since is simply not chosen,
       * rather than a radio pointing at a row that is not on the screen.
       */
      if (wantedPlan !== null && offers.data.some((plan) => plan.uuid === wantedPlan)) {
        setPlanUuid(wantedPlan);
      } else if (wantedPlan === null && offers.data.length === 1) {
        // One offer is no choice: chosen for the buyer, so the amount to
        // transfer shows at once (journey audit 2026-10-21). Never in place of a
        // `?plan=` that was withdrawn — that buyer pressed a different plan.
        setPlanUuid(offers.data[0].uuid);
      }

      if (isGuardian) {
        /*
         * ⚠️ **المرشِّحانِ كلاهما مطلوبٌ، وكلٌّ منهما يحرسُ رفضاً مختلفاً.**
         * `student_uuid` غائبٌ عن ابنٍ أضافَه الوصيُّ بالاسمِ ولم يفتحْ حساباً
         * بعد — لا حسابَ يُسجَّلُ فيه أصلاً؛ و`payments` هي الصلاحيّةُ عينُها
         * التي يسألُها الخادمُ في `PurchaseBeneficiary`. ومنتقٍ يعرضُ من يرفضُه
         * الخادمُ هو عطبُ «تهجئتَينِ لسؤالٍ واحد» الذي دفعَ ثمنَه
         * `ListLeaderboardScopes`.
         */
        const relations = await family.list().catch(() => ({ data: [] }));

        const payable = relations.data.filter(
          (relation) =>
            relation.status === "active"
            && typeof relation.student_uuid === "string"
            && relation.permissions.some((permission) => permission.key === "payments"),
        );

        setChildren(payable);
        // One child is the answer already — never a picker with one row to press.
        if (payable.length === 1) setStudentUuid(payable[0].student_uuid as string);
      }

      setState("ready");
    } catch (error: unknown) {
      setProblem(userMessage(error));
      setState("error");
    }
  // `cohortUuid` منها: هو ما يقرّرُ أيَّ باقاتٍ يردُّها الخادمُ (٠٣٦ · FR-016)،
  // فبدونِه تبقى القائمةُ قائمةَ المجموعةِ السابقةِ عندَ تبديلِ المجموعةِ في الرابط.
  }, [courseUuid, cohortUuid, mode, isGuardian, wantedPlan]);

  /*
   * The child's live subscriptions, read once a child is named: a guardian paid
   * for a month the child already held, with nothing on screen saying so
   * (parent journey, 2026-10-21). The server takes it as a renewal that starts
   * when the current one ends — this says that BEFORE the money moves.
   */
  const [childHolds, setChildHolds] = useState<Subscription[]>([]);

  useEffect(() => {
    if (!isGuardian || studentUuid === "") return setChildHolds([]);

    let live = true;
    plansApi
      .mine(studentUuid)
      .then((result) => {
        if (live) setChildHolds((result.data ?? []).filter((row) => row.status === "active"));
      })
      .catch(() => {
        if (live) setChildHolds([]);
      });

    return () => {
      live = false;
    };
  }, [isGuardian, studentUuid]);

  useEffect(() => {
    void load();
  }, [load]);

  /*
   * ⚠️ THE REFUSAL IS AT THE TOP OF THE PAGE AND THE BUTTON IS AT THE BOTTOM.
   * Reported from a real purchase (2026-09-06): the request was refused, the
   * Alert below rendered exactly as designed — and the buyer, standing on the
   * send button, saw NOTHING happen. A message nobody can see is a swallowed
   * error wearing markup, and they press send again over the same cause.
   *
   * Scrolled rather than toasted: the sentence has to stay on screen beside the
   * choice it is about (FR-005أ), and a toast that fades takes the reason with
   * it. `role="alert"` on the Alert is what says it to a screen reader.
   */
  useEffect(() => {
    if (problem === null || state !== "ready" || placed !== null) return;

    problemRef.current?.scrollIntoView({ behavior: "smooth", block: "center" });
  }, [problem, state, placed]);

  const submit = async () => {
    if (planUuid === "" || receipt === null) return;
    if (isGuardian && studentUuid === "") return;

    setSending(true);
    setProblem(null);

    try {
      /*
       * ⚠️ THE ORDER FIRST, THEN THE RECEIPT ONTO IT. There is no combined
       * endpoint and there must not be: `POST /orders/{uuid}/receipt` is the one
       * path that records the method, the IP and the user agent together.
       */
      const order =
        awaitingReceipt
        ?? (
          await subscribe.create({
            plan_uuid: planUuid,
            mode,
            ...(cohortUuid === null ? {} : { cohort_uuid: cohortUuid }),
            // الطالبُ يُرسَلُ من الوصيِّ وحدَه؛ ومن يشتري لنفسِه لا يُسمّي أحداً،
            // فالخادمُ يقرأُ صاحبَ الجلسةِ ولا يكتبُ `granted_by` أصلاً.
            ...(isGuardian ? { student_uuid: studentUuid } : {}),
          })
        ).data;

      // يُحفَظُ قبلَ الرفعِ لا بعدَه: إن أخفقَ ما تحتَه فالطلبُ موجودٌ بالفعل،
      // وهذا السطرُ هو ما يجعلُ الشاشةَ تعرفُ ذلك.
      setAwaitingReceipt(order);

      await subscribe.uploadReceipt(order.uuid, receipt, method);

      setAwaitingReceipt(null);
      setPlaced(order);
    } catch (error: unknown) {
      setProblem(userMessage(error));
    } finally {
      setSending(false);
    }
  };

  if (state === "loading") return <RowsSkeleton />;

  if (state === "no-course") {
    return (
      <Card>
        <EmptyState
          title="اختر كورساً أولاً"
          description="الاشتراك يبدأ من صفحة الكورس: افتح الكورس الذي تريده واضغط زرّ الاشتراك."
          action={
            <Button href="/courses" variant="secondary">
              تصفّح الكورسات
            </Button>
          }
        />
      </Card>
    );
  }

  if (state === "error") {
    return <ErrorState description={problem ?? undefined} onRetry={() => void load()} />;
  }

  if (placed !== null) {
    return (
      <div className="space-y-6">
        <Alert tone="success" title="وصل طلبك">
          {/* FR-010, said out loud: nothing is owed to the buyer until an officer
              has seen the transfer. A screen that implied otherwise would have
              them turning up to a class they cannot enter. */}
          {isGuardian ? (
            <>
              سنراجع إيصالك، ويبدأ اشتراك ابنك عند اعتماد الدفعة — لا قبله. يصله إشعار
              بمواعيد {mode === "cohort" ? "مجموعته" : "حصصه الخاصة"} وبالرابط الذي يدخل منه.
            </>
          ) : (
            <>
              سنراجع إيصالك، ويبدأ اشتراكك عند اعتماد الدفعة — لا قبله. سيصلك إشعار
              بمواعيد {mode === "cohort" ? "مجموعتك" : "حصصك الخاصة"} وبالرابط الذي تدخل منه.
            </>
          )}
        </Alert>

        <p className="text-sm text-ink-muted">
          تتابع حالة الطلب من{" "}
          <Link href="/orders" className="font-bold underline">
            صفحة الطلبات
          </Link>
          .
        </p>
      </div>
    );
  }

  const cohort = chosenCohort(course, cohortUuid);
  const teacher = course?.teacher?.name ?? null;
  const chosenPlan = plans.find((plan) => plan.uuid === planUuid) ?? null;

  return (
    <div className="space-y-6">
      <PageHeader
        Icon={CreditsIcon}
        title={mode === "cohort" ? "الاشتراك في مجموعة" : "الاشتراك بحصص خاصة"}
        description="اختَرِ الباقة، وارفعْ إيصال التحويل، وأرسِلْ — خطوة واحدة."
      />

      {problem !== null && (
        /*
         * ⚠️ THE CHOICE IS NOT LOST WITH THE REFUSAL (FR-005أ). Whatever stopped
         * the request — a guardian's consent still outstanding, a group that
         * filled, a plan withdrawn — the address still holds the course and the
         * group, so the screen the reader is looking at IS where they resume. A
         * refusal that bounced them elsewhere would make them start again, which
         * is the complication this feature exists to remove.
         */
        <div ref={problemRef}>
          {awaitingReceipt === null ? (
            <Alert tone="danger" title="لم يُرسل الطلب">
              <p>{problem}</p>
              <p className="mt-2">
                اختيارك محفوظ في هذه الصفحة — عالِجِ السبب أعلاه ثم أرسِلْ من هنا.
              </p>
            </Alert>
          ) : (
            /*
             * ⚠️ **نبرةُ تحذيرٍ لا خطأ، والعنوانُ يقولُ ما وقعَ بالضبط.** الطلبُ
             * أُنشئ — وهذا خبرٌ يجبُ أن يعرفَه صاحبُه قبلَ أن يُقرِّرَ ماذا يفعل —
             * والناقصُ إيصالُه وحدَه. و«لم يُرسل» هنا كذبةٌ تدفعُ إلى طلبٍ ثانٍ.
             */
            <Alert tone="warning" title="طلبك وصل — والإيصال لم يُرفع">
              <p>{problem}</p>
              <p className="mt-2">
                اختر صورة أو ملف PDF أصغر ثم أرسِلْ من هنا — سيُرفَع على الطلب نفسه
                ولن يُنشأ طلب ثانٍ. ويمكنك رفعه لاحقاً من{" "}
                <Link href="/orders" className="font-bold underline">
                  صفحة الطلبات
                </Link>
                .
              </p>
            </Alert>
          )}
        </div>
      )}

      {/*
        ⚠️ **وليُّ الأمرِ يشتري لابنٍ مُسمّى، لا لنفسِه** (بلاغُ ٢٠٢٦-٠٩-٠٨). كانت
        هذه الشاشةُ ترسلُ صاحبَ الجلسةِ طالباً، فوليُّ أمرٍ ضغطَ «اشترك» صارَ هو
        الطالبَ: تسجيلٌ وعضويّةُ مجموعةٍ باسمِه، وابنُه بلا شيء.

        والمنتقي **أوّلَ ما يُقرَأُ على الصفحة**: لمن هذا الاشتراكُ سؤالٌ يسبقُ
        «أيُّ باقة»، ومنتقٍ تحتَ الباقةِ يُملَأُ بعدَ أن يكونَ القارئُ قد اختارَ
        على افتراضٍ آخر. والخادمُ يرفضُ الفارغَ على كلِّ حال — هذا يقولُ السببَ
        قبلَ الرفضِ لا بعدَه.
      */}
      {isGuardian &&
        (children.length === 0 ? (
          <Card>
            <EmptyState
              title="لا يوجد ابن يمكنك الاشتراك له"
              description="الاشتراك يكون باسم طالب له حساب على المنصّة، ولك عليه صلاحيّة «المدفوعات والمستحقّات». أضِف الطالب أو عدّل صلاحيّاتك من صفحة المرتبطين."
              // التسميةُ تسميةُ الشريطِ الجانبيِّ نفسُها — اسمانِ لشاشةٍ واحدةٍ
              // يجعلانِ القارئَ يبحثُ عن بندٍ لا وجودَ له.
              action={
                <Button href="/family" variant="secondary">
                  المرتبطون
                </Button>
              }
            />
          </Card>
        ) : (
          <Card>
            <SelectField
              id="student"
              label="لمن هذا الاشتراك؟"
              value={studentUuid}
              onChange={setStudentUuid}
              placeholder="اختر الطالب…"
              options={children.map((relation) => ({
                // مُرشَّحٌ فوقُ على وجودِ المعرِّف، فالحارسُ هنا للنوعِ لا للحالة.
                value: relation.student_uuid ?? "",
                label: relation.student_name,
              }))}
              hint="الاشتراك والحصص والمجموعة تُكتَب باسم الطالب، والدفع باسمك."
              required
            />
          </Card>
        ))}

      {(() => {
        const held = childHolds.find((row) => row.plan_uuid === planUuid);

        return held === undefined ? null : (
          <Alert tone="warning" title="ابنك مشترك في هذه الباقة بالفعل">
            اشتراكه الحالي ساري حتى {formatDate(held.ends_on)}. إن أرسلت هذا الطلب فهو تجديد يبدأ
            بعد انتهاء الاشتراك الحالي، لا اشتراك إضافي الآن.
          </Alert>
        );
      })()}

      {/* What is being bought, shown back before any money is named (FR-006). */}
      <Card as="section">
        <SectionHeading id="subscribe-summary" Icon={CoursesIcon} title="ما ستشترك فيه" />
        <dl className="mt-3 space-y-2 text-sm">
          <div className="flex gap-2">
            <dt className="text-ink-muted">الكورس:</dt>
            <dd className="font-medium text-ink">{course?.title ?? "—"}</dd>
          </div>
          {teacher !== null && (
            <div className="flex gap-2">
              <dt className="text-ink-muted">المدرّس:</dt>
              <dd className="font-medium text-ink">{teacher}</dd>
            </div>
          )}
          <div className="flex gap-2">
            <dt className="text-ink-muted">الاختيار:</dt>
            <dd className="font-medium text-ink">
              {mode === "private" ? "حصص خاصّة" : (cohort?.name ?? "مجموعة")}
            </dd>
          </div>
          {cohort !== null && cohort.schedule.length > 0 && (
            <div className="flex gap-2">
              <dt className="text-ink-muted">المواعيد:</dt>
              <dd className="font-medium text-ink">
                {/* On the buyer's own clock (owner decision 2026-09-26). */}
                <CohortScheduleSlots labels={cohort.schedule} slots={cohort.schedule_slots} />
              </dd>
            </div>
          )}
        </dl>
      </Card>

      <Card as="section">
        <SectionHeading id="subscribe-plan" Icon={TagIcon} title="اختَرِ الباقة" />

        {plans.length === 0 ? (
          <div className="mt-3">
            <EmptyState
              title="لا باقات متاحة الآن"
              description="لم يفتح المدرّس باقة بهذه المدّة بعد. تابع صفحته لتعرف حين يفتحها."
            />
          </div>
        ) : (
          <ul className="mt-3 space-y-2">
            {plans.map((plan) => (
              <li key={plan.uuid}>
                <label className="flex cursor-pointer items-center justify-between gap-4 rounded-2xl border border-line p-4 has-[:checked]:border-primary">
                  <span className="flex items-center gap-3">
                    <input
                      type="radio"
                      name="plan"
                      value={plan.uuid}
                      checked={planUuid === plan.uuid}
                      onChange={() => setPlanUuid(plan.uuid)}
                      className="size-4 accent-[var(--color-primary)]"
                    />
                    <span>
                      <span className="block text-sm font-medium text-ink">{plan.title}</span>
                      <span className="block text-xs text-ink-muted">
                        {[planShape(plan), SESSION_TYPE_LABELS[plan.session_type]]
                          .filter(Boolean)
                          .join(" · ")}
                      </span>
                    </span>
                  </span>
                  {/* ⚠️ ONE TOTAL, NO BREAKDOWN (FR-009 · FR-034). A split into
                      parts is two numbers that solve for the teacher's settlement
                      rate across two package sizes. */}
                  <span className="text-sm font-semibold text-ink">
                    {plan.price_minor === null
                      ? "—"
                      : formatMinorMoney(plan.price_minor, plan.currency)}
                  </span>
                </label>
              </li>
            ))}
          </ul>
        )}

        {/* Said before the money moves: the server covers a group priced apart
            with its own plan alone (`SubscriptionEligibility::reachesCohort`). */}
        {mode === "cohort" && chosenPlan !== null && chosenPlan.coverage_type !== "cohort" && (
          <p className="mt-3 text-xs text-ink-muted">
            لا تغطّي هذه الباقة حصص أي مجموعة لها باقة خاصة بها، حتى لو كنت عضواً فيها.
          </p>
        )}
      </Card>

      <Card as="section">
        <SectionHeading id="subscribe-receipt-heading" Icon={UploadIcon} title="إيصال التحويل" />
        <p className="mt-1 text-xs text-ink-muted">
          حوِّلْ قيمة الباقة إلى حساب المنصّة، ثم ارفعْ صورة التحويل أو ملف PDF.
        </p>

        {/* ⚠️ الوجهةُ تحتَ الجملةِ التي تطلبُ التحويل، لا في صفحةٍ أخرى: جملةٌ
            تقولُ «حوِّلْ» ولا تقولُ «إلى أين» هي ما أبلغَ عنه المستخدِم. */}
        {/* ⚠️ والمبلغُ معها، من الباقةِ المختارةِ نفسِها: «حوِّلْ قيمةَ الباقة»
            بلا رقمٍ بجوارِ رقمِ الحسابِ سؤالٌ ثانٍ يُجابُ بالرجوعِ إلى القائمة.
            والسطرُ الفرعيُّ «من الجدول» يسقطُ هنا — لا جدولَ في هذه الصفحة. */}
        <div className="mt-3">
          <TransferDestination
            amount={
              chosenPlan === null || chosenPlan.price_minor === null
                ? null
                : { minor: chosenPlan.price_minor, currency: chosenPlan.currency }
            }
            hint={null}
          />
        </div>

        <div className="mt-3 space-y-3">
          {/*
            ⚠️ `SelectField`, NOT `Field` ROUND A BARE `Select`. `Select` is the
            chevron and its lane and nothing else — it takes its whole appearance
            from the caller's `className`, so with none it renders a
            browser-default control: no border, no background, smaller than every
            field beside it, and an option list the browser paints white under
            the page's own light text. Reported on the sibling screen, found here
            by the scan in `src/components/ui/select-styling.test.ts`.
          */}
          <SelectField
            id="subscribe-method"
            label="طريقة الدفع"
            value={method}
            onChange={setMethod}
            options={[
              { value: "bank_transfer", label: "تحويل بنكي" },
              { value: "mobile_wallet", label: "محفظة إلكترونية" },
            ]}
          />

          <Field
            id="subscribe-receipt"
            label="صورة الإيصال"
            hint="صورة أو PDF، حتى 10 ميغابايت."
            required
          >
            <input
              id="subscribe-receipt"
              type="file"
              accept=".jpg,.jpeg,.png,.pdf"
              onChange={(event) => setReceipt(event.target.files?.[0] ?? null)}
              className="block w-full text-sm text-ink file:me-3 file:rounded-lg file:border-0 file:bg-primary file:px-3 file:py-2 file:text-sm file:font-medium file:text-white"
            />
          </Field>
        </div>
      </Card>

      <Button
        type="button"
        onClick={() => void submit()}
        disabled={planUuid === "" || receipt === null || sending || (isGuardian && studentUuid === "")}
        loading={sending}
        loadingLabel="جارٍ الإرسال…"
        fullWidth
      >
        أرسِلِ الطلب
      </Button>

      <p className="text-xs text-ink-muted">
        {isGuardian
          ? "لا يبدأ اشتراك ابنك ولا يُفتح له شيء قبل أن يعتمد الموظّف الدفعة."
          : "لا يبدأ اشتراكك ولا يُفتح لك شيء قبل أن يعتمد الموظّف الدفعة."}
      </p>
    </div>
  );
}

export default function SubscribePage() {
  // `useSearchParams()` needs a boundary, and without one the build fails for
  // the whole route tree rather than for this page.
  return (
    <Suspense fallback={<RowsSkeleton />}>
      <SubscribeScreen />
    </Suspense>
  );
}
