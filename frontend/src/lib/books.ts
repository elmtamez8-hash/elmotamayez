import { api } from "@/lib/api";
import { arabicDecimal, arabicNumber } from "@/lib/numerals";

/**
 * «كتبي» (spec 041 · US2) — the shelf `GET /books` answers, and the doors beside it.
 *
 * ⚠️ THE SERVER DECIDES WHAT IS ON THE SHELF (`BookShelf`), and this file only
 * reads it: a filter written here beside it would be a second spelling of the
 * rule, and the file door would refuse what the screen shows.
 */

export type ShelfState =
  | "ready"
  | "needs_school"
  | "needs_year"
  | "needs_track"
  | "suggestion_pending"
  | "not_offered";

export type ShelfLink = {
  uuid: string;
  title: string | null;
  scope: "year" | "stage";
  url: string;
  school_year_name: string | null;
  track_name: string | null;
};

export type ShelfBook = {
  uuid: string;
  title: string;
  subject_name: string | null;
  school_year_name: string | null;
  track_name: string | null;
  size_bytes: number;
};

export type GeneralLink = { uuid: string; title: string | null; url: string };

export type Shelf = {
  audience: "student" | "teacher";
  state: ShelfState;
  schools: { uuid: string; name: string; links: ShelfLink[]; books: ShelfBook[] }[];
  general_links: GeneralLink[];
};

/** The path PDF.js and the download read — never a `file_path`, which the API never sends. */
function fileUrl(uuid: string): string {
  return `/books/${uuid}/file`;
}

/** One of the teacher's schools, as `GET /teacher/schools` answers (US7). */
export type TeacherSchool = { uuid: string; name: string; is_active: boolean };

/**
 * Where «مدارسي» lives — the anchor the teacher's `needs_school` state links to
 * (US7 · T066). One spelling, read by the card and the page.
 */
export const TEACHER_SCHOOLS_ANCHOR = "profile-schools";
export const TEACHER_SCHOOLS_HREF = `/settings/profile#${TEACHER_SCHOOLS_ANCHOR}`;

export const books = {
  mine: () => api.get<{ data: Shelf }>("/books"),
  /** A guardian's view of one child (US6) — the same payload; every refusal is one 404. */
  child: (studentUuid: string) => api.get<{ data: Shelf }>(`/books/child?student=${encodeURIComponent(studentUuid)}`),
  /** 201 when this opened a report, 200 when one was already open — both are «done». */
  report: (linkUuid: string) => api.post<{ reported: true }>(`/books/links/${linkUuid}/report`, {}),
  /** «مدارسي» — the teacher's own schools; an account with no teacher profile is 403. */
  teacherSchools: () => api.get<{ data: TeacherSchool[] }>("/teacher/schools"),
  /** Replaces the whole list; `[]` removes every school. */
  saveTeacherSchools: (schoolUuids: string[]) =>
    api.put<{ data: TeacherSchool[] }>("/teacher/schools", { school_uuids: schoolUuids }),
  fileUrl,
  download: (uuid: string, title: string) => api.download(fileUrl(uuid), `${title}.pdf`),
};

/**
 * A link is drawn only when it is `https:` (research A3). The panel refuses any
 * other scheme on the way in, and this is the second fence: a `javascript:` url
 * in an anchor is a script on our origin.
 */
export function isSafeLink(url: string): boolean {
  try {
    return new URL(url).protocol === "https:";
  } catch {
    return false;
  }
}

/** How many items the shelf holds — links, books and general links together. */
export function shelfItems(shelf: Shelf): number {
  return (
    shelf.schools.reduce((sum, school) => sum + school.links.length + school.books.length, 0) +
    shelf.general_links.length
  );
}

const MB = 1024 * 1024;

/** «12٫4 ميجا» · «320 كيلو» — Latin digits (`numerals.ts`), never a bare `toLocaleString`. */
export function formatBookSize(bytes: number): string {
  return bytes >= MB ? `${arabicDecimal(bytes / MB)} ميجا` : `${arabicNumber(Math.max(1, Math.round(bytes / 1024)))} كيلو`;
}

