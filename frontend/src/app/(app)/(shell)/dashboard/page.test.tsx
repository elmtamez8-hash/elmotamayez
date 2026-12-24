import { fireEvent, render, screen, waitFor, within } from "@testing-library/react";
import { beforeEach, describe, expect, it, onTestFinished, vi } from "vitest";

import DashboardPage from "./page";
import { setStoredViewerTimeZone } from "@/lib/viewer-time-zone";
import { UNKNOWN_MESSAGE } from "@/lib/errors";
import { ApiError } from "@/lib/api";
import { formatDateTime } from "@/lib/labels";

/*
| «لوحة التحكم» — أوّلُ شاشةٍ بعدَ تسجيلِ الدخول، **ولا صلاحيةَ عليها في القائمة**:
| يصلُها الطالبُ ووليُّ الأمرِ والمدرّسُ والمساعد. فكلُّ قراءةٍ فيها يجبُ أن تكون
| قراءةً يملكُها الجميع.
|
| ⚠️ وكانت لا تفعل. الكرتُ الرابعُ ينادي `/courses` — فهرسَ التأليف، و
| `CoursePolicy::viewAny()` يشترطُ `courses.view`، وهي صلاحيةُ مساحةِ عمل: الطالبُ
| عضوٌ في لا مساحة، فسياقُه `null`، ومُعرِّفُ فريقِ spatie `null`، وكلُّ `can()`
| تحتَه false. ٤٠٣ لكلِّ طالبٍ ولكلِّ وليِّ أمرٍ على المنصّة — والقراءاتُ الثلاثُ
| السليمةُ تشاركُه `Promise.all` واحداً، فسقطت اللوحةُ **كلُّها** إلى «تعذّر تحميل
| البيانات» منذُ شُحِنت.
|
| الاختبارُ يقيسُ المسارَ المطلوبَ لا الشاشةَ وحدَها: شاشةٌ خضراءُ على قاعدةٍ
| تُجيبُ كلَّ نداءٍ بنجاحٍ لا تقولُ شيئاً عن أيِّ بابٍ طُرِق.
*/

const get = vi.fn();

// ⚠️ `importActual` مع استبدالِ `api` وحدَه: `lib/errors.ts` يستوردُ `ApiError`
// ويسألُ عنه بـ`instanceof` عندَ **كلِّ** رفض، و`auth-context` يستوردُ أربعَ
// دوالَّ أخرى. مصنعٌ يُصدِّرُ `api` فقط ينفجرُ عندَ أوّلِ نداءٍ مرفوضٍ برسالةٍ
// عن التهيئةِ لا عن الشاشة.
vi.mock("@/lib/api", async (importOriginal) => ({
  ...(await importOriginal<typeof import("@/lib/api")>()),
  api: { get: (path: string) => get(path) },
}));

// `importActual` for everything but `useAuth`: this page branches on
// `isLearner()` to aim the certificates panel at the learner's screen or the
// teacher's, and a wholesale mock would replace the predicate under test with
// nothing.
//
// ⚠️ والحسابُ متغيّرٌ الآن لا ثابت: الصفحةُ صارت مُوجِّهاً، فالدورُ هو المُدخَلُ
// الأوّلُ لكلِّ حالةٍ تحتَه.
let mockUser: Record<string, unknown> = { first_name: "سلمى", platform_role: "student" };

vi.mock("@/lib/auth-context", async () => {
  const actual = await vi.importActual<typeof import("@/lib/auth-context")>("@/lib/auth-context");

  return { ...actual, useAuth: () => ({ user: mockUser }) };
});

beforeEach(() => {
  vi.clearAllMocks();

  /*
  | افتراضٌ محايدٌ لا حالة: كلُّ وصفٍ تحتَه يُنادي `asStudent()` أو `asTeacher()`
  | أو `asGuardian()` في أوّلِ سطرٍ منه، فيُثبِّتُ حسابَه وقاعدتَه معاً.
  |
  | ⚠️ **والرفضُ هو الافتراضُ لا النجاح**: قاعدةٌ تُجيبُ كلَّ مسارٍ بنجاحٍ تُخرِجُ
  | شاشةً خضراءَ لا تقولُ شيئاً عن أيِّ بابٍ طُرِق — وهو العطلُ المشحونُ الذي
  | شُرِحَ في صدرِ هذا الملفّ.
  */
  mockUser = { first_name: "سلمى", platform_role: "student", permissions: [] };
  get.mockImplementation(() => Promise.reject(new Error("403")));
});

/*
|------------------------------------------------------------------------------
| ٠٢٩ · US1 — الطالب
|------------------------------------------------------------------------------
|
| ⚠️ قائمةُ النداءاتِ هي المقياس. شاشةٌ خضراءُ على قاعدةٍ تُجيبُ كلَّ مسارٍ
| بنجاحٍ لا تقولُ شيئاً عن أيِّ بابٍ طُرِق — وهو العطلُ المشحونُ هنا بعينِه.
*/

const SESSION = {
  uuid: "s-1",
  title: "المتجهات",
  type: "group",
  type_label: "جماعية",
  status: "scheduled",
  status_label: "مجدولة",
  room_closed: false,
  join_open: false,
  seconds_until_join_open: 3600,
  seconds_until_start: 4500,
  /*
  | ⚠️ **غداً، لا تاريخٌ مكتوبٌ بالحرف.** كان `2026-09-09` حرفيّاً، ورسمُ الأسبوعِ
  | يبني أعمدتَه من `now()` — فتوكيدةُ «عمودٌ واحدٌ فيه حصّة» كانت صحيحةً في اليومِ
  | الذي كُتِبَت فيه وحدَه، وتحمَرُّ من تلقاءِ نفسِها في اليومِ التالي على بناءٍ لم
  | يتغيّرْ فيه شيء. ولا توكيدةَ في هذا الملفِّ تقرأُ التاريخَ نصّاً، فالنسبيّةُ
  | لا تكلّفُ شيئاً.
  */
  starts_at: new Date(Date.now() + 86_400_000).toISOString(),
  ends_at: new Date(Date.now() + 90_000_000).toISOString(),
  duration_minutes: 60,
  timezone: "Asia/Qatar",
  seats: { total: 10, taken: 3, available: 7 },
  // ⚠️ اسمٌ مختومٌ لا علاقةٌ محمَّلة: لا `cohort()` على `ClassSession` ولا يجوزُ
  // أن تكون، فـ`CohortNames::stamp()` يضعُه بجوارِ الاستعلامِ عبرَ العقد.
  cohort_name: "السبت 4م",
  my_booking: null,
  course: { uuid: "c-1", title: "الفيزياء" },
  teacher_name: "أ. منى",
  recording: null,
};

function balanceRow(over: Record<string, unknown> = {}) {
  const row = {
    uuid: "bal-1",
    course: { uuid: "c-1", title: "الفيزياء", teacher_name: "أ. منى" },
    purchased_credits: 10,
    consumed_credits: 4,
    remaining_credits: 6,
    held_credits: 0,
    credit_limit_credits: 0,
    is_withheld: false,
    credits_needed: 0,
    ...over,
  };

  /*
   | ٠٣٥ — المتاحُ يتبعُ المملوكَ ما لم تُسمِّه الحالةُ بنفسِها.
   |
   | ⚠️ وهذا ليس راحةً في الكتابة: بطاقاتُ لوحةِ التحكّمِ تقرأُ `available_credits`
   | الآن، وتجهيزةٌ لا تحملُ المفتاحَ تجعلُ كلَّ توكيدٍ على رقمٍ هنا يقيسُ
   | `undefined` — وهو بالضبط شكلُ العطبِ الذي كلّفَ عرضَ الفتحِ تهجئتَه: نصفانِ
   | صحيحانِ ولا شيءَ يقيسُ اللُّحمة.
  */
  return {
    available_credits: row.remaining_credits,
    by_type: { individual: row.remaining_credits, group: row.remaining_credits },
    ...row,
  };
}

const BOOKS_SHELF = {
  audience: "student",
  state: "ready",
  schools: [
    {
      uuid: "sch-1",
      name: "الفرقان",
      links: [
        {
          uuid: "l-1",
          title: "مراجعات الحادي عشر علمي",
          scope: "year",
          url: "https://example.com/sci",
          school_year_name: "الحادي عشر",
          track_name: "علمي",
        },
      ],
      books: [],
    },
  ],
  general_links: [],
};

