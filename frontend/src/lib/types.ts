import type { CohortOption } from "./cohorts";

/** Null for accounts created through the academy-signup path. */
export type PlatformRole = "student" | "teacher" | "parent";

export interface StudentRegistration {
  first_name: string;
  last_name: string;
  email: string;
  password: string;
  phone: string;
  country: string;
  /*
   * Spec 022 · FR-005. ⚠️ THE YEAR, AND `grade_level_slug` IS GONE — not
   * optional. The student's broad stage is DERIVED from the year on the server,
   * and sending both would be two stored answers to one question. The API
   * refuses an unknown key silently by ignoring it, so a stale field here would
   * simply never arrive anywhere.
   */
  school_year_slug: string;
  // Spec 011 · FR-042. Required by the API: an empty string is a 422, which is
  // why the form defaults it to the first region rather than to a placeholder.
  region_slug: string;
  registered_by_parent: boolean;
  terms_accepted: boolean;
  /*
   * Spec 013 · FR-009. ⚠️ REQUIRED BY THE API AND MISSING FROM THIS INTERFACE
   * UNTIL SPEC 011 — so every student self-registration was answered 422 with
   * the message under a field the form did not draw. The guardian's number is
   * required only for an applicant under eighteen, which the API decides from
   * the date in the same payload.
   */
  date_of_birth: string;
  guardian_contact?: string;
  /*
   * Spec 011 · FR-018 — who invited them. Sent only when filled: the API
   * answers an unknown code with a 422 under this field, so an empty string
   * would be a code to look up rather than an absent one.
   */
  referral_code?: string;
}

export interface ParentRegistration {
  first_name: string;
  last_name: string;
  email: string;
  password: string;
  phone: string;
  country: string;
  terms_accepted: boolean;
}

/** A child on a parent's account. `has_account` says whether the child signed up
 * separately; the child's own uuid is deliberately not exposed here. */
/**
 * One guardian-to-student relation, as `/family/relations` sends it.
 *
 * ⚠️ THE SHAPE FOLLOWS `ParentStudentRelationResource`, NOT THE OLD
 * `/parent/children` PAYLOAD. That route was removed by spec 003 and this type
 * described it for three specs afterwards, while the screen using it answered
 * 404 on load and on submit.
 */
export interface ChildLink {
  uuid: string;
  student_name: string;
  student_age: number | null;
  // The broad stage — derived server-side from the year below (spec 022).
  student_grade_level_slug: string | null;
  student_school_year_slug: string | null;
  student_school_year_name: string | null;
  student_has_account: boolean;
  relation_type: string;
  status: string;
  // Spec 030. Kept in step with `GuardianRelation` in lib/notifications.ts — two
  // declarations of one payload, and the pair only stays honest if both move.
  viewer_side: "guardian" | "student" | null;
  can_decide: boolean;
  accepted_at: string | null;
}

export interface TeacherRegistration {
  first_name: string;
  last_name: string;
  email: string;
  password: string;
  phone: string;
  country: string;
  terms_accepted: boolean;
}

/** The wizard's saved state — step_data is deliberately loose: it mirrors
 * whatever the four steps have answered so far, and the component narrows it. */
export interface TeacherApplication {
  status: string;
  current_step: number;
  step_data: Record<string, Record<string, unknown>>;
  rejection_reason: string | null;
}

