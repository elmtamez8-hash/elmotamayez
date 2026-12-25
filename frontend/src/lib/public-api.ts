/**
 * Server-side client for the public marketplace API.
 *
 * Deliberately separate from lib/api.ts: that one reads a bearer token from
 * localStorage, which does not exist on the server. Public pages are rendered on
 * the server so a crawler that runs no JavaScript still sees the content
 * (SC-016), so they cannot go through the browser client.
 */

const API_BASE =
  process.env.MARKETPLACE_API_URL ?? "http://localhost:8000/api/v1";

/** Matches config('marketplace.cache_ttl_seconds') — both derive from SC-010. */
const REVALIDATE_SECONDS = 60;

export type TrustBand = "high" | "medium" | "low" | "building";

export type Taxonomy = {
  slug: string;
  name: string;
  icon?: string | null;
  teachers_count?: number;
};

/**
 * One year of school (spec 022 · FR-001ب) — what a STUDENT picks.
 *
 * `grade_level_slug` is the broad stage it belongs to, sent so a screen can
 * group the list without a second request. The student's own stage is DERIVED
 * from this on the server; nothing here writes it.
 */
export type SchoolYearOption = {
  slug: string;
  name: string;
  grade_level_slug: string;
  /**
   * Spec 041 — the «علمي/أدبي» split inside the year, `[]` for a year with
   * none. Optional because a test fixture or an older cached answer may omit it.
   */
  tracks?: SchoolYearTrackOption[];
};

/** A track inside one school year, posted back as `school_year_track_slug`. */
export type SchoolYearTrackOption = { slug: string; name: string };

/** One school a student may pick (spec 041 · `GET /signup/schools`). */
export type SignupSchool = {
  uuid: string;
  name: string;
  country: string;
  /** The broad stages it is offered for — matched against the year's `grade_level_slug`. */
  stages: string[];
};

/**
 * The picker's whole answer. `required_countries` is where the school is
 * required — the form reads it from here, never from a country written into
 * the frontend, so the platform setting changes the form with no deploy.
 */
export type SignupSchools = {
  required_countries: string[];
  schools: SignupSchool[];
};

export type TeacherCard = {
  uuid: string;
  // The public URL segment. `uuid` stays because the write endpoints — posting
  // a review, pre-filling signup — are still keyed by it.
  slug: string | null;
  name: string;
  headline: string | null;
  photo_url: string | null;
  subjects: Taxonomy[];
  grade_levels: Taxonomy[];
  years_experience: number;
  teaching_languages: string[];
  /*
   * ⚠️ NO `hourly_rate` AND NO `currency` — the API stopped sending both
   * (spec 006, FR-021و). The platform is the seller: the student pays a
   * cost-plus total and the teacher is paid an approved settlement rate, and
   * publishing the second beside the first is the whole equation. The column
   * still exists; it is the teacher's own input, not a public field.
   */
  average_rating: number | null;
  reviews_count: number;
  trust_score: number | null;
  trust_score_band: TrustBand;
  is_verified: boolean;
  available_now: boolean;
};

export type ReviewItem = {
  /** What «إبلاغ» posts to `/reviews/{uuid}/report`; names the review, nobody behind it. */
  uuid: string;
  student_display_name: string;
  // Null far more often than not — a student who never uploaded one. Initials
  // are the designed fallback, not a placeholder waiting to be replaced.
  student_avatar_url: string | null;
  rating: number;
  comment: string | null;
  created_at: string;
};

export type AvailabilityItem = {
  day_of_week: number;
  /** Wall-clock `HH:MM` on the teacher's clock — the zone below. */
  start_time: string;
  end_time: string;
  /**
   * The teacher's IANA zone (2026-09-25). Absent only on a response cached from
   * before, whose hours were UTC — `lib/availability` reads it that way.
   */
  timezone?: string;
};