function studentAnswer(overrides: Record<string, unknown> = {}) {
  return (path: string) => {
    if (path in overrides) return overrides[path] as Promise<unknown>;

    if (path === "/enrollments?status=active") {
      /*
      | خمسةَ عشرَ صفّاً ومجموعٌ أكبرُ منها: الفرقُ بينَ `meta.total` و`data.length`
      | — وهو نفسُه السقفُ الذي يرسمُه `ProgressChartCard` عيّنةً لا جرداً.
      |
      | والصفوفُ **تسجيلاتٌ حقيقيّةٌ لا كائناتٌ فارغة**: الرسمُ يقرأُ العنوانَ
      | والنسبة، وتركيبةٌ من `{}` كانت تُخضِّرُ عدَّ الصفوفِ فوقَ رسمٍ لا يستطيعُ
      | أن يُرسَم.
      */
      return Promise.resolve({
        data: [
          { uuid: "e-1", course_uuid: "c-1", course_title: "الفيزياء", progress_pct: 62 },
          { uuid: "e-2", course_title: "الكيمياء", progress_pct: 5 },
          { uuid: "e-3", course_title: "الأحياء", progress_pct: 30 },
          ...Array.from({ length: 12 }, (_, index) => ({
            uuid: `e-${index + 4}`,
            course_title: `كورس ${index + 4}`,
            progress_pct: 80,
          })),
        ],
        meta: { total: 37 },
      });
    }
    if (path === "/enrollments?status=completed&per_page=1") {
      return Promise.resolve({ data: [], meta: { total: 4 } });
    }
    // «Is this a new student?» — every status. A student with courses is not.
    if (path === "/enrollments?per_page=1") {
      return Promise.resolve({ data: [], meta: { total: 41 } });
    }
    if (path.startsWith("/certificates")) {
      return Promise.resolve({ data: [], meta: { total: 2 } });
    }
    // Spec 041 — the shelf. Asked only by a student whose country requires a
    // school; the default student here has no profile, so the card is absent and
    // the error and «غير ممنوح» counts below are untouched by it.
    if (path === "/books") {
      return Promise.resolve({ data: BOOKS_SHELF });
    }
    if (path.startsWith("/schedule")) {
      return Promise.resolve({ data: [{ uuid: "b-1", status: "booked", session: SESSION }] });
    }
    if (path.startsWith("/billing/balance")) {
      return Promise.resolve({ data: [balanceRow()] });
    }
    if (path.startsWith("/notifications")) {
      return Promise.resolve({
        data: [
          {
            uuid: "n-1",
            type: "order_approved",
            type_label: "طلب معتمد",
            category: null,
            title: "تمّ اعتماد طلبك",
            body: "",
            action_url: null,
            subject: null,
            workspace: null,
            read_at: null,
            created_at: "2026-09-06T10:00:00+03:00",
          },
        ],
      });
    }
    if (path.startsWith("/orders")) {
      return Promise.resolve({
        data: [
          {
            uuid: "o-1",
            amount_minor: 5000,
            currency: "QAR",
            provider: "manual",
            status: "pending",
            rejection_reason: null,
            approved_at: null,
            kind: "credits",
            course_title: null,
            has_receipt: false,
            is_mine: true,
            receipt_url: null,
            review_sla_hours: 24,
            subscription: null,
            created_at: "2026-09-05T10:00:00+03:00",
          },
        ],
      });
    }

    return Promise.reject(new Error("403"));
  };
}

function asStudent(overrides: Record<string, unknown> = {}) {
  // The cards mount only after «is this a new student?» resolves, so a rejection
  // made here waits a tick for its reader — mark it handled; the card still sees it.
  for (const answer of Object.values(overrides)) void (answer as Promise<unknown>).catch?.(() => undefined);
  mockUser = { first_name: "سلمى", platform_role: "student", permissions: [] };
  get.mockImplementation(studentAnswer(overrides));
}

describe("DashboardPage · الطالب الجديد", () => {
  const nothingYet = {
    "/enrollments?per_page=1": Promise.resolve({ data: [], meta: { total: 0 } }),
    "/orders": Promise.resolve({ data: [], meta: { total: 0 } }),
  };

  it("greets a new student and shows three steps instead of empty cards", async () => {
    asStudent(nothingYet);

    render(<DashboardPage />);

    expect(await screen.findByText("ابدأ من هنا")).toBeDefined();
    expect(screen.getByText(/أهلاً بك، سلمى/)).toBeDefined();
    expect(screen.queryByText(/أهلاً بعودتك/)).toBeNull();
    expect(screen.queryByText("حصصك القادمة")).toBeNull();
    expect(screen.getByRole("link", { name: "تصفّح المدرّسين" }).getAttribute("href")).toBe("/teachers");
    expect(screen.getByRole("link", { name: "الكورسات" }).getAttribute("href")).toBe("/courses");
  });

  it("treats a student with an order waiting as started, not new", async () => {
    asStudent({ "/enrollments?per_page=1": Promise.resolve({ data: [], meta: { total: 0 } }) });
    get.mockImplementation((path: string) =>
      path === "/orders"
        ? Promise.resolve({ data: [], meta: { total: 1 } })
        : studentAnswer({ "/enrollments?per_page=1": Promise.resolve({ data: [], meta: { total: 0 } }) })(path),
    );

    render(<DashboardPage />);

    expect(await screen.findByText("حصصك القادمة")).toBeDefined();
    expect(screen.queryByText("ابدأ من هنا")).toBeNull();
  });

  it("puts an order under review at the top, and sends a paying student to book on the course", async () => {
    asStudent();
    const base = get.getMockImplementation()!;
    get.mockImplementation((path: string) => {
      if (path === "/orders") {
        return Promise.resolve({
          data: [{ uuid: "o-9", status: "under_review", course_title: "أساسيّات التفاضل" }],
          meta: { total: 1 },
        });
      }
      if (path === "/class-sessions/schedule" || path.startsWith("/schedule")) {
        return Promise.resolve({ data: [] });
      }

      return base(path);
    });

    render(<DashboardPage />);

    expect(await screen.findByText("طلبك قيد المراجعة")).toBeDefined();
    expect(screen.getByText(/«أساسيّات التفاضل»/)).toBeDefined();
    // Nothing booked: a paying student is sent to the course page — no tab forced.
    const book = await screen.findByText(/مواعيد مجموعتك وحجز الحصص الخاصة/);
    const links = within(book.parentElement!).getAllByRole("link");
    expect(links[0].getAttribute("href")).toBe("/courses/c-1");
    expect(screen.queryByRole("link", { name: "تصفّح المدرّسين" })).toBeNull();
  });

  it("shows the full dashboard when the question cannot be answered", async () => {
    asStudent({ "/enrollments?per_page=1": Promise.reject(new Error("boom")) });

    render(<DashboardPage />);

    expect(await screen.findByText("حصصك القادمة")).toBeDefined();
    expect(screen.queryByText("ابدأ من هنا")).toBeNull();
  });
});

describe("DashboardPage · كتب الطالب (041)", () => {
  const qatari = () => {
    asStudent();
    mockUser = { ...mockUser, student_profile: { school_required: true } };
  };

  it("shows a Qatari student their books on the full dashboard", async () => {
    qatari();

    render(<DashboardPage />);

    expect(await screen.findByText("كتب صفّك")).toBeDefined();
    expect((await screen.findByRole("link", { name: /مراجعات الحادي عشر علمي/ })).getAttribute("href")).toBe(
      "https://example.com/sci",
    );
  });

  it("shows them to a new student too", async () => {
    qatari();
    get.mockImplementation(
      studentAnswer({
        "/enrollments?per_page=1": Promise.resolve({ data: [], meta: { total: 0 } }),
        "/orders": Promise.resolve({ data: [], meta: { total: 0 } }),
      }),
    );

    render(<DashboardPage />);

    expect(await screen.findByText("ابدأ من هنا")).toBeDefined();
    expect(await screen.findByText("كتب صفّك")).toBeDefined();
  });

  it("neither draws the card nor asks for the shelf outside a required country", async () => {
    asStudent();

    render(<DashboardPage />);

    expect(await screen.findByText("حصصك القادمة")).toBeDefined();
    expect(get.mock.calls.map((call) => call[0])).not.toContain("/books");
    expect(screen.queryByText("كتب صفّك")).toBeNull();
  });
});