export interface User {
  uuid: string;
  first_name: string;
  last_name: string;
  name: string;
  email: string;
  email_verified_at: string | null;
  status: string;
  is_super_admin: boolean;
  /**
   * هل يملكُ هذا الحسابُ أن يدخُلَ لوحةَ المنصّة (`/admin`)؟
   *
   * ⚠️ **سؤالٌ غيرُ `is_super_admin` أعلاه.** الخادمُ يُجيبُه من
   * `mayAccessAdminPanel()` — «مديرُ المنصّةِ **أو** موظّفٌ في `platform_staff`» —
   * وهي الدالّةُ نفسُها التي يسألُها `EnsureFilamentAccess` عندَ الباب. ومسؤولُ
   * الماليّةِ لا يحملُ `is_super_admin`، فاشتقاقٌ منه هنا كانَ سيُخفي عنه
   * شاشاتِه الوحيدة.
   */
  may_access_admin_panel: boolean;
  /**
   * أيُّ أنواعِ البياناتِ الشخصيّةِ تخصُّ هذا الحساب.
   *
   * ⚠️ مجموعةٌ لا قيمة: مدرّسٌ يدرسُ عندَ غيرِه — ووليُّ أمرٍ يدرسُ هو أيضاً —
   * يجبُ أن يرى الجانبَين. ويحسبُها الخادمُ من الدَّورِ في المحورِ لا من
   * `platform_role` وحدَه، وهو فارغٌ عندَ عشراتِ الحسابات.
   *
   * ⚠️ ومجموعةٌ بكلِّ الأدوارِ تعني «لا نعرف» لا «كلُّ شيءٍ يخصُّه»: الخادمُ
   * يُرجِعُها حينَ لا يُميِّزُ الحساب، لأنّ إخفاءَ فئةٍ بياناتُ صاحبِها فيها
   * شاشةُ موافقةٍ تكذِب.
   */
  data_subject_roles: PlatformRole[];
  platform_role: PlatformRole | null;
  last_workspace_id: number | null;
  /**
   * The workspace the server RESOLVED for this answer — what the page then names
   * in `X-Workspace` on every request (`lib/workspace-guard.ts`). Never derived
   * from `last_workspace_id`: the session outranks that column on the server.
   * Null for an account in no workspace; optional only for older fixtures.
   */
  current_workspace?: { uuid: string; name: string } | null;
  /**
   * What this person may do IN THE WORKSPACE THEY ARE IN — names from
   * `lib/permissions.ts`, never spelled inline.
   *
   * ⚠️ It decides what is OFFERED, never what is allowed. Every one of these is
   * enforced by a policy on the server, and the client's copy exists so the
   * panel stops showing a student the course editor.
   */
  permissions: string[];
  /**
   * Whether this person decides a NEW course's visibility in the workspace
   * they are in — the teacher, never an assistant (owner decision 2026-09-26).
   * Not a permission: an assistant holds `courses.create` too.
   */
  can_choose_course_visibility?: boolean;
  /**
   * Whether this person may make a NEW course free or price it — the teacher,
   * never an assistant (owner decision 2026-09-30). The same answer as the
   * visibility flag, sent separately so each screen reads the question it asks.
   */
  can_choose_course_pricing?: boolean;
  /**
   * The owner, a co-owner or a super admin — staff who act on the WHOLE
   * academy (spec 043). Everyone else works on their own courses only, so
   * «اختبار جديد» requires a course of theirs.
   */
  acts_for_whole_academy?: boolean;
  /**
   * أماكن العمل التي ينتمي إليها هذا الشخص — يملكها أو يساعد فيها (مواصفة ٠٢٥).
   *
   * ⚠️ العدد هو ما تقرؤه اللافتة، وثلاثة أجوبة لا اثنان: صفر ⇒ لا لافتة (طالبٌ
   * أو وليُّ أمر، وهم أغلبية الحسابات ويُتخطَّون على الخادم أصلًا)، واحد ⇒ اسم
   * المكان نفسه، أكثر ⇒ «أماكن عملي». ولذلك يحمل الحقل الاسمَ لا العددَ وحده:
   * جلبٌ ثانٍ داخل الغلاف لأجل سطرٍ في القائمة الجانبية ليس ثمنًا يُدفع.
   */
  workspaces: { uuid: string; name: string }[];
  /**
   * صورةُ الحساب — أيّاً كانَ الملفُّ الذي تحملُها.
   *
   * ⚠️ مفتاحٌ واحدٌ في الجذرِ لا مفتاحانِ حسبَ الدَّور: «ما صورةُ هذا الحساب؟»
   * سؤالٌ واحدٌ عن كلِّ حساب، ومفتاحانِ يعنيانِ أنّ كلَّ شاشةٍ ترسمُ صورةً تسألُ
   * سؤالَينِ وتنسى أحدَهما. و`null` يعني الحرفَ الأوّلَ في دائرة.
   */
  photo_url: string | null;
  /**
   * مُعرِّفُ ملفِّ التدريسِ إن كانَ هذا الحسابُ **يستضيفُ** حصصاً (٠٢٩ · `FR-007أ`).
   *
   * ⚠️ سؤالٌ عن المضيفِ لا عن الدَّور. اللوحةُ تقيِّدُ به قراءةَ الحصصِ على
   * صاحبِها — `?teacher={uuid}` تحتَ «حصصي» — وتُفرِّقُ به بينَ مدرّسٍ **بلا
   * حصصٍ هذا الأسبوع** ومساعدٍ **لا يستضيفُ شيئاً أصلاً**: جملتانِ مختلفتانِ،
   * وبلا الحقلِ تُرسَمُ الأولى مكانَ الثانية — جدولٌ فارغٌ تحتَ «حصصي».
   *
   * ويُحَلُّ تحتَ مساحةِ العملِ التي يقفُ فيها القارئ: من يُدرِّسُ في أكاديميّةٍ
   * ويتعلّمُ في أخرى يستضيفُ في الأولى وحدَها.
   */
  teacher_profile_uuid: string | null;
  /**
   * The clock this person reads times on — an IANA name (`Africa/Cairo`).
   *
   * ⚠️ NULL UNTIL THE BROWSER STAMPS IT, and then the browser's own zone is
   * used. Read it through `useViewerTimeZone()`, never directly: that hook is
   * the one place the fallback is written.
   */
  timezone: string | null;
  /**
   * `manual` when the person chose the zone in account settings — then the
   * sign-in stamp never replaces it with the browser's; `browser` or null
   * otherwise (owner decision 2026-09-26).
   */
  timezone_source: "manual" | "browser" | null;
  student_profile: StudentProfile | null;
  /**
   * Spec 041 · A4 — whether «كتبي» has anything to say to this account. The
   * server's shelf answers it; the sidebar reads this and derives nothing.
   */
  books_available: boolean;
  created_at: string;
}