export type CourseCard = {
  uuid: string;
  /*
   * The card's link target since `/courses/{slug}` (027). Nullable because a
   * card can arrive from a page rendered before the payload carried it — an
   * ISR-cached listing is real traffic, not a defensive `?.` — and every href
   * built from this falls back to the uuid, which still resolves and 308s.
   */
  slug: string | null;
  title: string;
  cover_url: string | null;
  teacher: {
    uuid: string;
    slug: string | null;
    name: string;
    photo_url: string | null;
    is_verified: boolean;
  } | null;
  /*
   * ⚠️ ADDED FOR THE GENERATED COVER, AND IT IS A RELATION THE THREE CARD
   * QUERIES EAGER-LOAD. Nullable because `courses.subject_id` is: a course
   * nobody has filed still has a card, and the cover falls back to its own mark.
   */
  subject: Taxonomy | null;
  type: "individual" | "group" | "recorded";
  lessons_count: number;
  /** Spec 040 — the «حصة تجريبية» badge. Optional: older cached cards have no key. */
  has_trial?: boolean;
  duration_seconds: number;
  /*
   * ⚠️ NO PRICE ON A BROWSE CARD (FR-021هـ). The price belongs on the buyable
   * unit's own page, which is the course page — a card in a list is a browsing
   * surface. Unlike the teacher's rate this is a placement rule, not a secret.
   */
  average_rating: number | null;
  enrolled_count: number;
  is_bestseller: boolean;
};

/*
 * Spec 023 — the course's OWN page, which is not the card with more fields.
 *
 * ⚠️ IT CARRIES THE PRICE AND THE CARD DOES NOT (006 · FR-021هـ): the price
 * belongs to the buyable unit, and until 023 the unit had no page. And no item
 * in `curriculum` carries a media path — the title, the kind and the duration
 * are the whole promise a visitor is deciding on.
 */

/*
 * ⚠️ `uuid` AND `is_open` ARE OPTIONAL, NOT NULLABLE, AND THE DIFFERENCE IS THE
 * GUARD (032 · FR-019).
 *
 * The server fills them for ONE kind of row — an open `embed` lesson, which has
 * no media asset and therefore nothing behind the playback endpoint for its
 * identifier to open. On every other item the keys are ABSENT, so a link cannot
 * be built for one even by mistake: the SHAPE OF THE DATA is what stops it, as
 * `CourseCurriculum`'s own docblock has said since 023.
 *
 * `duration_seconds` is optional for the same reason and a different one: the
 * column defaults to 0 and the teacher writes it by hand, so the server omits it
 * rather than sending a zero that reads as «٠ دقيقة» (FR-018).
 */
/*
 * `free_with_account` ADVERTISES; `is_open` OPENS. The two are not degrees of
 * one thing and must not be collapsed into one key.
 *
 * A lesson its teacher marked open but which is NOT an embed carries this one
 * and NO `uuid` — deliberately, so the paragraph above stays true to the letter:
 * the shape of the data is still what stops a link being built. Without it that
 * lesson rendered «بعد التسجيل», i.e. the teacher's tick had a reader at the
 * playback door and none on the page that sells the course.
 */
export type CurriculumItem = {
  title: string;
  kind: string;
  duration_seconds?: number | null;
  uuid?: string;
  is_open?: boolean;
  free_with_account?: boolean;
};

/*
 * Spec 032 · FR-010 — the open embedded lesson, on its own public page.
 *
 * What is needed to WATCH it and nothing else. `embed_url` is built by the
 * server from a closed host set at save time; it is never re-parsed here.
 */
export type PreviewLesson = {
  uuid: string;
  title: string;
  kind: string;
  duration_seconds?: number;
  embed_url: string;
  course: { uuid: string; title: string; slug: string };
};

export type CurriculumChapter = {
  title: string;
  items: CurriculumItem[];
};

export type CurriculumSection = {
  title: string;
  chapters: CurriculumChapter[];
};

/*
 * ⚠️ `seats_left` IS OPTIONAL, NOT NULLABLE, AND THE DIFFERENCE IS THE FEATURE.
 * A group with no declared ceiling has no number of seats left: the key is
 * ABSENT (FR-012). Typed `number | null` the component would render «٠ مقاعد»
 * for «غير محدود» — the opposite of what it means — and TypeScript would not
 * object.
 *
 * `schedule` is a list of short Arabic labels («السبت 16:00»), read from the
 * same directory the student's own group picker uses. Empty means nothing has
 * been scheduled yet, which the screen says out loud.
 */