/**
 * The sentence for a state that is not «ready» — one spelling, read by the page
 * and the dashboard cards, so the two never tell a reader different things.
 * `null` for «ready»: an empty ready shelf has its own sentence (FR-016).
 *
 * `childName` turns the voice to the guardian (US6): the fix is the CHILD's to
 * make from their own account (US6-4 — the guardian picks nothing for them), so
 * the guardian is told what is missing and whose step it is, never «اختر».
 */
export function shelfStateNote(
  state: ShelfState,
  childName?: string,
  audience: Shelf["audience"] = "student",
): { tone: "info" | "warning"; title: string; body: string } | null {
  if (childName !== undefined) return childStateNote(state, childName);
  if (audience === "teacher") return teacherStateNote(state);

  switch (state) {
    case "not_offered":
      return { tone: "info", title: "كتب المدارس غير متاحة لك", body: "هذه الخدمة لطلاب قطر حاليًا." };
    case "needs_school":
      return { tone: "warning", title: "اختر مدرستك", body: "تظهر هنا كتب مدرستك وروابطها بعد أن تختار مدرستك." };
    case "suggestion_pending":
      return {
        tone: "info",
        title: "مدرستك قيد المراجعة",
        body: "نراجع اسم المدرسة الذي كتبته، وتظهر كتبها هنا فور اعتمادها.",
      };
    case "needs_year":
      return { tone: "warning", title: "اختر صفك الدراسي", body: "تظهر لك الآن روابط المرحلة فقط؛ اختر صفك لتظهر كتب صفك." };
    case "needs_track":
      return { tone: "warning", title: "اختر مسارك", body: "تظهر لك الآن الكتب المشتركة فقط؛ اختر مسارك لتظهر كتب مسارك." };
    case "ready":
      return null;
  }
}

/**
 * The teacher's voice (US7). A teacher's shelf has three states only: not
 * offered (no approved profile), no school yet, or ready.
 */
function teacherStateNote(state: ShelfState): { tone: "info" | "warning"; title: string; body: string } | null {
  switch (state) {
    case "ready":
      return null;
    case "needs_school":
      return {
        tone: "warning",
        title: "اختر مدارسك",
        body: "تظهر هنا روابط مدارسك وكتب موادك ومراحلك بعد أن تختار مدارسك من ملفك.",
      };
    default:
      return {
        tone: "info",
        title: "كتب المدارس غير متاحة لك بعد",
        body: "تظهر كتب مدارسك هنا بعد اعتماد ملفك التدريسي.",
      };
  }
}

function childStateNote(
  state: ShelfState,
  name: string,
): { tone: "info" | "warning"; title: string; body: string } | null {
  switch (state) {
    case "not_offered":
      return { tone: "info", title: `كتب المدارس غير متاحة لـ${name}`, body: "هذه الخدمة لطلاب قطر حاليًا." };
    case "needs_school":
      return {
        tone: "warning",
        title: `لم تُحدَّد مدرسة ${name} بعد`,
        body: `تظهر هنا كتب المدرسة وروابطها بعد اختيارها من حساب ${name}.`,
      };
    case "suggestion_pending":
      return {
        tone: "info",
        title: `مدرسة ${name} قيد المراجعة`,
        body: "نراجع اسم المدرسة المكتوب، وتظهر كتبها هنا فور اعتمادها.",
      };
    case "needs_year":
      return {
        tone: "warning",
        title: `لم يُحدَّد صف ${name} بعد`,
        body: `تظهر الآن روابط المرحلة فقط، وتظهر كتب الصف بعد اختياره من حساب ${name}.`,
      };
    case "needs_track":
      return {
        tone: "warning",
        title: `لم يُحدَّد مسار ${name} بعد`,
        body: `تظهر الآن الكتب المشتركة فقط، وتظهر كتب المسار بعد اختياره من حساب ${name}.`,
      };
    case "ready":
      return null;
  }
}

/** «رابط واحد» · «٣ روابط» — through `counted()`, never a template literal. */
export const SHELF_NOUNS = {
  links: { one: "رابط واحد", two: "رابطان", few: "روابط", many: "رابطاً", other: "رابط" },
  books: { one: "كتاب واحد", two: "كتابان", few: "كتب", many: "كتاباً", other: "كتاب" },
  items: { zero: "لا عناصر بعد", one: "عنصر واحد", two: "عنصران", few: "عناصر", many: "عنصراً", other: "عنصر" },
} as const;
