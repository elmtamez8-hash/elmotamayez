import { api } from "./api";

/**
 * Notification types and channels as the API describes them.
 *
 * Arabic labels come from the server, not a table here: the type list grows with
 * every later phase, and a second copy of the wording would be stale the day 005
 * adds attendance alerts.
 */

export type NotificationChannel = {
  key: string;
  label: string;
};

export type NotificationTypeMeta = {
  key: string;
  label: string;
  default_channels: string[];
  is_mandatory: boolean;
  targets_guardians: boolean;
};

export type NotificationItem = {
  uuid: string;
  type: string;
  type_label: string;
  /**
   * The SUBJECT this row belongs to, named by the server.
   *
   * ⚠️ NOT DERIVED HERE. The map from forty-eight types to seven subjects lives
   * on the server; a copy in the browser goes stale the day a type is re-filed,
   * silently, because a row with the wrong icon still renders. Null for a type
   * nobody has classified — it still arrives and still reads, it just belongs to
   * no tab.
   */
  category: { key: string; label: string } | null;
  title: string;
  body: string;
  action_url: string | null;
  subject: { uuid: string; name: string } | null;
  workspace: { uuid: string; name: string } | null;
  read_at: string | null;
  created_at: string | null;
};

/**
 * One tab of the notification centre.
 *
 * ⚠️ THE SERVER DECIDES WHICH SUBJECTS EXIST FOR THIS READER. A student receives
 * no settlement notice and a teacher no guardian-consent request, so a fixed row
 * of seven tabs would show each of them a control that empties the page. And the
 * COUNT is the point rather than the hiding: without it the tabs are seven
 * guesses, with it the page says where the unread sixty-four actually are before
 * the reader presses anything.
 */
export type NotificationCategory = {
  key: string;
  label: string;
  unread: number;
  total: number;
};

export type NotificationPage = {
  data: NotificationItem[];
  meta: {
    current_page: number;
    last_page: number;
    total: number;
    unread_count: number;
    /** Describes the WHOLE feed, not the tab being read. */
    categories: NotificationCategory[];
  };
};

export type NotificationPreference = {
  type: string;
  channels: string[];
  digest_window_minutes: number | null;
};

export type GuardianRelation = {
  uuid: string;
  relation_type: "parent" | "guardian";
  relation_type_label: string;
  status: "pending" | "active" | "revoked";
  status_label: string;
  student_name: string;
  student_age: number | null;
  student_grade_level_slug: string | null;
  // Sent since spec 022 and absent from this type until 030 — the other copy of
  // this payload (`ChildLink` in lib/types.ts) has had them the whole time, which
  // is how one type drifting from the wire stayed invisible.
  student_school_year_slug: string | null;
  student_school_year_name: string | null;
  student_has_account: boolean;
  /*
   * Spec 030 — WHICH SIDE IS READING, decided by the server.
   *
   * `null` is a real value, not an oversight: a teacher may read a student's
   * guardians through an active enrolment in their own workspace, and a teacher is
   * neither side of the relation.
   */
  viewer_side: "guardian" | "student" | null;
  /*
   * ⚠️ THE BUTTON AND THE DOOR READ ONE PREDICATE. Re-deriving «pending, and I am
   * not the one who asked» in TypeScript is the two-spellings defect `cohort_gate`
   * and `BookingEligibility` each paid for — and the server's copy also knows that
   * a link created before this feature existed can be settled by nobody.
   */
  can_decide: boolean;
  accepted_at: string | null;
  /**
   * Present ONLY on a row the reader is the guardian of — a teacher reading a
   * student's guardians, or a student reading their own, never sees it. It is
   * what every child-scoped screen sends as `?student=`.
   */
  student_uuid?: string;
  /*
   * Spec 013 — the child's account is waiting for THIS reader's consent to the
   * processing of their data, and this reader can give it (an active link
   * carrying `data_rights`). Decided by the server because it needs the child's
   * account status, which nothing else on the row carries. Until a guardian acts
   * on it the child cannot sign in at all.
   */
  student_awaiting_consent?: boolean;
  guardian?: { uuid: string; name: string };
  permissions: { key: string; label: string }[];
  revoked_at: string | null;
  created_at: string | null;
};