/** ما هو صحيحٌ عن الطالبِ وحدَه — والمرحلةُ مشتقّةٌ من السنةِ لا مُخزَّنةٌ معها. */
export interface StudentProfile {
  grade_level_slug: string | null;
  school_year_slug: string | null;
  school_year_name: string | null;
  region_slug: string | null;
  registered_by_parent: boolean;
  /** Spec 041 — the stored school; a hidden one is still described for a linked student. */
  school: { uuid: string; name: string } | null;
  school_year_track: { slug: string; name: string } | null;
  /** Whether this student's country is one where the school is required. */
  school_required: boolean;
  /** The country the school list is filtered by — the server's, never a dial code. */
  school_country: string | null;
  /** A school the student typed that is still awaiting review. */
  school_suggestion: { name: string; status: "pending" } | null;
}

/**
 * A row of `GET /courses/options` — what a course PICKER reads. The same list
 * the management index serves (one builder on the server), without the
 * authoring row.
 */
export interface CourseOption {
  uuid: string;
  title: string;
  status: string;
  is_free: boolean;
}

export interface Course {
  uuid: string;
  title: string;
  /**
   * ⚠️ REQUIRED ON EVERY WRITE SINCE IT WAS FOUND NULL ON 77 OF 77 ROWS. The
   * column arrived with 007's pricing migration and nothing ever wrote it, so
   * every screen that groups by subject was grouping nothing. Optional in the
   * type because lists do not eager-load the relation.
   */
  subject?: { uuid: string; label: string } | null;
  /** `CourseResource` sends it; the teacher's course list draws it. */
  cover_url?: string | null;
  /**
   * ⚠️ THE STAGE, AND UNTIL 2026-09-09 NOTHING ON THE PLATFORM WROTE IT.
   * `courses.grade_level` was fillable from 006 and assigned by no request, form,
   * Action or seeder — NULL on 95 of 96 rows — so it is `null` on every course
   * created before the field appeared on both course forms. A filter over it must
   * therefore treat «no stage» as a state, not as a missing value to hide.
   *
   * The bare `grade_levels` slug; the Arabic label comes from
   * `/signup/grade-levels`, never restated in TypeScript.
   */
  grade_level: string | null;
  /**
   * ⚠️ HOW THE COURSE IS TAUGHT — «فردي» · «جماعي» · «مسجّل» — AND THE COLUMN
   * ONLY GOT A WRITER ON 2026-09-15. It has carried a DB default of `recorded`
   * since 2026-08-01 with no request, Action or screen assigning it, so it read
   * `recorded` on 6 of the 7 courses on production, one of them with eight live
   * sessions and an open group. It is not decoration: the student's course page
   * draws the «الحصص» tab and the next-session countdown from it, and the public
   * page badges the course with it.
   *
   * The bare value; the Arabic label comes from `courseTypeLabel()`.
   */
  course_type: string;
  /**
   * هل في الجدولِ حصّةٌ حيّةٌ واحدةٌ لهذا الكورسِ فعلاً — أيّاً كانَ ما أعلنَه
   * `course_type`. شاشةُ التعديلِ تقرؤُهما معاً لتقولَ للمدرّسِ إنّهما اختلفا.
   */
  has_sessions: boolean;
  /**
   * The course's groups and the times they meet, stamped on by the list
   * endpoint. Absent on `/courses/{uuid}`, which answers about one course and
   * has the groups tab beside it.
   */
  cohorts?: CohortOption[];
  slug: string;
  /** The Markdown source — on a single read only; a list row omits it. */
  description?: string;
  /** The description rendered from Markdown by the server — single read only. */
  description_html?: string;
  /** A list row's plain-text summary (≤ 200 characters), in place of the two above. */
  description_excerpt?: string;
  /** Minor units — 4999 is 49.99. Format with formatMinorMoney, never directly. */
  price_minor: number;
  currency: string;
  status: string;
  visibility: string;
  /**
   * Whether the reader may switch the course between public and private — the
   * course's teacher alone (owner decision 2026-09-26); an assistant edits the
   * rest. Sent beside `public_listing` on the editor's reads and absent
   * elsewhere, so a missing key means «not told» and the field stays hidden.
   */
  can_change_visibility?: boolean;
  /**
   * Whether the reader may make the course free or move its price — the
   * course's teacher alone (owner decision 2026-09-30). Sent beside
   * `can_change_visibility`; a missing key means «not told», so the field stays
   * hidden and the save sends neither `is_free_enrollment` nor `currency`.
   */
  can_change_pricing?: boolean;
  /** Who teaches it (`Course::teacherUser()`), on the management list only. */
  teacher_name?: string;
  /** Spec 043 — the STORED teacher on the management list; null = «بلا مدرس». */
  teacher?: { uuid: string; name: string } | null;
  /**
   * Spec 040 — the course's «حصة تجريبية», for its teacher (`CoursePolicy::
   * chooseTrialLesson`). Sent beside the pricing answer on the author's reads
   * and absent elsewhere. `trial_status` null means the course has none.
   */
  can_choose_trial?: boolean;
  trial_lesson_uuid?: string | null;
  trial_status?: "visible" | "unpublished" | "processing" | "unavailable" | null;
  /**
   * Whether a visitor can reach the course at `/courses/{slug}`, and why not —
   * `Course::publicListingBlockers()`. Sent to the course's EDITOR on
   * `GET /courses/{uuid}` (and the publish/unpublish answers) and absent
   * everywhere else, so a missing key means «not told», never «reachable».
   */
  public_listing?: {
    listed: boolean;
    blockers: PublicListingBlocker[];
  };
  is_sequential: boolean;
  /** `Course::isFree()` — the same answer as `is_free_enrollment`. */
  is_free: boolean;
  /** The teacher's explicit «كورس مجاني» — the only thing that makes a course free. */
  is_free_enrollment?: boolean;
  language: string;
  duration_seconds: number;
  created_at: string;
  /**
   * The promo video as its OWNER sees it (018). The status travels on this
   * resource and never on the public one: the teacher needs to know why their
   * button is not showing, and a visitor told something is hidden pending
   * approval has been told it exists.
   */
  promo_video_id?: string | null;
  promo_video_status?: "none" | "pending" | "approved" | "rejected";
}