describe("DashboardPage · الطالب", () => {
  it("knocks on no door a student is refused", async () => {
    asStudent();

    render(<DashboardPage />);

    expect(await screen.findByText("حصصك القادمة")).toBeDefined();

    // The new-student check (`/enrollments`, `/orders`) answers first; the
    // cards' own reads follow it, so wait for them on a slow runner.
    await waitFor(() =>
      expect(get.mock.calls.map((c) => c[0] as string)).toContain("/enrollments?status=active"),
    );
    const paths: string[] = get.mock.calls.map((c) => c[0] as string);

    /*
    | ⚠️ الفهرسُ المحميُّ **وسوقُ الكورساتِ معاً**. الأوّلُ هو العطلُ المشحون:
    | `courses.view` صلاحيّةُ مساحةِ عملٍ والطالبُ عضوٌ في لا مساحة، فكلُّ
    | `can()` تحتَه false. والثاني كان الترقيعَ — عدٌّ لكتالوجِ المنصّةِ لا يقولُ
    | شيئاً عن دراسةِ هذا الطالبِ نفسِه، وقد حلَّ محلَّه ثلاثةُ أعدادٍ عنه هو.
    */
    expect(paths).not.toContain("/courses");
    expect(paths.some((p) => p.startsWith("/marketplace/courses"))).toBe(false);
    expect(paths).toContain("/enrollments?status=active");
    expect(paths.some((p) => p.startsWith("/schedule"))).toBe(true);
    // The three count-only reads ask for one row; the active read keeps its
    // rows, because `ProgressChartCard` draws them (`FR-018`).
    await waitFor(() =>
      expect(get.mock.calls.map((c) => c[0] as string)).toEqual(
        expect.arrayContaining([
          "/enrollments?per_page=1",
          "/enrollments?status=completed&per_page=1",
          "/certificates?per_page=1",
        ]),
      ),
    );
    expect(paths.filter((p) => p.startsWith("/enrollments?status=active"))).toEqual(["/enrollments?status=active"]);
  });

  it("counts from the total, never from the rows of one page", async () => {
    asStudent();

    render(<DashboardPage />);

    // ٣٧ من `meta.total` فوقَ صفحةٍ من خمسةَ عشرَ صفّاً: الرقمُ الخاطئُ هنا ١٥.
    expect(await screen.findByText("37")).toBeDefined();
    expect(screen.queryByText("15")).toBeNull();
  });

  it("keeps every other card when one source is refused", async () => {
    asStudent({ "/schedule": Promise.reject(new Error("500")) });

    render(<DashboardPage />);

    // البطاقةُ المعطوبةُ تعرضُ عطلَها **داخلَها** — بجملةٍ من `userMessage()`،
    // فلا خطأَ خامٌّ يصلُ القارئَ أبداً.
    expect(await screen.findByText(UNKNOWN_MESSAGE)).toBeDefined();
    expect(screen.getByText("حصصك القادمة")).toBeDefined();
    // …والبقيّةُ معروضة: هذا هو الفرقُ بينَ اليومَ و`Promise.all` الذي أسقطَ
    // اللوحةَ كلَّها من رفضٍ واحد.
    expect(await screen.findByText("تمّ اعتماد طلبك")).toBeDefined();
    expect(screen.getByText("رصيد حصصك")).toBeDefined();
    expect(screen.getByText("آخر الطلبات")).toBeDefined();
  });

  it("adds no single number across two courses", async () => {
    asStudent({
      // ⚠️ «مكتملة» تُبعَدُ عن الرقمِ ٤ عمداً: بطاقةُ الأعدادِ تطبعُه، فتوكيدٌ
      // على غيابِه كان سيسقطُ على رقمٍ لا علاقةَ له بالجمع.
      "/enrollments?status=completed&per_page=1": Promise.resolve({ data: [], meta: { total: 9 } }),
      "/billing/balance": Promise.resolve({
        data: [
          balanceRow({
            uuid: "b-1",
            course: { uuid: "c-1", title: "الرياضيات", teacher_name: "أ. منى" },
            remaining_credits: 10,
          }),
          balanceRow({
            uuid: "b-2",
            course: { uuid: "c-2", title: "الفيزياء", teacher_name: "أ. سالم" },
            remaining_credits: -6,
            is_withheld: true,
            credits_needed: 6,
          }),
        ],
      }),
    });

    render(<DashboardPage />);

    expect(await screen.findByText("الرياضيات")).toBeDefined();

    /*
    | ⚠️ `+10` و`−6` ليست `+4`. الحجبُ لكلِّ كورسٍ على حِدَة، فمجموعٌ واحدٌ يعِدُ
    | بسَعَةٍ في الكورسِ المحجوبِ ويُخفي الكورسَ الذي عليه أن يُدفَع.
    */
    expect(screen.queryByText("4")).toBeNull();
    expect(screen.getByText(/محجوب/)).toBeDefined();

    /*
     | ٠٣٥ — والرقمُ المطبوعُ هو المتاحُ فعلاً، لا مفتاحٌ غائبٌ يُرسَمُ فراغاً.
     |
     | ⚠️ توكيدُ الغيابِ فوقَه يمرُّ وحدَه على بطاقةٍ لا تطبعُ شيئاً إطلاقاً —
     | وهو بالضبط ما يحدثُ حينَ يتغيّرُ مفتاحُ الحمولةِ ولا تتغيّرُ التجهيزة.
     | توكيدٌ موجِبٌ واحدٌ هو الفرقُ بينَ «لا يجمع» و«لا يعرض».
    */
    expect(screen.getByText("10")).toBeDefined();
  });

  it("offers the room only when the server says the door is open", async () => {
    asStudent();

    render(<DashboardPage />);

    // بابٌ يفتحُ بعدَ ساعة: عدٌّ تنازليٌّ، ولا زرّ.
    expect(await screen.findByText("المتجهات")).toBeDefined();
    expect(screen.queryByText("دخول الغرفة")).toBeNull();
  });

  it("offers the room when the server already opened it", async () => {
    asStudent({
      "/schedule": Promise.resolve({
        data: [
          {
            uuid: "b-1",
            status: "booked",
            // ⚠️ جوابُ الخادمِ لا حسابُ المتصفّح، وهذا فرقٌ لا يراهُ إلّا اختبارُ
            // مكوِّن: الخلفيّةُ لا تعرفُ أنّ هذا الزرَّ موجودٌ أصلاً.
            session: {
              ...SESSION,
              join_open: true,
              seconds_until_join_open: 0,
              seconds_until_start: 120,
            },
          },
        ],
      }),
    });

    render(<DashboardPage />);

    expect(await screen.findByText("دخول الغرفة")).toBeDefined();
  });

  it("keeps the room shut once it has been closed, whatever the status says", async () => {
    asStudent({
      "/schedule": Promise.resolve({
        data: [
          {
            uuid: "b-1",
            status: "booked",
            // حصّةٌ ما زالت `live` وغرفتُها مغلقة: مدرّسٌ أنهى البثَّ مبكّراً.
            session: {
              ...SESSION,
              status: "live",
              status_label: "جارية",
              join_open: true,
              room_closed: true,
              seconds_until_join_open: null,
              seconds_until_start: 0,
            },
          },
        ],
      }),
    });

    render(<DashboardPage />);

    expect(await screen.findByText("انتهت")).toBeDefined();
    expect(screen.queryByText("دخول الغرفة")).toBeNull();
  });
});

/*
|------------------------------------------------------------------------------
| ٠٢٩ · US3 — وليُّ الأمر
|------------------------------------------------------------------------------
|
| ⚠️ الحالاتُ هنا تقيسُ **قائمةَ النداءات** كما تقيسُها حالةُ الطالبِ فوقَها،
| وللسببِ نفسِه: قاعدةٌ تُجيبُ كلَّ مسارٍ بنجاحٍ تُخرِجُ شاشةً خضراءَ لا تقولُ
| شيئاً عن أيِّ بابٍ طُرِق — وبابُ وليِّ الأمرِ إذنُ وِلايةٍ لا صلاحيّةُ مساحة.
*/

const ALL_PERMISSIONS = [
  { key: "schedule", label: "المواعيد والحصص" },
  { key: "attendance", label: "الحضور والغياب" },
  { key: "payments", label: "المدفوعات والمستحقّات" },
  { key: "results", label: "النتائج والدرجات" },
  { key: "books", label: "الكتب" },
];

function relation(over: Record<string, unknown> = {}) {
  return {
    uuid: "r-1",
    relation_type: "parent",
    relation_type_label: "وليّ أمر",
    status: "active",
    status_label: "نشط",
    student_name: "كريم",
    student_uuid: "child-1",
    student_has_account: true,
    permissions: ALL_PERMISSIONS,
    revoked_at: null,
    created_at: null,
    ...over,
  };
}

function childSession(studentUuid: string) {
  return {
    uuid: `booking-${studentUuid}`,
    class_session: {
      uuid: `session-${studentUuid}`,
      title: "المتجهات",
      starts_at: "2026-09-08T09:00:00+00:00",
      ends_at: "2026-09-08T10:00:00+00:00",
      status: "scheduled",
      status_label: "مجدولة",
      room_closed: false,
      course: { uuid: "c-1", title: "الفيزياء" },
      teacher_name: "أ. منى",
    },
  };
}

function guardianAnswer(relations: unknown[]) {
  return (path: string) => {
    if (path.startsWith("/family/relations")) return Promise.resolve({ data: relations });

    const student = new URLSearchParams(path.split("?")[1] ?? "").get("student") ?? "";

    if (path.startsWith("/schedule/children")) {
      return Promise.resolve({ data: [childSession(student)] });
    }
    if (path.startsWith("/attendance/children/summary")) {
      return Promise.resolve({
        data: {
          window_days: 30,
          present: 5,
          made_up: 0,
          late: 1,
          absent: 2,
          excused: 2,
          total: 10,
          rate_pct: 80,
        },
      });
    }
    if (path.startsWith("/billing/children/balance")) return Promise.resolve({ data: [] });
    if (path.startsWith("/report-cards")) return Promise.resolve({ data: [] });
    // ٠٤١ · `US6`: رفٌّ فيه كتابٌ واحدٌ لكلِّ ابن.
    if (path.startsWith("/books/child")) {
      return Promise.resolve({
        data: {
          audience: "student",
          state: "ready",
          schools: [{ uuid: "s-1", name: "الفرقان", links: [], books: [{ uuid: `book-${student}`, title: "كتاب الفيزياء", subject_name: null, school_year_name: null, track_name: null, size_bytes: 2048 }] }],
          general_links: [],
        },
      });
    }

    return Promise.reject(new Error("403"));
  };
}

function asGuardian(relations: unknown[]) {
  mockUser = { first_name: "أمّ كريم", platform_role: "parent" };
  get.mockImplementation(guardianAnswer(relations));
}

function calledPaths(): string[] {
  return get.mock.calls.map((c) => c[0] as string);
}

