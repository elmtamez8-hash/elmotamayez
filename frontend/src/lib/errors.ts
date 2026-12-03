import { ApiError } from "./api";

/**
 * The Arabic message a user sees when a request fails.
 *
 * Deliberately keyed on the HTTP status, not on the response text. Validation
 * messages (422) are translated at their source in `backend/lang/ar/` and are
 * already Arabic — this function never touches them; forms route 422 through
 * `fieldErrors()` so each message lands under the field it belongs to.
 *
 * Everything else gets a message from this table. The raw `err.message` never
 * reaches the screen (FR-017): it is a developer string, sometimes an exception
 * class name, and always English.
 */

// Exported so `Alert` can attach the link to the screen that clears it.
export const TWO_FACTOR_REQUIRED_MESSAGE =
  "انتهت مهلة تفعيل التحقق بخطوتين. فعّله من إعدادات الأمان لمتابعة هذه العملية.";

const BY_STATUS: Record<number, string> = {
  401: "انتهت جلستك. سجّل الدخول من جديد.",
  403: "لا تملك صلاحية لهذا الإجراء.",
  404: "العنصر المطلوب غير موجود أو حُذف.",
  409: "تعذّر إتمام العملية — تغيّرت الحالة. حدّث الصفحة وأعد المحاولة.",
  413: "الملف أكبر من الحدّ المسموح.",
  419: "انتهت صلاحية الطلب. أعد المحاولة.",
  429: "محاولات كثيرة في وقت قصير. انتظر قليلاً ثم أعد المحاولة.",
};

/**
 * Refusals specific enough that the generic status message would mislead.
 *
 * Keyed on a `code` the server sends, never on its message text: matching on
 * wording breaks the day someone improves the wording. Only codes listed here
 * are trusted, so a framework default in English can never reach the screen
 * through this door.
 */
const BY_CODE: Record<string, string> = {
  asset_not_ready: "الفيديو قيد التجهيز. حاول بعد قليل.",
  /*
    ⛔ «ليس لك» ليست «غير موجود»، والـ٤٠٤ كان يقول الثانية عن الأولى.

    البابُ يردُّ ٤٠٤ عن درسٍ لا تسجيلَ للقارئِ فيه — وهذا صحيح: أنَّ درساً بعينِه
    موجودٌ عند هذا المعرّفِ هو نفسُه معلومة. لكنَّ `BY_STATUS[404]` كان يطبعُ
    «العنصر المطلوب غير موجود أو حُذف»، فقيلَ لمالكِ المنصّةِ إنَّ المحتوى
    **حُذِف** بينما هو قائمٌ ولا يخصُّه. بلاغُ ٢٠٢٦-٠٩-١٦، ومعه أخوه تحته.

    والرمزُ هو الآليّةُ لا النصّ: الخادمُ يُرسِلُ الجملةَ كذلك، وهذا الملفُّ
    لا يثقُ بنصِّ ٤٠٤ أبداً — ٤٠٤ الإطاريُّ إنجليزيٌّ ولا يصلحُ لشاشة.
  */
  not_enrolled: "هذا الدرس ليس ضمن كورساتك — يُفتح لمن سجّل في الكورس.",
  // والشقُّ الثاني من البلاغِ نفسِه: المالكُ يحملُ صلاحيّةَ كشفِ التسوية
  // بـ`Gate::before` ولا يحملُ ملفَّ تدريس، فقيلَ له إنَّ كشفَه حُذِف.
  no_teacher_profile:
    "لا يوجد كشف تسوية لهذا الحساب — الكشف لمن له ملفُّ تدريس على المنصّة.",
  /*
    Spec 013 — a minor's account opens only when a guardian consents, and the
    sign-in refuses before minting anything. Without this entry it fell through to
    `BY_STATUS[403]`, «لا تملك صلاحية», which tells a child they did something
    wrong rather than who has to act.
  */
  pending_guardian_consent:
    "حسابك بانتظار موافقة وليّ أمرك على معالجة بياناتك. يصله الطلب في صفحة «المرتبطون»، وتستطيع الدخول فور موافقته.",
  two_factor_required: TWO_FACTOR_REQUIRED_MESSAGE,
  // An excuse after the charge takes the hour out of the session teacher's pay,
  // so only that teacher or the platform may accept it.
  reversal_not_yours:
    "ردّ الحصة بعد احتسابها يُخصم من أجر مدرّسها، فيقرّره المدرّس نفسه أو إدارة المنصّة.",
  // Deliberately vague about WHY, because the server is: no seat, outside the
  // window and already closed all answer identically, so a message naming one
  // of them would leak what the API refused to say (FR-015).
  session_not_joinable:
    "لا يمكنك دخول هذه الحصة الآن. تأكّد من حجز مقعدك ومن أن موعدها قد حان.",
  // A classified file held back for an unpaid balance (FR-042). Without an entry
  // here a 402 falls through to "حدث خطأ غير متوقّع" — a dead end on the one
  // refusal the student can clear themselves in a minute.
  //
  // The exact number is deliberately not repeated: the server sends
  // `credits_needed` for a screen that wants to show it, and a count hardcoded
  // in this table would be wrong for every case. `/billing` states it per course
  // and is where the payment happens anyway.
  // Spec 012. The teacher has not switched the adaptive path on. It is not a
  // permission the student can earn and not a mistake they made, so the sentence
  // names the one person who can change it — without an entry here a 403 falls
  // through to «ليس لديك صلاحية», which reads as an accusation.
  /*
    ⚠️ IT NAMES NO FEATURE, AND THAT IS DELIBERATE SINCE US3 STARTED SENDING THE
    SAME CODE. One code carries one sentence, so a message naming «التدريب
    التكيّفي» would have appeared over a refused STUDY ROOM — a screen telling the
    student about something they were not doing. The fix is a wording true of
    both, never a second code invented for one message.
  */
  feature_off: "لم يُفعِّل هذا المدرّس هذه الميزة بعد. جرّب مدرّساً آخر أو «درّب نفسك».",
  // Spec 012 · US3. Closure is derived from the clock, so this arrives without a
  // job having run — and it is final: nothing reopens a room.
  room_closed: "انتهى وقت هذه الغرفة. اطلب من صاحبها أن يفتح غرفةً جديدة.",
  room_full: "اكتمل عدد المشاركين في هذه الغرفة. اطلب غرفةً أخرى أو افتح واحدةً بنفسك.",
  /*
    ⚠️ VAGUE ON PURPOSE, EXACTLY AS THE SERVER IS. FR-017 refuses whoever cannot
    reach EVERY question the room froze, and naming the exam or the course would
    turn the refusal into an oracle over another student's bank — which is the
    very thing `PracticePool` exists to prevent.
  */
  not_eligible: "لا يمكنك الانضمام إلى هذه الغرفة. أسئلتها ليست ضمن ما تدرسه الآن.",
  access_withheld:
    "هذا الملف موقوف حتى سداد رصيد الكورس. حصصك ودروسك العادية لا تتأثّر، ويُفتح فور اعتماد الدفع من صفحة الأرصدة.",
};