// Mirrors EnrollmentResource exactly. It flattens the course into two fields
// rather than nesting it — `course_id` and `student_user_id` are never sent, and
// reading them rendered "كورس رقم " with nothing after it.
/** One reason a course is not publicly reachable — see `Course::publicListingBlockers()`. */
export type PublicListingBlocker =
  | "draft"
  | "archived"
  | "private"
  | "workspace_not_in_marketplace"
  | "teacher_not_listed";

export interface Enrollment {
  uuid: string;
  course_uuid: string;
  course_title: string;
  /** Whose workspace the course belongs to — the private chat is opened by it. */
  workspace_uuid: string | null;
  /** The WORKSPACE's name — «عند …». Not the name on «راسِل»; see `contact_name`. */
  teacher_name: string | null;
  /**
   * The name on «راسِل …» (2026-09-28): the course's teacher with the academy in
   * brackets, or the teacher alone for a solo teacher. Built on the server.
   */
  contact_name?: string | null;
  source: string;
  status: string;
  /** The door's own answer (`Enrollment::grantsContentAccess()`) — never re-derived from `status`. */
  grants_access: boolean;
  progress_pct: number;
  enrolled_at: string;
  completed_at: string | null;
}

export interface Exam {
  uuid: string;
  course_id: number | null;
  title: string;
  /** The Markdown source — on a single read only; a list row omits it. */
  description?: string;
  /** The description rendered from Markdown by the server — single read only. */
  description_html?: string;
  /** A list row's plain-text summary (≤ 200 characters), in place of the two above. */
  description_excerpt?: string;
  duration_minutes: number;
  passing_score: number;
  max_attempts: number;
  status: string;
  is_published: boolean;
  questions_count?: number;
}