describe("DashboardPage · وليّ الأمر", () => {
  it("asks the guardian's own endpoints and none of the student's", async () => {
    asGuardian([relation()]);

    render(<DashboardPage />);

    expect(await screen.findByText("حصص كريم القادمة")).toBeDefined();

    await waitFor(() => {
      expect(calledPaths().some((p) => p.startsWith("/schedule/children?student=child-1"))).toBe(
        true,
      );
    });

    const paths = calledPaths();
    expect(paths.some((p) => p.startsWith("/attendance/children/summary?student=child-1"))).toBe(
      true,
    );
    expect(paths.some((p) => p.startsWith("/billing/children/balance?student=child-1"))).toBe(true);
    expect(paths.some((p) => p.startsWith("/report-cards?student=child-1"))).toBe(true);
    // ٠٤١ · `US6`: كتبُ الابنِ من بابِ وليِّ الأمر، لا من `/books` القارئ.
    expect(paths.some((p) => p.startsWith("/books/child?student=child-1"))).toBe(true);
    expect(paths).not.toContain("/books");

    /*
    | ⚠️ وهذه هي التوكيدةُ التي تسقطُ لو لم يُوجِّهْ `page.tsx` أصلاً: اللوحةُ
    | القائمةُ تقرأُ `/enrollments` و`/certificates` عن **القارئ** — وهي عن
    | وليِّ أمرٍ ثلاثةُ أصفارٍ عن حسابٍ لا يدرس، تحتَ «أهلاً بعودتك».
    */
    expect(paths.some((p) => p.startsWith("/enrollments"))).toBe(false);
    expect(paths.some((p) => p.startsWith("/schedule/children"))).toBe(true);
  });

  /*
  | ⚠️ `?student=` IS WHERE A GUARDIAN'S NOTIFICATION LANDS (`GuardianActionUrl`),
  | and the child it names must be the one shown. «أحمد» sorts before «كريم», so
  | without the query read this opens on أحمد — the wrong child, silently — which
  | is exactly what the assertion below would catch.
  */
  it("opens on the child a notification named in ?student=", async () => {
    window.history.replaceState({}, "", "/dashboard?student=child-1");

    try {
      asGuardian([
        relation(),
        relation({ uuid: "rel-2", student_name: "أحمد", student_uuid: "child-2" }),
      ]);

      render(<DashboardPage />);

      expect(await screen.findByText("حصص كريم القادمة")).toBeDefined();
      expect(screen.queryByText("حصص أحمد القادمة")).toBeNull();
    } finally {
      window.history.replaceState({}, "", "/");
    }
  });

  it("omits a card whose permission was not granted, and never draws it empty", async () => {
    asGuardian([relation({ permissions: [{ key: "schedule", label: "المواعيد والحصص" }] })]);

    render(<DashboardPage />);

    expect(await screen.findByText("حصص كريم القادمة")).toBeDefined();

    // ⚠️ غائبةٌ لا فارغة: «توزيع حضور كريم» فوقَ فراغٍ جملةٌ عن ابنٍ لا يحضر، وسببُها
    // إذنٌ لم يُمنَحْ لا حصّةٌ لم تُحضَر.
    expect(screen.queryByText("توزيع حضور كريم")).toBeNull();
    expect(screen.queryByText("رصيد حصص كريم")).toBeNull();
    // أربعٌ عمداً منذُ ٠٤١ · `US6`: «الكتب» إذنٌ رابعٌ غيرُ ممنوحٍ هنا.
    expect(screen.getAllByText(/غير ممنوح لك/).length).toBe(4);
    expect(calledPaths().some((p) => p.startsWith("/books/child"))).toBe(false);

    // ولا يُسأَلُ الخادمُ سؤالاً يعرفُ القارئُ أنّه سيُرفَض.
    expect(calledPaths().some((p) => p.startsWith("/attendance/children/summary"))).toBe(false);
  });

  it("keeps a name-only child out of the switcher", async () => {
    asGuardian([
      relation(),
      // ابنٌ بالاسمِ وحدَه: لا `student_uuid`، فلا سؤالَ يُطرَحُ عنه إطلاقاً.
      relation({ uuid: "r-2", student_name: "آلاء", student_uuid: undefined, student_has_account: false }),
      // ورابطٌ ملغًى: `childrenOf()` يُرشِّحُ النشِطَ وحدَه، فصفٌّ له هنا هو
      // ابنٌ كلُّ بطاقاتِه تُجيبُ ٤٠٣.
      relation({ uuid: "r-3", student_name: "بدر", student_uuid: "child-3", status: "revoked" }),
    ]);

    render(<DashboardPage />);

    expect(await screen.findByText("حصص كريم القادمة")).toBeDefined();

    // ابنٌ واحدٌ صالحٌ ⇒ لا مُبدِّلَ أصلاً.
    expect(screen.queryByLabelText("الابن المعروضة بياناته")).toBeNull();
    expect(calledPaths().some((p) => p.includes("child-3"))).toBe(false);
  });

  it("refetches every card of the child that was switched to", async () => {
    asGuardian([
      relation({ uuid: "r-1", student_name: "آدم", student_uuid: "child-1" }),
      relation({ uuid: "r-2", student_name: "بدر", student_uuid: "child-2" }),
    ]);

    render(<DashboardPage />);

    const picker = await screen.findByLabelText("الابن المعروضة بياناته");

    // ⚠️ `fireEvent` لا `userEvent`: الثاني ينتظرُ مؤقّتاتٍ حقيقيّةً بينَ خطواتِه،
    // وهي القاعدةُ التي كتبَها `ConfirmButton` في هذا المستودعِ من قبل.
    fireEvent.change(picker, { target: { value: "child-2" } });

    await waitFor(() => {
      expect(calledPaths().some((p) => p.startsWith("/schedule/children?student=child-2"))).toBe(
        true,
      );
    });

    // **كلُّ** بطاقاتِه، لا الجدولَ وحدَه: بطاقةٌ لا تُعيدُ الجلبَ تعرضُ أرقامَ
    // ابنٍ تحتَ اسمِ أخيه، وهي الحالةُ التي لا يراها أحدٌ لأنّها لا تُخطئ.
    const paths = calledPaths();
    expect(paths.some((p) => p.startsWith("/attendance/children/summary?student=child-2"))).toBe(
      true,
    );
    expect(paths.some((p) => p.startsWith("/billing/children/balance?student=child-2"))).toBe(true);
    expect(paths.some((p) => p.startsWith("/report-cards?student=child-2"))).toBe(true);
  });

  it("offers no way into the room from a child's timetable", async () => {
    asGuardian([relation()]);

    render(<DashboardPage />);

    expect(await screen.findByText("المتجهات")).toBeDefined();

    // ⚠️ وليُّ الأمرِ لا مقعدَ له: الخادمُ يرفضُ دخولَه، فزرٌّ هنا وعدٌ يُجيبُه
    // ٤٠٣. والمَورِدُ الضيِّقُ لا يُرسِلُ `join_open` أصلاً — هذا نصفُه الآخر.
    expect(screen.queryByText("دخول الغرفة")).toBeNull();
    expect(screen.queryByRole("button", { name: /دخول/ })).toBeNull();
  });

  it("sends a guardian with no linked child to the one screen that helps", async () => {
    asGuardian([relation({ student_uuid: undefined, student_has_account: false })]);

    render(<DashboardPage />);

    // لا أربعُ بطاقاتٍ فارغةٍ تصفُ عطلاً — سطرٌ واحدٌ وخطوةٌ واحدة.
    expect(await screen.findByText(/لا يوجد ابن مرتبط بحساب/)).toBeDefined();
    expect(screen.queryByText("حصص كريم القادمة")).toBeNull();
    expect(screen.getByText("إدارة المرتبطين").getAttribute("href")).toBe("/family");
  });
});

/*
|------------------------------------------------------------------------------
| ٠٢٩ · US2 — المدرّس والمساعد
|------------------------------------------------------------------------------
|
| ⚠️ قائمةُ النداءاتِ هي المقياس هنا كما هي فوق، وللسببِ الإضافيِّ الذي يخصُّ
| هذه الشريحةَ وحدَها: **الفرقُ بينَ المدرّسِ ومساعدِه ليس ما يُرسَمُ بل ما
| يُطلَب**. بطاقةٌ محجوبةٌ تُخفي نفسَها **ولا تُنادي** — سؤالٌ يعرفُ القارئُ أنّه
| سيُرفَضُ هو ٤٠٣ في سِجِلِّ الخادمِ مقابلَ لا شيءٍ على الشاشة.
|
| والحالاتُ الثلاثُ التي كانت هنا سقطَت مع `LegacyDashboard.tsx`: كانت تقيسُ
| جسدَ الشاشةِ القديمِ نفسَه — عدَّ الكتالوجِ من `meta.total` وسقوطَه على رفضٍ
| واحد — ولم يبقَ منه شيءٌ يُقاس. وما كانت تحرسُه انتقلَ إلى حالاتِ الطالبِ،
| وهي أوسعُ منها.
*/