/** The event every unread-count reader listens for. */
export const NOTIFICATIONS_CHANGED = "notifications:changed";

function announceRead<T>(result: T): T {
  if (typeof window !== "undefined") {
    window.dispatchEvent(new CustomEvent(NOTIFICATIONS_CHANGED));
  }

  return result;
}

export const notifications = {
  list: (
    params: { page?: number; unread?: boolean; workspace?: string; category?: string } = {},
  ) => {
    const query = new URLSearchParams();
    if (params.page) query.set("page", String(params.page));
    if (params.unread) query.set("unread", "1");
    if (params.workspace) query.set("workspace", params.workspace);
    // A SUBJECT, not a type. Forty-eight types is a second list to read; the
    // reader wants «which of these is about my money and which about my
    // lessons». An unknown value empties the feed rather than widening it.
    if (params.category) query.set("category", params.category);

    const suffix = query.toString();
    return api.get<NotificationPage>(`/notifications${suffix ? `?${suffix}` : ""}`);
  },
  unreadCount: () => api.get<{ unread_count: number }>("/notifications/unread-count"),

  /*
   * ⚠️ THE ANNOUNCEMENT LIVES HERE, NOT IN THE SCREEN THAT PRESSED THE BUTTON.
   * The notifications page kept its own `unread` and the header bell kept its
   * own `count`, and neither told the other — so marking everything read left the
   * badge showing the old number until the sixty-second poll came round or the
   * reader pressed refresh. Announcing it from the request layer means every
   * caller is covered, including the ones written after this line.
   *
   * ⚠️ AND IT ANNOUNCES «GO AND ASK» RATHER THAN CARRYING THE NUMBER. The
   * response holds a fresh count, but a listener that trusted it would drift the
   * moment two tabs are open — the server is the source, exactly as it is for the
   * chat, and the socket and this event are both only ways of learning to look.
   */
  markRead: (uuid: string) =>
    api.post<{ unread_count: number }>(`/notifications/${uuid}/read`).then(announceRead),
  markAllRead: () =>
    api.post<{ unread_count: number }>("/notifications/read-all").then(announceRead),

  types: () =>
    api.get<{ channels: NotificationChannel[]; types: NotificationTypeMeta[] }>(
      "/notifications/types",
    ),
  preferences: () => api.get<{ preferences: NotificationPreference[] }>("/notifications/preferences"),
  updatePreferences: (preferences: NotificationPreference[]) =>
    api.put<{ preferences: NotificationPreference[] }>("/notifications/preferences", {
      preferences,
    }),
  updateQuietHours: (data: {
    quiet_hours_start: string | null;
    quiet_hours_end: string | null;
    timezone: string | null;
  }) => api.put<typeof data>("/notifications/quiet-hours", data),
};

/**
 * Proving a contact detail belongs to this account (spec 020).
 *
 * The code is never in either response: it travels over the channel being
 * verified, which is the entire point — a channel that echoes it back over HTTP
 * has verified nothing.
 */
export const contactVerification = {
  request: (channel: string, contactValue: string) =>
    api.post<{ uuid: string; expires_at: string | null }>("/contact-verifications", {
      channel,
      contact_value: contactValue,
    }),
  confirm: (uuid: string, code: string) =>
    api.post<{ uuid: string; channel: string; verified_at: string | null }>(
      `/contact-verifications/${uuid}/confirm`,
      { code },
    ),
};

/**
 * What a guardian's row is headed with.
 *
 * A child linked by CODE is stored with an empty name until they accept: the
 * server fills it from their account at that moment and never before, so the
 * guardian learns nothing about whoever the code belongs to. An empty name is
 * therefore a request still waiting on the child (or one they declined), never
 * a blank to print.
 */