export interface Certificate {
  uuid: string;
  certificate_number: string;
  verification_code: string;
  issue_reason: string;
  issued_at: string;
  course_title: string | null;
  student_name: string | null;
}

/**
 * What a subscription order bought, frozen at the moment of buying (027 · FR-014).
 *
 * camelCase because it is a DTO serialised by `get_object_vars()`, not a model
 * row — every other key on `Order` is snake_case and that difference is the
 * server's, not a typo.
 */
export interface SubscriptionIntent {
  mode: "cohort" | "private";
  planUuid: string;
  planTitle: string;
  /**
   * 036 -- one of these two, never both. A month-shaped plan carries a
   * duration; an hours-shaped one carries a count and writes no subscription
   * row at all. Typed non-null, `orders/page.tsx` printed «null يوماً» to the
   * buyer of the second with nothing failing anywhere.
   */
  durationDays: number | null;
  sessionCount: number | null;
  sessionType: "individual" | "group";
  cohortUuid: string | null;
  cohortName: string | null;
  teacherUuid: string | null;
  teacherName: string | null;
}

export interface Order {
  uuid: string;
  /** Minor units. Same rule as Course.price_minor. */
  amount_minor: number;
  currency: string;
  provider: string;
  status: string;
  rejection_reason: string | null;
  approved_at: string | null;
  /** `course` | `credits` | … — what was bought. */
  kind: string;
  course_title: string | null;
  /** A store order's product name, snapshotted at purchase; null for every other kind. */
  store_item_title?: string | null;
  /**
   * Who paid. Present ONLY for a reader holding `orders.view_all`; the buyer's
   * own list omits both keys, so absent means "not staff", never "unknown".
   */
  payer_name?: string | null;
  payer_email?: string | null;
  has_receipt: boolean;
  /**
   * «عليَّ أن أدفعَه» — لا «أنا الطالب».
   *
   * وليُّ الأمرِ يشتري باسمِ ابنِه، فهذا المفتاحُ يحرسُ «ادفع الآن» و«ارفع
   * الإيصال» عندَه أيضاً. الخادمُ يحسبُه من `user_id` أو `granted_by`.
   */
  is_mine: boolean;
  /**
   * اسمُ الطالبِ الذي أُنشئَ الطلبُ له — لمن أنشأَه نيابةً عن غيرِه وحدَه.
   * غائبٌ عمّن يشتري لنفسِه: لا حاجةَ لأن يُقالَ له اسمُه.
   */
  for_student_name?: string;
  receipt_url: string | null;
  /** True for a JPEG/PNG receipt (opened in the page's viewer), false for a PDF; null with no link. */
  receipt_is_image?: boolean | null;
  /** Hours the platform promises a receipt review in — null once decided. */
  review_sla_hours: number | null;
  /**
   * The subscription snapshot — null for every other kind, and for a
   * subscription order written before spec 027.
   */
  subscription: SubscriptionIntent | null;
  /**
   * Sessions a CREDIT order bought. Null on every other kind; ABSENT when a
   * reader forgot to eager load it, which is why the screen reads `?? null`.
   */
  credits?: number | null;
  created_at: string;
}

export interface Workspace {
  uuid: string;
  name: string;
  slug: string;
  type: string;
  settings: Record<string, unknown> | null;
  is_owner: boolean;
  /** Present only when the workspace came from the membership list. */
  pivot_role?: string;
  /** Arabic for `pivot_role`, from the server — see `roleLabel()`. */
  pivot_role_label?: string | null;
  is_current: boolean;
  created_at: string;
}