function teacherAnswer(path: string) {
  if (path.startsWith("/class-sessions")) {
    // ⚠️ بلا `teacher_name`: تقويمُ المدرّسِ لا يُحمِّلُ `teacherProfile` مسبقاً
    // فالمفتاحُ غائبٌ عن حمولتِه أصلاً — وتركيبةٌ تحملُه تصفُ ردّاً لا يُرسِلُه
    // هذا المسار، وترسمُ اسمَ زميلٍ تحتَ «حصصي» في الاختبارِ وحدَه.
    return Promise.resolve({ data: [{ ...SESSION, teacher_name: undefined }] });
  }
  // The card reads the COUNT endpoint — a page of the queue is never fetched
  // for one number, so this fixture answers the count alone.
  if (path === "/manage/grading/queue/count") {
    return Promise.resolve({ data: { total: 7 } });
  }
  if (path.startsWith("/manage/private-session-requests")) {
    return Promise.resolve({ data: [], meta: { total: 3 } });
  }
  if (path.startsWith("/manage/billing/students")) {
    return Promise.resolve({
      data: [
        // ⚠️ صفّانِ لشخصٍ واحدٍ محجوبٍ في مادّتَين: الحجبُ لكلِّ كورسٍ وحدَه،
        // فعدُّ الصفوفِ يُبلِّغُ المدرّسَ عن ضعفِ من عندَه.
        { student_uuid: "st-1", course_uuid: "c-1", is_withheld: true },
        { student_uuid: "st-1", course_uuid: "c-2", is_withheld: true },
        { student_uuid: "st-2", course_uuid: "c-1", is_withheld: false },
      ],
      // The list is paginated: the page above is one of several, and the count
      // over EVERY page is the server's. Deliberately not what the rows give (1).
      meta: { current_page: 1, last_page: 3, per_page: 50, total: 120, withheld_students: 4 },
    });
  }
  if (path.startsWith("/notifications")) return Promise.resolve({ data: [] });
  if (path.startsWith("/manage/attempts")) {
    return Promise.resolve({
      data: [
        {
          uuid: "a-1",
          status: "pending_grading",
          student: { uuid: "st-1", name: "منى سالم" },
          exam: { uuid: "e-1", title: "اختبار المتجهات" },
          course: { uuid: "c-1", title: "الفيزياء" },
          score: null,
          max_score: null,
          percentage: null,
          passed: null,
          submitted_at: "2026-09-28T10:00:00Z",
        },
        {
          uuid: "a-2",
          status: "graded",
          student: { uuid: "st-2", name: "كريم علي" },
          exam: { uuid: "e-2", title: "اختبار الكيمياء" },
          course: { uuid: "c-2", title: "الكيمياء" },
          score: 8,
          max_score: 10,
          percentage: 80,
          passed: true,
          submitted_at: "2026-09-27T10:00:00Z",
        },
      ],
      meta: { total: 2, current_page: 1, last_page: 1, anonymous: false },
    });
  }
  if (path.startsWith("/courses?") || path === "/courses/options") {
    return Promise.resolve({
      data: [
        { uuid: "c-1", title: "الفيزياء", status: "published" },
        { uuid: "c-2", title: "الكيمياء", status: "draft" },
      ],
      meta: { total: 2 },
    });
  }
  /*
  | ⚠️ بلا غلافِ `data`: `profileApi.teacher()` يقرأُ الملفَّ من جذرِ الردِّ لا من
  | مفتاحٍ بداخلِه — وتركيبةٌ تُغلِّفُه تصفُ ردّاً لا يُرسِلُه هذا المسار، فتمرُّ
  | البطاقةُ في الاختبارِ وترسمُ «—» في المتصفِّح.
  */
  if (path.startsWith("/teacher/profile")) {
    return Promise.resolve({ faqs: [{ question: "س", answer: "ج" }] });
  }

  return Promise.reject(new Error("403"));
}

/*
| ⚠️ **ومساحةُ العملِ في الأساسِ لا في كلِّ حالة، لأنّ كلَّ مدرّسٍ يملكُ واحدة.**
| تجهيزةٌ بلا مساحةٍ تصفُ شخصاً لا وجودَ له في المنتَج، وكانت ستجعلَ حالاتِ
| المساعِدِ تحتَها تمرُّ بسببَينِ لا بالسببِ الذي كُتِبَت له. والاستثناءُ الوحيدُ
| — مالكُ المنصّةِ — يقولُ ذلك صراحةً في حالتِه.
*/
function asTeacher(user: Record<string, unknown>) {
  mockUser = {
    first_name: "محمود",
    platform_role: "teacher",
    workspaces: [{ uuid: "w-1", name: "أكاديميتي" }],
    ...user,
  };
  get.mockImplementation(teacherAnswer);
}

/** مدرّسٌ كامل: يستضيفُ حصصاً ويحملُ الصلاحيّاتِ الثلاث. */
const HOST = {
  teacher_profile_uuid: "t-1",
  permissions: ["sessions.manage", "grading.perform", "billing.balance.view"],
};