export type CohortSummary = {
  uuid: string;
  name: string;
  description: string | null;
  status: "open" | "full" | "closed";
  schedule: string[];
  /**
   * The same slots as instants — the next meeting in each — for the visitor's
   * own clock (owner decision 2026-09-26). `schedule` stays the platform-zone
   * text for the server render.
   */
  schedule_slots?: string[];
  seats_left?: number;
  /**
   * The SERVER's answer to «could I join this?» (027 · FR-002).
   *
   * ⚠️ NEVER RE-DERIVED FROM `status` AND `seats_left`. It is
   * `Cohort::isJoinable()` — the same predicate the purchase route asks — so the
   * card cannot invite somebody into a group the door then refuses. Deriving it
   * here would be one question with two spellings, which is exactly the defect
   * a subscribe button turns into a 422 the visitor cannot act on.
   */
  is_joinable: boolean;
  /**
   * The cheapest plan a buyer on this group is offered — its own, else the
   * course's. Null on a group not joinable now. Optional: a payload cached
   * before the key existed has none.
   */
  price?: CoursePrice | null;
};

/**
 * A price on the course page (review 2026-10-09) — the amount and what it buys,
 * one month or N sessions, which is why the amount is never shown alone.
 */
export type CoursePrice = {
  price_minor: number;
  currency: string;
  duration_days: number | null;
  session_count: number | null;
};

export type CourseDetail = {
  uuid: string;
  slug: string | null;
  title: string;
  description: string | null;
  /** The description rendered from Markdown by the server. */
  description_html?: string;
  cover_url: string | null;
  subject: { slug: string; name: string; icon: string | null } | null;
  grade_level: string | null;
  teacher: {
    uuid: string;
    slug: string | null;
    name: string;
    photo_url: string | null;
    is_verified: boolean;
    trust_score: number | null;
    trust_score_band: TrustBand;
  } | null;
  type: "individual" | "group" | "recorded";
  lessons_count: number;
  duration_seconds: number;
  price_minor: number | null;
  currency: string | null;
  average_rating: number | null;
  enrolled_count: number;
  curriculum: CurriculumSection[];
  cohorts: CohortSummary[];
  /**
   * هل اكتملَ الكورس؟ (٠٣٤ · FR-023)
   *
   * ⚠️ **حكمُ الخادمِ، ولا يُشتَقُّ هنا من `cohorts`.** «صالحةٌ للانضمام» غيرُ
   * «صالحةٍ للإسناد»، والقائمةُ العامّةُ مُرشَّحةٌ على الملكيّةِ لا على الحالة —
   * فاشتقاقٌ هنا يُخالِفُ الشرطَ الذي يحرسُ بابَ الشراءِ نفسَه، وهي عينُ
   * الإملاءَينِ اللذَينِ جعلا تسجيلاً مدفوعاً غيرَ قابلٍ للفتحِ في ٠١٨.
   */
  is_full: boolean;
  /**
   * How long a private hour in this course lasts (023 · FR-016أ). Null means the
   * platform default — never «no private sessions», which is why the form reads
   * it with `??` rather than hiding itself when it is absent.
   */
  private_session_minutes: number | null;
  /**
   * The minimum notice for a private hour, in minutes from now — the same
   * platform setting `RequestPrivateSession` refuses with. The slot picker counts
   * from it, so it never offers an hour the server answers «too soon».
   */
  private_session_min_lead_minutes: number;
  /**
   * Whether the private-subscription invitation may be drawn at all (027 · FR-003).
   *
   * ⚠️ THE SERVER ANSWERS THIS BECAUSE NOTHING HERE CAN. It is true only when
   * the teacher has declared hours AND has a priced one-to-one plan — and plans
   * sit behind `auth:sanctum` while this page is anonymous and server-rendered.
   * A button drawn without it is pressed and then refused, which is the very
   * thing 023's refusal branch was written to avoid.
   *
   * One boolean leaks nothing: «no plan», «switched off» and «awaiting a price»
   * all answer false, the same collapse the purchase refusal performs so that
   * nobody learns which teachers have a plan waiting to be priced.
   */
  private_subscription_available: boolean;
  /**
   * Whether «سجّل مجاناً» may be drawn — the free-enrolment door's own predicate
   * (`Course::isFree()` — the teacher's explicit «كورس مجاني»), never `price_minor === 0`: the price defaults
   * to 0 on a course sold only by plan.
   */
  free_enrollment: boolean;
  /**
   * Whether anything on this page can be bought right now — a joinable group,
   * or the private invitation above (owner decision 2026-09-24: the platform
   * sells through those two doors and nothing else).
   *
   * ⚠️ THE SERVER'S ANSWER, READ AS IS. It is derived there from `is_joinable`
   * and `private_subscription_available`, and a second derivation here is the
   * two-spellings defect. False means the rail shows neither a price nor a
   * button: a price over a course nobody can buy is a promise the doors refuse.
   */
  enrolment_open: boolean;
  /**
   * The lowest price over the open doors (a joinable group, the private hours),
   * and the private hours' own — {@link CoursePrice}. Null when nothing priced
   * is open; optional for a payload cached before the keys existed.
   */
  starting_price?: CoursePrice | null;
  private_price?: CoursePrice | null;
  /**
   * The promo video's ID on the teacher's own channel (018 · FR-006).
   *
   * ⚠️ An ID, never a URL and never a ready-made embed address: the embed
   * address is built from it in `PromoVideoButton`, which is the only place
   * that knows the host. Null means «no button» — the server sends null both
   * for «no video» and for «awaiting review», and the difference is none of a
   * visitor's business.
   */
  promo_video_id: string | null;
  /**
   * Spec 040 — the course's «حصة تجريبية» when visitors may watch it now
   * (`TrialLessonRule::scopeEligible`), else null. Optional: a payload cached
   * before the key existed has none, and that reads as «no trial».
   */
  trial?: CourseTrialSummary | null;
  /** «تواصل مع المدرّس» — see {@link TeacherContact}. */
  contact: TeacherContact | null;
};

