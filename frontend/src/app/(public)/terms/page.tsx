import type { Metadata } from "next";
import { LegalDocument } from "@/components/marketplace/LegalDocument";
import { DocumentIcon } from "@/components/icons";
import { freezeLimitsHint } from "@/lib/class-sessions";
import {
  attendanceBar,
  attendanceCorrectionSentence,
  cancellationWindow,
  chatLimitSentence,
  creditCeilingSentence,
  deferredLadderSentence,
  dormancyPeriod,
  offboardingSentence,
  receiptReviewSentence,
  renewalSentence,
  reviewSentence,
  stopSellingSentence,
  twoFactorSentence,
} from "@/lib/legal-terms";
import { platformIdentity } from "@/lib/platform";
import { publicPageMetadata } from "@/lib/seo";

// Canonical and `og:url` on the bare path — see `publicPageMetadata()`.
export function generateMetadata(): Promise<Metadata> {
  return publicPageMetadata({
    path: "/terms",
    title: "الشروط والأحكام",
    description: "القواعد التي تحكم استخدام المنصّة للطلاب وأولياء الأمور والمدرّسين.",
    image: "/marketplace/banner-terms.webp",
  });
}

/**
 * The terms, approved by the owner for publication on 2026-12-20.
 *
 * ⚠️ A SENTENCE THAT SAYS WHAT THE PLATFORM DOES IS A RULE `backend/` ENFORCES.
 * A clause that promises a mechanism nothing has is a promise the product
 * breaks. The exceptions are the ones a PERSON keeps, and they are worded that
 * way: a late teacher's claim is reviewed by the administration, and the ban on
 * dealing outside the platform is acted on by it — no code does either.
 *
 * ⚠️ AND NO OPERATIONAL NUMBER IS WRITTEN IN THIS FILE (2026-09-27, the
 * pre-launch audit). Every one is a `platform_settings` row an operator edits
 * from the panel, read live from `GET /api/v1/platform` and worded by
 * `lib/legal-terms.ts` — the freeze limits first (#259), then all the rest. A
 * number the API did not send drops its sentence rather than print a guess.
 *
 * ⚠️ AND WHAT IS NOT ENFORCED IS DELIBERATELY ABSENT: the exam timer is stored
 * and shown but never checked on the server, and refusing the recording
 * category blocks nothing — so neither appears here as a rule.
 */