describe("DashboardPage · المدرّس", () => {
  it("hides a card the server refuses, even when the loaded permissions still grant it", async () => {
    // صلاحيّةٌ سُحِبَت والصفحةُ مفتوحة: `can()` يقولُ نعم والخادمُ ٤٠٣.
    asTeacher(HOST);
    get.mockImplementation((path: string) =>
      path.startsWith("/manage/grading/queue")
        ? Promise.reject(new ApiError("forbidden", 403, {}))
        : teacherAnswer(path),
    );

    render(<DashboardPage />);

    expect(await screen.findByText("حصصي القادمة")).toBeDefined();
    await waitFor(() => expect(screen.queryByText("بانتظار التصحيح")).toBeNull());
    expect(screen.queryByText("لا تملك صلاحية لهذا الإجراء.")).toBeNull();
  });

  it("asks for its host's own calendar and for the three counts", async () => {
    asTeacher(HOST);

    render(<DashboardPage />);

    expect(await screen.findByText("حصصي القادمة")).toBeDefined();

    await waitFor(() => {
      expect(calledPaths().some((p) => p.startsWith("/class-sessions"))).toBe(true);
    });

    const paths = calledPaths();

    // ⚠️ `includes` لا مساواةً حرفيّة: ترتيبُ `URLSearchParams` يتبعُ ترتيبَ
    // مفاتيحِ الكائن، وتوكيدةٌ على العنوانِ كاملاً تنكسرُ عندَ إعادةِ ترتيبٍ
    // لا يُغيِّرُ شيئاً.
    expect(paths.some((p) => p.includes("teacher=t-1"))).toBe(true);
    expect(paths.some((p) => p.startsWith("/manage/grading/queue"))).toBe(true);
    expect(paths.some((p) => p.startsWith("/manage/private-session-requests"))).toBe(true);
    expect(paths.some((p) => p.startsWith("/manage/billing/students"))).toBe(true);

    /*
    | ⚠️ وهذه هي التوكيدةُ التي تسقطُ لو لم يُوجِّهْ `page.tsx`: اللوحةُ المحذوفةُ
    | كانت تقرأُ `/enrollments` و`/certificates` عن **القارئ** — وهي عن مدرّسٍ
    | صفرانِ عن حسابِه هو كطالبٍ لا يدرس، تحتَ «كورسات جارية ٠».
    */
    expect(paths.some((p) => p.startsWith("/enrollments"))).toBe(false);
    expect(screen.queryByText("كورسات جارية")).toBeNull();
  });

  /*
  | مالكُ المنصّةِ: لا مساحةَ عملٍ ولا ملفَّ تدريس (قِيسَ على الإنتاج ٢٠٢٦-٠٩-١٦
  | — `workspaces = 0` و`last_workspace_id` فارغ)، و`Gate::before` يمرّرُه فوقَ
  | كلِّ صلاحيّةٍ فحمولتُه تحملُها كلَّها.
  |
  | ⚠️ **والتوكيدُ على أنّ البابَ لم يُطرَقْ لا على أنّ الكرتَ غائب.** الكرتُ
  | يغيبُ في كلتا الحالتَين؛ ما كانَ يحدثُ هو طلبٌ يُجابُ ٤٠٣ فيرسمُ «لا تملك
  | صلاحية لهذا الإجراء» على أوّلِ شاشةٍ بعدَ الدخول — عن الصلاحيّةِ الوحيدةِ
  | التي يملكُها بلا نزاع. والجملةُ كاذبةٌ فوقَ رفضٍ صادق.
  */
  it("asks a platform owner with no workspace nothing a workspace answers", async () => {
    asTeacher({ ...HOST, workspaces: [], teacher_profile_uuid: null });

    render(<DashboardPage />);

    expect(await screen.findByText("روابط سريعة")).toBeDefined();

    const paths = calledPaths();

    expect(paths.some((p) => p.startsWith("/manage/billing/students"))).toBe(false);
    expect(paths.some((p) => p.startsWith("/teacher/profile"))).toBe(false);
    expect(screen.queryByText("طلاب محجوبون")).toBeNull();

    // وما لا يحتاجُ مساحةً يبقى مطروقاً — وإلّا قِيسَ صمتٌ لا حراسة.
    expect(paths.some((p) => p.startsWith("/manage/grading/queue"))).toBe(true);
  });

  /*
  | مالكُ المنصّةِ لوحتُه `‎/admin`، وكانَ يهبطُ على لوحةِ مدرّسٍ ليست لوحتَه.
  |
  | ⚠️ **وشقّانِ ضدّان**: يُحوَّلُ من لا مساحةَ عملٍ له، ويبقى مَن له — ومديرُ
  | منصّةٍ يُدرِّسُ أيضاً له صفوفٌ هنا، فشرطُ «يدخُلُ اللوحة» وحدَه كانَ سيسحبُه
  | من شاشتِه.
  */
  it("sends a platform owner with no workspace to the panel that is theirs", async () => {
    const replace = vi.fn();
    vi.stubGlobal("location", { replace, href: "/dashboard" });

    asTeacher({ ...HOST, workspaces: [], teacher_profile_uuid: null, may_access_admin_panel: true });

    render(<DashboardPage />);

    await waitFor(() => expect(replace).toHaveBeenCalledWith("/admin"));

    // ولا يُطرَقُ بابٌ في الطريق: الصفحةُ لا تُصيَّرُ أصلاً.
    expect(calledPaths().some((p) => p.startsWith("/manage/"))).toBe(false);

    vi.unstubAllGlobals();
  });

  it("keeps a platform owner who also teaches on their own classroom", async () => {
    const replace = vi.fn();
    vi.stubGlobal("location", { replace, href: "/dashboard" });

    asTeacher({ ...HOST, may_access_admin_panel: true });

    render(<DashboardPage />);

    expect(await screen.findByText("حصصي القادمة")).toBeDefined();
    expect(replace).not.toHaveBeenCalled();

    vi.unstubAllGlobals();
  });

  it("reads the withheld people from the server's count over every page", async () => {
    asTeacher(HOST);

    render(<DashboardPage />);

    expect(await screen.findByText("طلاب محجوبون")).toBeDefined();

    /*
    | ⚠️ كلُّ رقمٍ داخلَ بطاقتِه، لا في الصفحةِ كلِّها: رسمُ الأسبوعِ يرسمُ عدداً
    | لكلِّ يومٍ فيتكرَّرُ «١» على الشاشة — وتوكيدةٌ عامّةٌ كانت ستُصيبُ عمودَ
    | يومٍ وتمرُّ خضراءَ فوقَ بطاقةٍ تعدُّ خطأً.
    */
    const card = (title: string) => within(screen.getByText(title).closest("section") as HTMLElement);

    // From `meta.withheld_students` (4), never from the page's rows — which would
    // give «١» here and undercount any teacher with more than one page.
    expect(card("طلاب محجوبون").getByText("4")).toBeDefined();
    // One row asked for: the number is the meta's, never the 50-row page's.
    expect(get.mock.calls.map((c) => c[0] as string)).toContain("/manage/billing/students?page=1&per_page=1");
    // والرقمانِ الآخرانِ من `meta.total` لا من طولِ الصفحةِ الفارغة.
    expect(card("بانتظار التصحيح").getByText("7")).toBeDefined();
    expect(card("طلبات الحصص الخاصة").getByText("3")).toBeDefined();
  });

  it("hides every financial card from an assistant, and knocks on no door they lack", async () => {
    /*
    | مساعدٌ بالصلاحيّاتِ الافتراضيّة: يقرأُ الحصصَ ولا يُديرُها، ولا تصحيحَ ولا
    | رصيد. والمصفوفةُ في الخادمِ تُعطيه `sessions.view` وحدَها من هذه الأربع.
    */
    asTeacher({ teacher_profile_uuid: null, permissions: ["sessions.view", "courses.update"] });

    render(<DashboardPage />);

    expect(await screen.findByText("روابط سريعة")).toBeDefined();

    expect(screen.queryByText("طلاب محجوبون")).toBeNull();
    expect(screen.queryByText("بانتظار التصحيح")).toBeNull();
    expect(screen.queryByText("طلبات الحصص الخاصة")).toBeNull();

    // وما يملكُه يبقى: الإشعاراتُ والروابطُ السريعة.
    expect(screen.getByText("آخر الإشعارات")).toBeDefined();

    const paths = calledPaths();
    expect(paths.some((p) => p.startsWith("/manage/billing/students"))).toBe(false);
    expect(paths.some((p) => p.startsWith("/manage/grading/queue"))).toBe(false);
    expect(paths.some((p) => p.startsWith("/manage/private-session-requests"))).toBe(false);
  });

  /*
  | ⚠️ **قارئُ الحصصِ يرى تقويمَ مكانِ العمل، ولا يرى بابَ الإدارة.** كانت
  | البطاقةُ تسألُ `sessions.manage` فتُخفي الجدولَ عن مساعدٍ يُجيزُ له
  | `ClassSessionPolicy::viewAny()` قراءتَه؛ والنصفُ الثاني هو ما يجعلُ التوسيعَ
  | آمناً: «عرض الكل» و«أنشئ حصّة» إلى `‎/manage/sessions` — شاشةٌ محروسةٌ
  | بـ`sessions.manage` — لا يُعرَضانِ له.
  */
  it("shows a sessions reader the workspace calendar without any door into managing it", async () => {
    asTeacher({ teacher_profile_uuid: null, permissions: ["sessions.view"] });
    get.mockImplementation((path: string) =>
      path.startsWith("/class-sessions") ? Promise.resolve({ data: [] }) : teacherAnswer(path),
    );

    render(<DashboardPage />);

    const title = await screen.findByText("حصص مكان العمل القادمة");
    const card = within(title.closest("section") as HTMLElement);

    await waitFor(() => expect(card.getByText("لا حصص قادمة.")).toBeDefined());
    expect(card.queryByText("عرض الكل")).toBeNull();
    expect(card.queryByText("أنشئ حصّة")).toBeNull();

    const week = within(screen.getByText("حصص الأسبوع القادم").closest("section") as HTMLElement);
    expect(week.queryByText("عرض الكل")).toBeNull();
    expect(week.queryByText("أنشئ حصّة")).toBeNull();

    expect(calledPaths().some((p) => p.startsWith("/class-sessions"))).toBe(true);
    expect(calledPaths().some((p) => p.includes("teacher="))).toBe(false);
    expect(document.querySelector('a[href^="/manage/sessions"]')).toBeNull();
  });

  it("keeps the doors into managing sessions for whoever manages them", async () => {
    asTeacher({ teacher_profile_uuid: null, permissions: ["sessions.manage"] });
    get.mockImplementation((path: string) =>
      path.startsWith("/class-sessions") ? Promise.resolve({ data: [] }) : teacherAnswer(path),
    );

    render(<DashboardPage />);

    const title = await screen.findByText("حصص مكان العمل القادمة");
    const card = within(title.closest("section") as HTMLElement);

    expect(await card.findByText("أنشئ حصّة")).toBeDefined();
    expect(card.getByText("عرض الكل").getAttribute("href")).toBe("/manage/sessions");
  });

  it("lists the latest courses with their status, each opening its editor", async () => {
    asTeacher({ teacher_profile_uuid: null, permissions: ["courses.update"] });

    render(<DashboardPage />);

    // بالعنوانِ لا بالنصّ: «الكورسات» اسمُ بندٍ في «روابط سريعة» أيضاً.
    const title = await screen.findByRole("heading", { name: "الكورسات" });
    const card = within(title.closest("section") as HTMLElement);

    expect(await card.findByText("الفيزياء")).toBeDefined();
    expect(card.getByText("منشور")).toBeDefined();
    expect(card.getByText("مسودّة")).toBeDefined();
    expect(card.getByText("الكيمياء").closest("a")?.getAttribute("href")).toBe("/manage/courses/c-2");
    expect(card.getByText("عرض الكل").getAttribute("href")).toBe("/manage/courses");
    expect(calledPaths().some((p) => p.startsWith("/courses?per_page=5"))).toBe(true);
  });

  it("draws no courses card and asks nothing without the editor's permission", async () => {
    asTeacher({ teacher_profile_uuid: null, permissions: ["sessions.view"] });

    render(<DashboardPage />);

    // «آخر الإشعارات» لا «روابط سريعة»: قارئُ الحصصِ وحدَها لا بندَ له في الشريط.
    expect(await screen.findByText("حصص مكان العمل القادمة")).toBeDefined();
    expect(screen.getByText("آخر الإشعارات")).toBeDefined();
    expect(screen.queryByRole("heading", { name: "الكورسات" })).toBeNull();
    expect(calledPaths().some((p) => p.startsWith("/courses"))).toBe(false);
  });

  it("asks no courses of a platform owner with no workspace", async () => {
    // سياقٌ عدمٌ يُسقِطُ `WorkspaceScope`: القراءةُ كانت ستُعيدُ كورساتِ المنصّةِ كلِّها.
    asTeacher({ workspaces: [], teacher_profile_uuid: null, permissions: ["courses.update"] });

    render(<DashboardPage />);

    expect(await screen.findByText("روابط سريعة")).toBeDefined();
    expect(calledPaths().some((p) => p.startsWith("/courses"))).toBe(false);
  });

  /*
  | «آخر المحاولات» — `attempts.view.all`، والصفُّ رابطٌ فقط حيثُ يُفتَحُ بابُه:
  | ورقةٌ بانتظارِ التصحيحِ لقارئٍ يُصحِّح. وتوقيتُ التسليمِ على ساعةِ القارئ.
  */
  it("lists the latest handed-in papers to a reader of every attempt", async () => {
    setStoredViewerTimeZone("Africa/Cairo");
    onTestFinished(() => setStoredViewerTimeZone(null));
    asTeacher({ teacher_profile_uuid: null, permissions: ["attempts.view.all", "grading.perform"] });

    render(<DashboardPage />);

    const title = await screen.findByRole("heading", { name: "آخر المحاولات" });
    const card = within(title.closest("section") as HTMLElement);

    expect(await card.findByText("منى سالم · اختبار المتجهات")).toBeDefined();
    expect(card.getByText("بانتظار التصحيح")).toBeDefined();
    expect(card.getByText("80%")).toBeDefined();
    expect(card.getByText("ناجح")).toBeDefined();
    // ١٠:٠٠ UTC هي ١:٠٠ م في القاهرة (توقيتُ الصيف) — ساعةُ القارئِ لا ساعةُ الجهاز
    // (الاختبارُ يجري على `TZ=UTC`، فالنصّانِ مختلفانِ وتوكيدةُ القاهرةِ تعضّ).
    const cairo = formatDateTime("2026-09-28T10:00:00Z", "Africa/Cairo");
    expect(cairo).not.toBe(formatDateTime("2026-09-28T10:00:00Z", "UTC"));
    expect(card.getByText(cairo, { exact: false })).toBeDefined();

    // ورقةٌ تنتظرُ التصحيحَ تفتحُ لوحتَه؛ والمُصحَّحةُ لا شاشةَ لها بعد.
    expect(card.getByText("منى سالم · اختبار المتجهات").closest("a")?.getAttribute("href")).toBe(
      "/manage/grading/a-1",
    );
    expect(card.getByText("كريم علي · اختبار الكيمياء").closest("a")).toBeNull();
    expect(card.queryByText("عرض الكل")).toBeNull();
    expect(calledPaths().some((p) => p.startsWith("/manage/attempts?per_page=5"))).toBe(true);
  });

  it("links no paper for a reader who does not grade", async () => {
    asTeacher({ teacher_profile_uuid: null, permissions: ["attempts.view.all"] });

    render(<DashboardPage />);

    const title = await screen.findByRole("heading", { name: "آخر المحاولات" });
    const card = within(title.closest("section") as HTMLElement);

    expect(await card.findByText("منى سالم · اختبار المتجهات")).toBeDefined();
    expect(title.closest("section")?.querySelector("a")).toBeNull();
  });

  it("draws no attempts card and asks nothing without attempts.view.all", async () => {
    asTeacher({ teacher_profile_uuid: null, permissions: ["courses.update"] });

    render(<DashboardPage />);

    expect(await screen.findByRole("heading", { name: "الكورسات" })).toBeDefined();
    expect(screen.queryByRole("heading", { name: "آخر المحاولات" })).toBeNull();
    expect(calledPaths().some((p) => p.startsWith("/manage/attempts"))).toBe(false);
  });

  it("hides the attempts card when the server refuses it", async () => {
    asTeacher({ teacher_profile_uuid: null, permissions: ["attempts.view.all", "courses.update"] });
    get.mockImplementation((path: string) =>
      path.startsWith("/manage/attempts")
        ? Promise.reject(new ApiError("forbidden", 403, {}))
        : teacherAnswer(path),
    );

    render(<DashboardPage />);

    // الكورساتُ ترسمُ صفوفَها، فالطلباتُ كلُّها استقرّت حينَها.
    const courses = within(
      (await screen.findByRole("heading", { name: "الكورسات" })).closest("section") as HTMLElement,
    );
    expect(await courses.findByText("الفيزياء")).toBeDefined();

    await waitFor(() => expect(calledPaths().some((p) => p.startsWith("/manage/attempts"))).toBe(true));
    await waitFor(() => expect(screen.queryByRole("heading", { name: "آخر المحاولات" })).toBeNull());
    expect(screen.queryByText("لا تملك صلاحية لهذا الإجراء.")).toBeNull();
  });

  it("drops the teacher filter and says so in the heading when nobody hosts", async () => {
    asTeacher({ teacher_profile_uuid: null, permissions: ["sessions.manage"] });

    render(<DashboardPage />);

    /*
    | ⚠️ العنوانُ والمُرشِّحُ يتحرّكانِ معاً، ولذلك الحالتانِ متجاورتان: قراءةٌ
    | بلا `teacher` تحتَ «حصصي» تعرضُ حصّةَ زميلٍ على أنّها حصّتُه، وقراءةٌ
    | بـ`teacher` تحتَ «حصصُ المساحة» تعرضُ جدولاً فارغاً لمن لا يستضيفُ شيئاً.
    */
    expect(await screen.findByText("حصص مكان العمل القادمة")).toBeDefined();
    expect(screen.queryByText("حصصي القادمة")).toBeNull();

    await waitFor(() => {
      expect(calledPaths().some((p) => p.startsWith("/class-sessions"))).toBe(true);
    });

    expect(calledPaths().some((p) => p.includes("teacher="))).toBe(false);
  });

  it("shows no timetable at all to someone who neither hosts nor manages", async () => {
    // لا عنوانَ ثالثاً مخترَعاً: بطاقةٌ لا مصدرَ لها لا تُعرَضُ أصلاً (`FR-015`).
    asTeacher({ teacher_profile_uuid: null, permissions: ["courses.update"] });

    render(<DashboardPage />);

    expect(await screen.findByText("روابط سريعة")).toBeDefined();

    expect(screen.queryByText("حصصي القادمة")).toBeNull();
    expect(screen.queryByText("حصص مكان العمل القادمة")).toBeNull();
    expect(calledPaths().some((p) => p.startsWith("/class-sessions"))).toBe(false);
  });
});