/**
 * «تواصل مع المدرّس» (2026-09-28): the workspace a private conversation is keyed
 * on, and the name the button carries — the course's teacher with the academy in
 * brackets, built on the server (`TeacherContactName`).
 */
export type TeacherContact = {
  /** The page the thread is opened from: the server takes its teacher from it. */
  course?: string;
  teacher_profile?: string;
  workspace_uuid: string;
  name: string;
};

export type TeacherDetail = TeacherCard & {
  /** «تواصل مع المدرّس» — see {@link TeacherContact}. */
  contact: TeacherContact | null;
  bio: string | null;
  qualifications: string[];
  stats: {
    students_taught: number;
    completed_sessions: number;
    response_rate: number | null;
    attendance_rate: number | null;
  };
  trust_score_factors: Record<string, number> | null;
  courses: CourseCard[];
  reviews: {
    average: number | null;
    total: number;
    distribution: Record<string, number>;
    items: ReviewItem[];
    /** One page of `items` (owner request 2026-10-11); absent on an older payload. */
    current_page?: number;
    last_page?: number;
  };
  availability: AvailabilityItem[];
  faqs: { question: string; answer: string }[];
  /**
   * رابطُ الفيديو التعريفيِّ كما كتبَه المدرّس — **لا يُمرَّرُ إلى `src` أبداً**.
   * {@link videoEmbedUrl} يستخرجُ المعرِّفَ ويبني العنوانَ من ثوابتِنا.
   */
  intro_video_url: string | null;
  /**
   * Spec 040 — the teacher's «حصص تجريبية», one per course that has one
   * visitors may watch now (`ShowPublicTeacher::trialsOf()`).
   * ⚠️ OPTIONAL: a payload cached before the key existed (the page's revalidate
   * window, or a deploy where the frontend lands before the API) has no key at
   * all — and reading it as present crashed the teacher page once (#375).
   */
  trial_lessons?: TeacherTrial[];
};