export default async function TermsPage() {
  const identity = await platformIdentity();
  const { terms } = identity;
  /*
   * ⚠️ THE FREEZE LIMITS ARE READ, NOT WRITTEN HERE. They were «٣٠ يوماً» and
   * «فترتَي تجميد» in this file while both are `platform_settings` rows, so the
   * day an operator changed one the page promised a number `CreateFreezePeriod`
   * no longer honoured. Spelled by `freezeLimitsHint()` — the sentence the
   * teacher's freeze screen already shows — so the two can never disagree, and
   * left out whole when the API could not say.
   */
  const freezeLimits =
    identity.freezeMaxDays !== null && identity.freezeMaxPerMonth !== null
      ? { max_days: identity.freezeMaxDays, max_per_month: identity.freezeMaxPerMonth }
      : null;

  const twoFactor = twoFactorSentence(terms.twoFactorGraceDays);
  const receiptReview = receiptReviewSentence(terms.receiptReviewSlaHours);
  const creditCeiling = creditCeilingSentence(terms.maxUnredeemedCredits);
  const stopSelling = stopSellingSentence(terms.stopSellingAfterDays);
  const dormancy = dormancyPeriod(terms.dormantNoticeMonths);
  const freeWindow = cancellationWindow(terms.cancellationWindowMinutes);
  const bar = attendanceBar(terms.attendanceRequiredStayPercent);
  const correction = attendanceCorrectionSentence(terms.attendanceEditWindowHours);
  const ladder = deferredLadderSentence({
    initial: terms.deferredInitialCredits,
    increaseAfterOnTime: terms.deferredIncreaseAfterOnTime,
    increaseBy: terms.deferredIncreaseByCredits,
    max: terms.deferredMaxCredits,
    resetAfterLateDays: terms.deferredResetAfterLateDays,
  });
  const review = reviewSentence(terms.reviewMinSessions, terms.reviewPeriodDays);

  return (
    <LegalDocument
      current="terms"
      icon={DocumentIcon}
      image="/marketplace/banner-terms.webp"
      title="الشروط والأحكام"
      summary="القواعد التي تحكم استخدام المنصة للطلاب وأولياء الأمور والمدرّسين."
      updatedAt="20 ديسمبر 2026"
      platformName={identity.name}
      supportWhatsapp={identity.supportWhatsapp}
      legalName={identity.legalName}
      postalAddress={identity.postalAddress}
      contactEmail={identity.contactEmail}
    >
      <p>
        باستخدامك المنصّة توافق على هذه الشروط وعلى «سياسة الاسترجاع» و«سياسة الخصوصية». نقصد بـ«أنت»
        صاحبَ الحساب، أو وليَّ أمرِه إن كان قاصراً (أقل من 18 سنة). والأرقام المذكورة هنا هي المعمول بها
        حالياً، وقد تعدّلها إدارة المنصّة.
      </p>

      <h2>صفة المنصّة</h2>
      <p>
        تعمل منصّة <bdi>{identity.name}</bdi> كوسيط تقني يربط بين الطلاب والمدرّسين المستقلّين، ولا
        تُعدّ المنصّة مؤسسةً تعليمية مانحة للشهادات الأكاديمية المعتمدة، كما لا يترتّب على استخدامها
        علاقة عمل مباشرة بين المنصّة والمدرّسين.
      </p>
      <ul>
        <li>يعدّ كل مدرّس محتوى كورساته بنفسه ويحدّد سعرها، وهو المسؤول عن صحّته العلمية.</li>
        <li>
          تحدّد المنصّة أسعار باقات الحصص والاشتراكات. وللمدرّس أن يطلب تغيير سعر اشتراكه، وللمنصّة أن
          توافق أو ترفض.
        </li>
        <li>مراجعة المدفوعات والموافقة عليها من عمل فريق المالية في المنصّة، لا المدرّس.</li>
        <li>يُحاسَب المدرّس عن كل مقعدٍ في حصةٍ قدّمها فعلاً، والمنصّة هي التي تصرف له مستحقاته.</li>
        <li>شهادة إتمام الكورس تُثبت إتمامه على المنصّة فحسب، وليست مؤهّلاً دراسياً معتمداً.</li>
      </ul>

      <h2>حسابك</h2>
      <ul>
        <li>يسجّل الطالب ووليّ الأمر بنفسيهما. أما المدرّس فيقدّم طلب انضمام تراجعه المنصّة فتقبله أو ترفضه أو تطلب تعديله.</li>
        <li>
          من كان دون الثامنة عشرة، أو لم يذكر تاريخ ميلاده، لا يُفعَّل حسابه ولا يستطيع الدخول حتى يوافق
          وليّ أمره على معالجة بياناته. وحين يبلغ الثامنة عشرة تنتقل إليه ملكية بياناته.
        </li>
        <li>
          حساب الطالب يعمل حالياً على جهاز واحد: الدخول من جهاز جديد يُنهي الدخول على الجهاز
          السابق.
        </li>
        {twoFactor && <li>{twoFactor}</li>}
      </ul>

      <h2>الدفع</h2>
      <ul>
        <li>
          الدفع حالياً بالتحويل البنكي أو المحفظة الإلكترونية فقط، إلى الحساب المعلَن في صفحة الدفع. لا
          يوجد دفع إلكتروني مباشر بعد.
        </li>
        {receiptReview && <li>{receiptReview}</li>}
        <li>عند الموافقة يُفتح لك ما اشتريته تلقائياً: الكورس أو الحصص أو الاشتراك.</li>
        <li>عند الرفض نذكر لك السبب، ويمكنك رفع إيصال جديد على الطلب نفسه.</li>
        <li>لا تنتهي صلاحية الطلب المعلَّق من تلقاء نفسه.</li>
        <li>لا تُضاف حالياً أي ضرائب إلى الأسعار المعروضة.</li>
      </ul>

      <h2>رصيد الحصص</h2>
      <ul>
        <li>الحصة في رصيدك تساوي حصةً واحدة عند مدرّسٍ واحد في كورسٍ واحد. رصيد كل كورس منفصل ولا يُجمع مع غيره.</li>
        {creditCeiling && <li>{creditCeiling}</li>}
        {stopSelling && <li>{stopSelling}</li>}
        <li>
          لا تنتهي صلاحية رصيدك إلا إذا نصّت الباقة التي اشتريتها على مدّة.
          {dormancy && ` وإن بقي رصيدك دون حركة مدّة ${dormancy} نرسل لك تنبيهاً، ولا يسقط منه شيء.`}
        </li>
      </ul>

      <h2>الحجز والإلغاء والحضور</h2>
      <ul>
        <li>حين تحجز حصة تُحجز قيمتها من رصيدك، ولا تُخصم إلا بعد أن يقدّم المدرّس الحصة فعلاً.</li>
        {freeWindow && <li>{`الإلغاء قبل موعد الحصة بما لا يقلّ عن ${freeWindow} مجانيّ.`}</li>}
        <li>
          {freeWindow ? "من ألغى بعد ذلك" : "من ألغى متأخراً"}، أو غاب
          {bar && `، أو حضر أقل من ${bar}`}، تُخصم منه الحصة — إلا إذا قبل المدرّس
          عذره قبل انتهاء الحصة، أو أخرجه المدرّس منها، أو كان قد طلب تغيير الموعد قبل مهلة الإلغاء ولم
          يُجَب طلبه في وقتها، أو قُدِّم موعد الحصة بعد أن فاتت مهلة إلغائها.
        </li>
        <li>يمكنك طلب تأجيل الحصة إلى موعد آخر، ويسري التأجيل إذا وافق عليه المدرّس.</li>
        <li>إذا ألغى المدرّس الحصة، أو لم يحضر، أو لم يقدّمها، لا يُخصم منك شيء وتعود الحصة إلى رصيدك.</li>
        <li>
          إذا تأخّر المدرّس عن موعد الحصة أكثر من 10 دقائق، أو تغيّب عنها، فلك أن تختار بين استرداد كامل
          قيمة الحصة وحصةٍ تعويضية مجانية، على النحو المبيّن في «سياسة الاسترجاع».
        </li>
        <li>
          تُحتسب الحصص التي يلغيها المدرّس، والشكاوى التي تثبت عليه، في «درجة الثقة» الظاهرة في صفحته
          فتُخفّضها.
        </li>
        {correction && <li>{correction}</li>}
      </ul>

      <h2>فتح محتوى حصة</h2>
      <p>
        محتوى الحصة من دروس وواجبات مفتوحٌ لمن خُصمت منه الحصة. وإن فاتتك حصة يمكنك فتح محتواها
        مرةً واحدة مقابل حصةٍ من رصيدك. ويُفتح مجاناً لمن أخرجه المدرّس من الحصة، ولمن يغطّي
        اشتراكُه الكورس.
      </p>

      <h2>الدفع المؤجَّل</h2>
      <ul>
        <li>
          الأصل أن تشتري الحصص قبل حجزها. ويُسمح بالحجز على الحساب فقط إذا أتاح المدرّس ذلك لطلابه،
          ووقّعتَ «شروط الدفع المؤجَّل» في نسختها الحالية.
        </li>
        {ladder && <li>{ladder}</li>}
        <li>
          إذا تجاوزت الحدّ في كورس، يتوقّف في ذلك الكورس وحده حجزُ حصصٍ جديدة، وبعضُ الدروس المسجّلة
          عالية القيمة، ومواد المتجر المرتبطة به. ولا يُمسّ ما حجزته من قبل، ولا الدروس العادية.
        </li>
        <li>الحصة التي قُدّمت لك تُسجَّل ديناً عليك حتى لو تجاوزت الحدّ.</li>
      </ul>

      <h2>الاشتراكات</h2>
      <ul>
        <li>الاشتراك إمّا مدّة بالأيام يُحتسب يومها الأخير ضمنها، وإمّا عدد حصص يُضاف إلى رصيد الكورس.</li>
        <li>{renewalSentence(terms.renewalNoticeDays)}</li>
        <li>إن اشتريت تجديداً قبل انتهاء اشتراكك الحالي، يبدأ التجديد في اليوم التالي لانتهائه.</li>
        <li>
          إذا جمّد المدرّس الحصص في فترة ما، يُمدَّد اشتراكك بعدد أيام التجميد.
          {freezeLimits && ` ${freezeLimitsHint(freezeLimits)}`}
        </li>
        {/*
          ⚠️ THE OWNER'S RULE OF 2026-09-27: a cancellation refunds only what
          was not used — pro-rata by unused days for a duration plan, by unused
          sessions for a session-count plan. It replaced «ردّ المبلغ كاملاً بلا
          تقسيط على الأيام».
        */}
        <li>
          إلغاء الاشتراك تتولّاه المنصّة، ويُغلق الوصول ويُردّ لك الجزء غير المستعمل منه فقط: في
          اشتراك المدّة بنسبة الأيام المتبقّية منه، وفي اشتراك عدد الحصص بعدد الحصص التي لم تُقدَّم لك
          بعد. أما الحصص التي قُدِّمت لك فلا يُردّ ثمنها، إلا في حالة تأخّر المدرّس المبيّنة أعلاه. وإن كنت قد اشتريت تجديداً، يبدأ التجديد من
          يوم الإلغاء.
        </li>
      </ul>

      <h2>الكورسات والشهادات والاختبارات</h2>
      <ul>
        <li>الكورس الذي اشتريته لا تنتهي صلاحيته، ولا يُغلق عنك بعد إتمامه.</li>
        <li>ما فتحه لك اشتراكٌ يُغلق حين ينتهي الاشتراك. وإذا رُدّ ثمن كورس يُلغى تسجيلك فيه.</li>
        <li>
          تصدر الشهادة مرةً واحدة عند إتمام الكورس. ويمكن لأي جهة التحقّق منها برقمها، فترى اسمك واسم
          الكورس والمدرّس وتاريخ الإصدار.
        </li>
        <li>عدد محاولات كل اختبار يحدّده المدرّس، ولا يمكن تجاوزه. والتدريب لا يُحسب من المحاولات.</li>
      </ul>

      <h2>الالتزام بالمنهج والآداب العامة</h2>
      <ul>
        <li>يلتزم المدرّس بتقديم المحتوى العلمي المتّفق عليه باحترافية، وفي المواعيد المعلنة.</li>
        <li>
          يلتزم الجميع، مدرّسين وطلاباً وأولياء أمور، بالاحترام المتبادل والآداب العامة في الحصص
          والمحادثات. ويُحظر السبّ والتحرّش والتنمّر ونشر ما يخالف القانون أو الآداب.
        </li>
        <li>للمنصّة أن تُخفي المحتوى المخالف، وأن توقف حساب من يخالف هذه الالتزامات.</li>
      </ul>

      <h2>حظر التعامل خارج المنصّة</h2>
      <ul>
        <li>
          يُحظر تماماً على المدرّس والطالب ووليّ أمره تبادلُ أرقام الهواتف أو حسابات التواصل الشخصي، أو
          الاتفاقُ على حصص مدفوعة خارج المنصّة.
        </li>
        <li>للمنصّة عند ثبوت المخالفة أن توقف حساب المخالف فوراً.</li>
        <li>
          وإذا كان المخالف مدرّساً، فللمنصّة كذلك أن تصادر مستحقاته المعلّقة لديها تعويضاً عن الإخلال
          بالعقد، في الحدود التي يجيزها القانون.
        </li>
        <li>لا يشمل هذا الحظر التواصلَ مع دعم المنصّة عبر قنواته المعلنة.</li>
      </ul>

      <h2>الحصص المباشرة وتسجيلاتها</h2>
      <ul>
        <li>
          تُسجَّل كل حصة مباشرة تلقائياً. وتحتفظ المنصّة بحق هذا التسجيل لأغراض الجودة وحلّ النزاعات،
          ولإتاحة الحصة لطلابها، مع الحفاظ على خصوصية البيانات وفق «سياسة الخصوصية».
        </li>
        <li>كاميرا الطالب وميكروفونه مغلقان عند دخوله حتى يفتحهما بنفسه.</li>
        <li>للمدرّس أن يكتم صوت طالب، وأن يُنزل الأيدي المرفوعة، وأن يقفل النقاش في محادثة الحصة.</li>
        <li>
          وللمدرّس أن «يُخرج» طالباً من الحصة: ينقطع عنه البثّ وتُقفل عليه الكتابة في محادثة تلك الحصة
          وحدها، ويبقى مقعده. ولا تُخصم منه الحصة، ويُفتح له محتواها مجاناً، ويمكن للمدرّس إعادته.
        </li>
        <li>
          يشاهد التسجيلَ من خُصمت منه الحصة أو فتح محتواها. لا نتيح تنزيله، وعلى كل تشغيل اسمُ المشاهد
          وجزءٌ من رقم هاتفه.
        </li>
      </ul>

      <h2>المحادثات والتقييمات</h2>
      <ul>
        <li>
          للمدرّس في كورساته أن يُخفي الرسائل، وأن يمنع أحداً من الكتابة مؤقتاً أو دائماً، وأن يحظر
          كلمات بعينها. وكل إجراءٍ من هذا يُسجَّل ولا يُحذف سجلّه.
        </li>
        <li>{chatLimitSentence(terms.chatMaxMessagesPerMinute)}</li>
        {review && <li>{review}</li>}
      </ul>

      <h2>إذا غادر المدرّس المنصّة</h2>
      <p>{offboardingSentence(terms.offboardingNoticeDays)}</p>

      <h2>تغيير هذه الشروط</h2>
      <p>للمنصّة أن تعدّل هذه الشروط، ويُنشر التعديل في هذه الصفحة مع تاريخ آخر تحديث.</p>
      <p>
        لـ«شروط الدفع المؤجَّل» ولـ«سياسة الخصوصية» رقمُ نسخة. حين ننشر نسخةً جديدة نطلب موافقتك عليها
        من جديد في صفحة الدفع، ويتوقّف الدفع المؤجَّل حتى توافق. ولا يمنعك ذلك من الدخول إلى حسابك.
      </p>

      <h2>القانون الواجب التطبيق</h2>
      <p>
        تخضع هذه الشروط والأحكام وتُفسَّر وفقاً لقوانين جمهورية مصر العربية، وتختصّ المحاكم المصرية
        بالفصل في أي نزاع ينشأ عنها.
      </p>
    </LegalDocument>
  );
}