/*
|------------------------------------------------------------------------------
| ٠٢٩ · US4 — الرسوم
|------------------------------------------------------------------------------
|
| ⚠️ **«الرسمُ يقرأُ أرقامَ الجدولِ فوقَه» توكيدةٌ فارغةٌ إن قِيسَت بالتساوي.**
| ما دامَ الاثنانِ يقتسمانِ ردّاً واحداً فالتساوي صحيحٌ بالبناءِ ويمرُّ فوقَ أيِّ
| تنفيذٍ كان. المقياسُ الذي يعضُّ هو **عددُ النداءات**: مسارٌ واحدٌ نُودِيَ
| **مرّةً واحدة**. وطلبانِ لنفسِ المسارِ بعدَ لحظةٍ من بعضِهما يُجيبانِ إجابتَينِ
| مختلفتَينِ أحياناً — حصّةٌ حُجِزَت بينهما — فيقولُ الجدولُ خمساً ويرسمُ الرسمُ
| ستّاً بلا خطأٍ في أيِّ مكان.
|
| والنصفُ الثاني إتاحةٌ لا اتّساق: كلُّ قيمةٍ مرسومةٍ مقروءةٌ **نصّاً**، فالشريطُ
| والعمودُ `aria-hidden` وما يبقى للقارئِ هو الرقم.
*/

function timesCalled(prefix: string): number {
  return calledPaths().filter((path) => path.startsWith(prefix)).length;
}