export function childLinkName(name: string, status: string): string {
  if (name.trim() !== "") return name;

  return status === "pending" ? "طلب ربط بانتظار موافقة الطالب" : "طلب ربط لم يكتمل";
}

export const family = {
  list: () => api.get<{ data: GuardianRelation[] }>("/family/relations"),
  add: (data: {
    // Only for a child with NO account. With `student_uuid` the code is all
    // that is sent: the server fills the rest from the account on acceptance.
    student_name?: string;
    age?: number | null;
    // `school_year_slug`, the key `LinkGuardianRequest` reads — this type said
    // `grade_level_slug`, which the server has never accepted.
    school_year_slug?: string | null;
    /*
     * A child who ALREADY HAS AN ACCOUNT: the code their own `/family` screen
     * shows them. The row is written `pending` and grants nothing until the
     * child accepts it. Omit it — never send `""` — for a child with no account:
     * the `uuid` rule refuses an empty string with a 422 nobody can act on.
     */
    student_uuid?: string;
    relation_type: "parent" | "guardian";
    permissions: string[];
  }) => api.post<GuardianRelation>("/family/relations", data),
  updatePermissions: (uuid: string, permissions: string[]) =>
    api.patch<GuardianRelation>(`/family/relations/${uuid}`, { permissions }),
  /*
   * Spec 030 — the party who did not ask settles the link.
   *
   * ⚠️ TYPED AS THE BARE RESOURCE, NEVER `{ data: … }`. `api.ts` re-wraps a bare
   * ARRAY into `{ data }`, and only an array; a single resource passes through
   * untouched, so a `{ data: … }` type here reads `undefined` with no error at
   * all. `AddChildForm` has that exact bug on the POST beside it.
   *
   * Rejecting is `revoke()` below — `RevokeRelation` neither deletes nor
   * re-stamps and its policy admits both parties, so no second endpoint exists.
   */
  accept: (uuid: string) => api.post<GuardianRelation>(`/family/relations/${uuid}/accept`, {}),
  revoke: (uuid: string) => api.delete<GuardianRelation>(`/family/relations/${uuid}`),
};

/** The seven permissions a guardian relation can carry, matching the backend enum. */
export const GUARDIAN_PERMISSIONS: { key: string; label: string }[] = [
  { key: "attendance", label: "الحضور والغياب" },
  { key: "payments", label: "المدفوعات والمستحقّات" },
  { key: "schedule", label: "المواعيد والحصص" },
  { key: "results", label: "النتائج والدرجات" },
  { key: "academic_warnings", label: "الإنذارات الأكاديمية" },
  /*
   * ⚠️ THE SIXTH, ADDED BY SPEC 013 — and without it a guardian could not consent
   * to the processing of their own child's data unless they had also been granted
   * authority over the MONEY. `RecordTermsConsent` asked for `payments` because it
   * was the closest value that existed, which made 013's own rule ("an authorised
   * guardian grants, an unauthorised one does not") impossible to state: there was
   * nothing to be authorised FOR.
   *
   * It is also what a data-rights request is checked against — deliberately NOT
   * `relations.view.student`, which every teacher and assistant holds and which
   * would be a cross-workspace export of a child's entire record.
   */
  { key: "data_rights", label: "الموافقة على معالجة البيانات وطلب حقوقها" },
  /*
   * The seventh (2026-09-28): writing to the child's teachers in the child's own
   * private conversation, and reading it. Granted to every accepted relation on
   * deploy — see `GuardianPermission::Messages` — and removable here.
   */
  { key: "messages", label: "مراسلة المدرّسين باسم الطالب" },
  /*
   * The eighth (spec 041 · US6, 2026-12-15): the child's school books and links
   * — «كتب أبنائي». Granted to every active relation on deploy — see
   * `GuardianPermission::Books` — and removable here.
   */
  { key: "books", label: "الكتب" },
];