/** The course page's view of its trial — enough to draw the button. */
export type CourseTrialSummary = { title: string; kind: "embed" | "video"; duration_seconds?: number };

/**
 * `GET /marketplace/courses/{key}/trial` — fetched by the BROWSER (`TrialPlayer`),
 * never by the Next server: the door is limited per address, and a server fetch
 * would put every visitor in the server's one bucket.
 */
export type CourseTrial = {
  uuid: string;
  title: string;
  kind: "embed" | "video";
  duration_seconds?: number;
  course: { uuid: string; title: string; slug: string };
  embed_url?: string;
  playback?: { manifest_url: string; format: "hls" | "progressive"; reload_after_seconds: number | null };
};

/** One course's «حصة تجريبية» on the teacher page — enough to name it and link it. */
export type TeacherTrial = {
  course_slug: string;
  course_title: string;
  subject: string | null;
  grade_level: string | null;
  lesson_title: string;
  kind: "embed" | "video";
};

/** A product on the public store — `PublicStoreItemResource`. */
export type PublicStoreItem = {
  uuid: string;
  kind: "digital" | "physical";
  kind_label: string;
  title: string;
  excerpt: string | null;
  /** The description rendered from Markdown by the API — the product page only. */
  description_html?: string;
  price_minor: number;
  currency: string;
  shipping_fee_minor: number | null;
  is_available: boolean;
  cover_url: string | null;
  teacher: { uuid: string; slug: string | null; name: string | null } | null;
  subject: { slug: string; name: string } | null;
  /** Only when the course's own public page exists. */
  course: { uuid: string; title: string; slug: string | null } | null;
};

/**
 * The store's filters, read by the server page AND the client filter bar — here
 * rather than in the `"use client"` component, whose non-component exports reach
 * a Server Component as client references, not values.
 */
export const STORE_FILTER_KEYS = ["teacher", "subject", "kind", "course"] as const;

/** What the store's filter bar offers — only choices that have products. */
export type StoreFacets = {
  teachers: Array<{ uuid: string; name: string | null }>;
  subjects: Array<{ slug: string; name: string }>;
  total: number;
};

export type Paginated<T> = {
  data: T[];
  meta: {
    current_page: number;
    per_page: number;
    total: number;
    last_page: number;
    filters?: Record<string, string>;
  };
};

export type MarketplaceStats = {
  students: number;
  teachers: number;
  sessions: number;
  /** Null when no listed teacher has a rating yet — hidden, never shown as 0%. */
  satisfaction_rate: number | null;
};

export type HomePayload = {
  stats: MarketplaceStats;
  featured_teachers: TeacherCard[];
  featured_courses: CourseCard[];
  subjects: Taxonomy[];
  // Real reviews, not authored copy. This used to be a `{name, role, quote}`
  // shape holding three invented quotes signed with real Qatari family names;
  // it now carries the same review shape the teacher's own page publishes, and
  // arrives empty until a student writes one.
  testimonials: {
    student_display_name: string;
    rating: number;
    comment: string;
    created_at: string;
    // The teacher the review is ABOUT. The reviewer stays initials-only —
    // PublicFieldAllowlist::REVIEW carries the reason.
    teacher_slug: string | null;
    teacher_name: string | null;
    teacher_photo_url: string | null;
  }[];
  faqs: { question: string; answer: string }[];
};

export type ArticleTaxonomy = { slug: string; name: string };

/**
 * تصنيفٌ أو وسمٌ في شريطِ تصفّحِ المدوّنة، ومعه عددُ ما تحتَه.
 *
 * ⚠️ العددُ يأتي من الخادمِ ولا يُحسَبُ من الصفحةِ المعروضة: الفهرسُ يعرضُ اثنَي
 * عشرَ مقالاً، فعدٌّ مبنيٌّ عليها يقولُ «٣» عن تصنيفٍ تحتَه ثلاثون.
 */