describe("DashboardPage · الرسوم", () => {
  it("draws the student's courses from the one read the counter used", async () => {
    asStudent();

    render(<DashboardPage />);

    expect(await screen.findByText("تقدّمك في كورساتك")).toBeDefined();

    // ⚠️ **مرّةً واحدةً**: البطاقتانِ تقرآنِ المسارَ نفسَه في التمريرةِ نفسِها.
    await waitFor(() => expect(timesCalled("/enrollments?status=active")).toBe(1));

    // والأقلُّ إنجازاً أوّلاً: «الكيمياء» عند ٥٪ قبلَ «الأحياء» عند ٣٠٪.
    const bars = screen.getAllByRole("progressbar");
    expect(bars[0]?.getAttribute("aria-label")).toBe("الكيمياء");
    expect(bars[0]?.getAttribute("aria-valuenow")).toBe("5");

    // وكلُّ قيمةٍ مرسومةٍ مقروءةٌ نصّاً بجوارِها.
    expect(screen.getByText("5%")).toBeDefined();
    expect(screen.getByText("30%")).toBeDefined();
  });

  it("draws the teacher's week from the one read the timetable used", async () => {
    asTeacher(HOST);

    render(<DashboardPage />);

    expect(await screen.findByText("حصص الأسبوع القادم")).toBeDefined();

    await waitFor(() => expect(timesCalled("/class-sessions")).toBe(1));

    /*
    | سبعةُ أعمدةٍ دائماً — لا عمودٌ لكلِّ يومٍ فيه حصّة. ويومٌ خالٍ عمودٌ صفريٌّ
    | مكتوبٌ «٠»، لا فجوةٌ يقرؤُها المدرّسُ على أنّها خطأٌ في الرسم.
    */
    const chart = within(
      screen.getByText("حصص الأسبوع القادم").closest("section") as HTMLElement,
    );
    expect(chart.getAllByRole("listitem")).toHaveLength(7);
    expect(chart.getAllByText("–").length).toBe(6);
    expect(chart.getAllByText("1").length).toBe(1);
  });

  it("names each column by DATE as well as weekday, and opens that day on a tap", async () => {
    // The columns are the VIEWER's days (2026-09-25); pinned so the date below is
    // computed on the same clock whatever machine runs this.
    setStoredViewerTimeZone("Asia/Qatar");
    onTestFinished(() => setStoredViewerTimeZone(null));
    asTeacher(HOST);

    render(<DashboardPage />);

    const chart = within(
      (await screen.findByText("حصص الأسبوع القادم")).closest("section") as HTMLElement,
    );

    /*
    | ⚠️ **الاسمُ وحدَه يقعُ مرّتَين.** أسبوعٌ يبدأُ اليومَ يحملُ «السبت» عمودَينِ —
    | سبتَ الغدِ وسبتَ الأسبوعِ القادم — ولا شيءَ في الرسمِ يقولُ أيُّهما أيّ. فاسمُ
    | كلِّ عمودٍ يحملُ تاريخَه.
    */
    const day = chart.getByRole("button", { name: /حصة واحدة/ });

    /*
    | ⚠️ التاريخُ **المحسوبُ من التركيبةِ نفسِها**، لا نمطٌ عامٌّ لرقم. توكيدةٌ من
    | شكلِ `/[٠-٩]/` تمرُّ على رقمِ اليومِ وحدَه وتبقى خضراءَ لو حُذِفَ التاريخُ
    | بالكامل — وهي شكلُ التوكيدةِ الفارغةِ الذي يُسجَّلُ في هذه الشجرةِ مراراً.
    */
    const tomorrow = new Date(Date.now() + 86_400_000).toLocaleDateString("ar", {
      day: "2-digit",
      month: "2-digit",
      timeZone: "Asia/Qatar",
    });

    expect(day.textContent).toContain(tomorrow);

    /*
    | ⚠️ **ضغطةٌ لا مرورُ مؤشِّر.** هاتفٌ لا مؤشِّرَ له، ولوحةٌ لا تُفتَحُ إلّا
    | بـ`hover` غيرُ موجودةٍ على نصفِ الأجهزةِ ولا على لوحةِ المفاتيح.
    */
    fireEvent.click(day);

    expect(chart.getByText("المتجهات")).toBeDefined();

    /*
    | ⚠️ واسمُ المجموعةِ تحتَ العنوان. مدرّسٌ له ثلاثُ مجموعاتٍ في كورسٍ واحدٍ يرى
    | ثلاثةَ عناوينَ متطابقةً في اليومِ الواحد، ولا شيءَ في اللوحةِ يقولُ أيُّها
    | لِمَن — وهو الفرقُ بينَ لوحةٍ تُقرَأُ ولوحةٍ تُفتَحُ ثمّ يُفتَحُ التقويمُ بعدَها.
    */
    expect(chart.getByText("السبت 4م")).toBeDefined();

    // `closest`: العنوانُ صارَ داخلَ الرابطِ لا هو الرابط، وسطرُ المجموعةِ تحتَه.
    expect(chart.getByText("المتجهات").closest("a")?.getAttribute("href")).toBe(
      "/manage/sessions/s-1",
    );

    // والضغطةُ الثانيةُ تُغلِق: لوحةٌ لا مخرجَ لها على هاتفٍ لا تُغلَقُ أبداً.
    fireEvent.click(day);

    expect(chart.queryByText("المتجهات")).toBeNull();
  });

  it("draws seven zero columns AND says why, when the week is empty", async () => {
    mockUser = { first_name: "محمود", platform_role: "teacher", ...HOST };
    get.mockImplementation((path: string) =>
      path.startsWith("/class-sessions")
        ? Promise.resolve({ data: [] })
        : teacherAnswer(path),
    );

    render(<DashboardPage />);

    const chart = within(
      (await screen.findByText("حصص الأسبوع القادم")).closest("section") as HTMLElement,
    );

    /*
    | ⚠️ **الأعمدةُ والجملةُ معاً** (`FR-007` سيناريو ٣). رسمٌ فارغٌ صامتٌ يُقرَأُ
    | على أنّه عطلٌ في الشاشة، وجملةٌ بلا أعمدةٍ تحذفُ شكلَ الأسبوعِ الذي جاءَ
    | المدرّسُ ليراه. ولذلك لا تُستعمَلُ خاصّيّةُ `empty` هنا: هي تحلُّ **محلَّ**
    | المحتوى.
    */
    expect(chart.getAllByRole("listitem")).toHaveLength(7);
    expect(chart.getAllByText("–")).toHaveLength(7);
    expect(chart.getByText(/لا حصص في السبعة أيام القادمة/)).toBeDefined();
    expect(chart.getByText("أنشئ حصّة").getAttribute("href")).toBe("/manage/sessions");
  });

  it("draws the child's attendance from the one read the summary used", async () => {
    asGuardian([relation()]);

    render(<DashboardPage />);

    expect(await screen.findByText("توزيع حضور كريم")).toBeDefined();

    await waitFor(() =>
      expect(timesCalled("/attendance/children/summary?student=child-1")).toBe(1),
    );

    /*
    | الأعدادُ الأربعةُ نصّاً في المفتاح، لا في عرضِ قطعةٍ ملوّنة: الشريطُ كلُّه
    | `aria-hidden`، ولونٌ وحدَه لا يقولُ شيئاً لمن لا يُفرِّقُ الأخضرَ من الأحمر.
    */
    const chart = within(
      screen.getByText("توزيع حضور كريم").closest("section") as HTMLElement,
    );
    expect(chart.getByText("حاضر")).toBeDefined();
    expect(chart.getByText("5")).toBeDefined();
    expect(chart.getByText("متأخّر")).toBeDefined();
    expect(chart.getByText("بعذر")).toBeDefined();
  });
});

/*
| ٠٢٩ · طلبُ ٢٠٢٦-٠٩-٠٧: «قد يكون لديه أكثر من ابن أو وصيّ — تحديد اسمهم
| والتنقّل بينهم وإمكانيّة عمل مقارنة بينهم».
|
| ⚠️ والحالةُ الفارقةُ هي **الخليةُ بلا إذن**: جدولُ مقارنةٍ يكتبُ «٠٪» مكانَ
| «غير ممنوح» يتّهمُ ابناً لم يُسأَلْ عنه أحد.
*/
describe("DashboardPage · مقارنة الأبناء", () => {
  function twoChildren() {
    asGuardian([
      relation({ uuid: "r-1", student_name: "آدم", student_uuid: "child-1" }),
      relation({
        uuid: "r-2",
        student_name: "بدر",
        student_uuid: "child-2",
        // بدرٌ بإذنِ الجدولِ وحدَه: ثلاثُ خلايا من أربعٍ غيرُ ممنوحة.
        permissions: [{ key: "schedule", label: "المواعيد والحصص" }],
      }),
    ]);
  }

  it("names every child and never prints a number where a permission is missing", async () => {
    twoChildren();

    render(<DashboardPage />);

    const table = (await screen.findByText("مقارنة سريعة")).closest("section") as HTMLElement;

    await waitFor(() => {
      expect(within(table).getByText("آدم")).toBeDefined();
    });

    expect(within(table).getByText("بدر")).toBeDefined();

    // ثلاثُ خلايا لبدرٍ وحدَه — والحضورُ لآدمَ رقمٌ حقيقيّ.
    expect(within(table).getAllByText("غير ممنوح").length).toBe(3);
    expect(within(table).getByText("80%")).toBeDefined();
  });

  it("is not drawn for a guardian with one child", async () => {
    asGuardian([relation()]);

    render(<DashboardPage />);

    expect(await screen.findByText("حصص كريم القادمة")).toBeDefined();
    // «مقارنةٌ» بصفٍّ واحدٍ جدولٌ يصفُ نفسَه.
    expect(screen.queryByText("مقارنة سريعة")).toBeNull();
  });

  it("titles each card with the child on screen, never «ابنك»", async () => {
    // ⚠️ ووصيٌّ ليس أباً: «ابنك» خطأٌ في حقِّه حتّى بابنٍ واحد.
    twoChildren();

    render(<DashboardPage />);

    expect(await screen.findByText("حصص آدم القادمة")).toBeDefined();

    fireEvent.change(await screen.findByLabelText("الابن المعروضة بياناته"), {
      target: { value: "child-2" },
    });

    expect(await screen.findByText("حصص بدر القادمة")).toBeDefined();
    expect(screen.queryByText("حصص آدم القادمة")).toBeNull();
  });
});

/*
|------------------------------------------------------------------------------
| بطاقةُ الأسئلةِ الشائعةِ على لوحةِ المدرّس (طلبُ ٢٠٢٦-٠٩-٠٨)
|------------------------------------------------------------------------------
|
| ⚠️ حالتانِ لا واحدة، والثانيةُ هي التي تبيتُ. البطاقةُ تقرأُ `/teacher/profile`،
| وهو **٤٠٣ لحسابٍ بلا ملفٍّ عامّ** — مساعدُ مدرّسٍ جمهورُه `teacher` وليست له
| صفحة. فبطاقةٌ ترسمُ «تعذّر التحميل» عندَه لافتةُ عطلٍ على شاشةٍ تعملُ تماماً،
| وتوكيدةُ الحالةِ السعيدةِ وحدَها خضراءُ فوقَ ذلك.
*/
describe("DashboardPage · بطاقة الأسئلة الشائعة", () => {
  it("counts the teacher's own FAQs and points at the editor", async () => {
    asTeacher(HOST);

    render(<DashboardPage />);

    expect(await screen.findByText("الأسئلة الشائعة")).toBeDefined();

    await waitFor(() => {
      expect(calledPaths().some((p) => p.startsWith("/teacher/profile"))).toBe(true);
    });

    // ⚠️ الرابطُ يحملُ المرساةَ: المحرِّرُ قسمٌ داخلَ «ملفّي»، ورابطٌ إلى رأسِ
    // الصفحةِ يتركُ المدرّسَ يبحثُ عن الحقلِ الذي أرسلَته البطاقةُ إليه.
    const link = screen.getByRole("link", { name: "أضف أو عدّل" });

    expect(link.getAttribute("href")).toBe("/settings/profile#faqs");
  });

  it("draws nothing at all for an account with no public listing", async () => {
    asTeacher(HOST);
    get.mockImplementation((path: string) =>
      path.startsWith("/teacher/profile")
        ? Promise.reject(new Error("403"))
        : teacherAnswer(path),
    );

    render(<DashboardPage />);

    // انتظرْ حتّى تُرسَمَ اللوحةُ، ثمّ اسألْ عمّا يجبُ ألّا يكونَ فيها.
    expect(await screen.findByText("حصصي القادمة")).toBeDefined();

    await waitFor(() => {
      expect(calledPaths().some((p) => p.startsWith("/teacher/profile"))).toBe(true);
    });

    expect(screen.queryByText("الأسئلة الشائعة")).toBeNull();
  });
});