const SERVER = "حدث خطأ لدينا. أعد المحاولة بعد قليل، وإن تكرّر فتواصل مع الدعم.";
const OFFLINE = "تعذّر الاتصال. تحقّق من اتصالك بالإنترنت.";

/** Exported so `errorMessage()` can tell "nothing matched" from a real message. */
export const UNKNOWN_MESSAGE = "حدث خطأ غير متوقّع. أعد المحاولة.";
const UNKNOWN = UNKNOWN_MESSAGE;

export function userMessage(err: unknown): string {
  if (err instanceof ApiError) {
    const coded = BY_CODE[errorCode(err.body) ?? ""];
    if (coded) return coded;

    // 422 arrives here only when a caller did not split field errors out. The
    // body message is already Arabic in that case, so passing it through is
    // right — this is not the English-leak path.
    if (err.status === 422) return err.message;

    const known = BY_STATUS[err.status];
    if (known) return known;
    if (err.status >= 500) return SERVER;
  }

  // fetch() rejects with a TypeError when the network is down or the host is
  // unreachable — the single most common failure in local development, and the
  // one whose native message ("Failed to fetch") is least useful to a student.
  if (err instanceof TypeError) return OFFLINE;

  // Kept out of the UI, kept in the console: the developer still needs it.
  if (err instanceof Error) console.error("[api]", err);

  return UNKNOWN;
}

/**
 * The machine code a coded refusal carries beside its sentence.
 *
 * ⚠️ EXPORTED SO A SCREEN CAN SWITCH ON IT WITHOUT READING ARABIC PROSE. The
 * group picker greys one card for `cohort_full` and sends the reader to the
 * transfer form for `already_member`; a client that matched on the message text
 * would break the first time somebody improved the wording.
 */
export function errorCode(body: unknown): string | null {
  if (typeof body === "object" && body !== null && "code" in body) {
    const code = (body as { code: unknown }).code;
    if (typeof code === "string") return code;
  }

  return null;
}