export type ArticleTopic = ArticleTaxonomy & { articles_count: number };

export type ArticleTopics = {
  categories: ArticleTopic[];
  tags: ArticleTopic[];
};

export type ArticleCard = {
  uuid: string;
  slug: string;
  title: string;
  excerpt: string | null;
  /*
   * ⚠️ On the CARD as well as the article: the index is what renders twelve
   * images, and a cover that reached the article page alone would leave every
   * card bare with nothing failing anywhere. Built from a relative path by the
   * API — the column itself never travels.
   */
  cover_url: string | null;
  published_at: string;
  updated_at: string;
  category?: ArticleTaxonomy | null;
  tags?: ArticleTaxonomy[];
};

/** سؤالٌ وجوابُه. الزوجُ الناقصُ مُصفّىً في الخلفيّة — never rendered half. */
export type ArticleFaq = { question: string; answer: string };

export type ArticleDetail = ArticleCard & {
  /*
   * Rendered from Markdown per response, never stored. The API strips raw HTML
   * at the parse rather than escaping it, so the allowlist IS the Markdown
   * feature set — there is no sanitiser configuration on this side to get wrong,
   * and no `body` field to accidentally render instead.
   */
  body_html: string;
  seo_title: string | null;
  seo_description: string | null;
  canonical_url: string | null;
  /*
   * ⚠️ الخلاصةُ ليست `excerpt`. المقتطفُ إغراءٌ يُقرَأُ تحتَ العنوان في القائمة؛
   * هذه فقرةٌ مكتفيةٌ بنفسِها يقتبسُها محرّكُ الإجابةِ بلا ما حولَها — ولذلك
   * تُعرَضُ في صندوقٍ أعلى المقالِ وتُرسَلُ في `abstract`: ما يُقرَأُ هو ما
   * يُقتبَس.
   */
  summary: string | null;
  faq: ArticleFaq[];
  /** يُبنى منه وسمُ `robots`. القيمةُ الافتراضيّةُ في القاعدةِ `true`. */
  is_indexable: boolean;
  related_teachers: TeacherCard[];
  related_courses: CourseCard[];
};

export class NotFoundError extends Error {}

async function get<T>(
  path: string,
  params?: Record<string, string | undefined>,
): Promise<T> {
  const url = new URL(`${API_BASE}${path}`);

  for (const [key, value] of Object.entries(params ?? {})) {
    if (value !== undefined && value !== "") url.searchParams.set(key, value);
  }

  // Next keeps one file on disk per distinct URL and never deletes it, so only
  // the plain addresses are kept: a visitor can invent filters and page numbers
  // without end. Page one is the plain listing.
  const plain = [...url.searchParams].every(
    ([key, value]) => key === "per_page" || (key === "page" && value === "1"),
  );

  const response = await fetch(url, {
    headers: { Accept: "application/json" },
    ...(plain ? { next: { revalidate: REVALIDATE_SECONDS } } : { cache: "no-store" as const }),
  });

  if (response.status === 404) {
    throw new NotFoundError(`Not found: ${path}`);
  }

  if (!response.ok) {
    throw new Error(
      `Marketplace API ${response.status} for ${path}`,
    );
  }

  return (await response.json()) as T;
}

export const publicApi = {
  home: () => get<HomePayload>("/marketplace/home"),

  stats: () => get<MarketplaceStats>("/marketplace/stats"),

  // The stage narrows the list: subjects are what teachers OF THAT STAGE
  // actually teach, derived server-side rather than from a stored mapping.
  subjects: (gradeLevel?: string) =>
    get<Taxonomy[]>("/marketplace/subjects", { grade_level: gradeLevel }),

  gradeLevels: () => get<Taxonomy[]>("/marketplace/grade-levels"),

  // Spec 011 · FR-042 — the registration form needs this before there is an
  // account, so it is a public read like the two above it.
  regions: () => get<Taxonomy[]>("/marketplace/regions"),

  /*
   * Spec 022 · FR-002 — the SIGNUP vocabulary, and deliberately not the three
   * reads above.
   *
   * ⚠️ `/marketplace/subjects` DROPS EVERY ENTRY WITH NO PUBLICLY LISTED
   * TEACHER. Right for a filter bar, and on a required signup field a circular
   * lock: no listed teacher means no subject in the list means the first teacher
   * on the platform can never apply. These three answer the whole active
   * vocabulary and take no parameters.
   */
  signupSubjects: () => get<Taxonomy[]>("/signup/subjects"),

  signupGradeLevels: () => get<Taxonomy[]>("/signup/grade-levels"),

  schoolYears: () => get<SchoolYearOption[]>("/signup/school-years"),

  // Spec 041 — the school picker. The page catches a failure on its own and
  // falls back to an empty list: a student can still type their school's name.
  schools: () => get<SignupSchools>("/signup/schools"),

  teachers: (params: Record<string, string | undefined>) =>
    get<Paginated<TeacherCard>>("/marketplace/teachers", params),

  // Accepts a slug or a uuid: the API resolves both, and an old shared link
  // is a uuid.
  teacher: (key: string, reviewsPage?: number) =>
    get<{ data: TeacherDetail }>(
      `/marketplace/teachers/${encodeURIComponent(key)}`,
      reviewsPage && reviewsPage > 1 ? { reviews_page: String(reviewsPage) } : undefined,
    ),

  courses: (params: Record<string, string | undefined>) =>
    get<Paginated<CourseCard>>("/marketplace/courses", params),

  // The public store (2026-10-01). Filters: teacher (uuid), subject (slug),
  // kind, course (uuid), sort. A uuid for the product, never a slug.
  storeItems: (params: Record<string, string | undefined>) =>
    get<Paginated<PublicStoreItem>>("/marketplace/store/items", params),

  storeItem: (uuid: string) =>
    get<PublicStoreItem>(`/marketplace/store/items/${encodeURIComponent(uuid)}`),

  storeFacets: () => get<StoreFacets>("/marketplace/store/facets"),

  /*
   * ⚠️ A uuid, NEVER a slug — unlike `teacher()` one line up, which takes
   * either. `courses.slug` is unique per (workspace_id, slug), i.e. inside one
   * workspace only, so two teachers naming a course «الرياضيات ٣» produce the
   * same slug and a public route with no workspace to read cannot tell them
   * apart. The slug still travels in the payload, for display.
   */
  course: (uuid: string) =>
    get<{ data: CourseDetail }>(
      `/marketplace/courses/${encodeURIComponent(uuid)}`,
    ),

  /*
   * Spec 032 · US2. The course key is a SLUG or a uuid — the page this is
   * reached from lives at `/courses/[slug]`, and the server resolves both.
   */
  previewLesson: (courseKey: string, lessonUuid: string) =>
    get<{ data: PreviewLesson }>(
      `/marketplace/courses/${encodeURIComponent(courseKey)}/lessons/${encodeURIComponent(lessonUuid)}`,
    ),

  /*
   * The blog. `per_page` is capped server-side at 200 — the sitemap is the only
   * caller that asks for a big page, and it walks them rather than asking for
   * everything at once.
   */
  articles: (params: Record<string, string | undefined> = {}) =>
    get<Paginated<ArticleCard>>("/public/articles", params),

  /*
   * أبوابُ التصفّح. بلا مُعامِلات: الجوابُ هو المدوّنةُ كلُّها في سطرَينِ من
   * الشرائح، والسقفُ على الوسومِ يُقرَّرُ في الخادمِ لأنّه قرارُ عرضٍ واحدٌ
   * لكلِّ قارئ.
   */
  articleTopics: () => get<{ data: ArticleTopics }>("/public/article-topics"),

  // `encodeURIComponent` because the slugs are Arabic: an unencoded one is not a
  // legal request target, and the path segment is the whole address here.
  article: (slug: string) =>
    get<{ data: ArticleDetail }>(
      `/public/articles/${encodeURIComponent(slug)}`,
    ),
};
