import type { Metadata } from "next";
import { LegalDocument } from "@/components/marketplace/LegalDocument";
import { RefundIcon } from "@/components/icons";
import {
  attendanceBar,
  cancellationWindow,
  dormancyPeriod,
  storeRefundSentence,
} from "@/lib/legal-terms";
import { platformIdentity } from "@/lib/platform";
import { publicPageMetadata } from "@/lib/seo";

// Canonical and `og:url` on the bare path — see `publicPageMetadata()`.
export function generateMetadata(): Promise<Metadata> {
  return publicPageMetadata({
    path: "/refunds",
    title: "سياسة الاسترجاع",
    description: "متى يحقّ لك استرداد قيمة حصة أو كورس، وكيف تُقدَّم الطلبات.",
    image: "/marketplace/banner-refunds.webp",
  });
}

/**
 * The refund policy, approved by the owner for publication on 2026-12-20.
 *
 * ⚠️ THERE IS NO AUTOMATIC REFUND ANYWHERE IN THIS PRODUCT, and the page says so
 * first. Every reversal is a platform officer's button in `/admin` that RECORDS
 * money returned outside the platform — `ManualTransferProvider::supportsRefund()`
 * is false. The one flow a buyer starts themselves is the store's, and it ends
 * in `refund_due` until an officer marks the transfer made.
 *
 * ⚠️ THE «10 دقائق» CLAUSE IS KEPT BY A PERSON. Nothing measures a late teacher:
 * a session they arrived late to and then taught is charged like any other, so
 * the page says the student reports it and the administration reviews it.
 *
 * ⚠️ AND NO PROCESSING TIME IS PROMISED, because nothing enforces one.
 *
 * ⚠️ AND NO OPERATIONAL NUMBER IS WRITTEN HERE — the same rule as `/terms`:
 * each is a `platform_settings` row read live from `GET /api/v1/platform`, and
 * a number the API did not send drops its sentence.
 */
export default async function RefundsPage() {
  const identity = await platformIdentity();
  const { terms } = identity;
  const freeWindow = cancellationWindow(terms.cancellationWindowMinutes);
  const bar = attendanceBar(terms.attendanceRequiredStayPercent);
  const dormancy = dormancyPeriod(terms.dormantNoticeMonths);
  const storeRefund = storeRefundSentence(terms.storeRefundWindowHours);

  return (
    <LegalDocument
      current="refunds"
      icon={RefundIcon}
      image="/marketplace/banner-refunds.webp"
      title="سياسة الاسترجاع"
      summary="متى يحقّ لك استرداد قيمة حصة أو كورس، وكيف تُقدَّم الطلبات."
      updatedAt="20 ديسمبر 2026"
      platformName={identity.name}
      supportWhatsapp={identity.supportWhatsapp}
      legalName={identity.legalName}
      postalAddress={identity.postalAddress}
      contactEmail={identity.contactEmail}
    >
      <p>
        توضّح هذه السياسة متى يحقّ لك استرداد ما دفعته، وهي جزء من «الشروط والأحكام». الدفع على المنصّة
        حالياً بالتحويل، فالاسترداد كذلك: تراجع إدارة المنصّة كل حالةٍ بنفسها، وتردّ المبلغ بتحويلٍ
        إليك، ثم تسجّله على طلبك. ولا يوجد استردادٌ ماليّ تلقائيّ. والأرقام المذكورة هنا هي المعمول بها
        حالياً.
      </p>

      <h2>كيف تطلب استرداداً</h2>
      <p>
        تواصل مع الدعم واذكر رقم طلبك وسببه. مشتريات المتجر وحدها لها زرُّ طلب استرداد في صفحة
        مشترياتك، بالشروط المذكورة أدناه.
      </p>

      <h2>إلغاء الطالب للحصة</h2>
      <ul>
        {freeWindow && (
          <li>{`يحقّ لك إلغاء الحصة مجاناً قبل موعدها بما لا يقلّ عن ${freeWindow}، فتعود إلى رصيدك.`}</li>
        )}
        <li>ولك بدلاً من الإلغاء أن تطلب تأجيلها إلى موعد آخر، ويسري التأجيل إذا وافق عليه المدرّس.</li>
        <li>
          عند الإلغاء المتأخر، أو الغياب دون عذر{bar && `، أو حضور أقل من ${bar}`}، تُحتسب الحصة
          مكتملة ولا يُستردّ مبلغها.
        </li>
        <li>
          لا تُخصم الحصة إذا قبل المدرّس عذرك قبل انتهائها، أو أخرجك منها. وإذا صُحّح حضورك إلى «معذور»
          بعد الخصم، تعود الحصة إلى رصيدك.
        </li>
      </ul>

      <h2>إلغاء المدرّس أو غيابه أو تأخّره</h2>
      <ul>
        <li>إذا ألغى المدرّس الحصة، أو لم يحضر، أو لم يقدّمها، تعود الحصة إلى رصيدك دون أن تطلب.</li>
        <li>
          إذا تأخّر المدرّس عن موعد الحصة أكثر من 10 دقائق، أو تغيّب عنها، فلك أن تختار أحد أمرين:
          استرداد كامل قيمة الحصة، أو حصة تعويضية مجانية.
        </li>
        <li>
          في حالة التأخّر أبلغ الدعم باسم الكورس وموعد الحصة، فتراجع الإدارة سجلّ الحصة. وإذا ثبت
          التأخّر نُفّذ اختيارك فوراً، حتى لو كانت الحصة قد خُصمت.
        </li>
        <li>تُحتسب الحصص التي يلغيها المدرّس، والشكاوى التي تثبت عليه، في «درجة الثقة» فتُخفّضها.</li>
      </ul>

      <h2>الكورسات</h2>
      <p>
        إذا ردّت المنصّة ثمن كورس، يُلغى تسجيلك فيه ويُغلق محتواه عنك. ولا يُردّ جزءٌ من ثمن كورس: إمّا
        الطلب كلّه وإمّا لا شيء.
      </p>

      <h2>رصيد الحصص</h2>
      <ul>
        <li>يُردّ من الشحنة ما لم تستهلكه منها فقط. الحصص التي حضرتها أو خُصمت منك تبقى مخصومة.</li>
        <li>تُلغى الحجوزات القادمة التي كانت ممولةً من تلك الحصص.</li>
        <li>
          الرصيد الذي لا يتحرّك لا يسقط؛
          {dormancy ? ` نرسل لك تنبيهاً بعد ${dormancy}، ` : " "}
          وإن أردت استرداده فتواصل مع الدعم.
        </li>
      </ul>

      <h2>الاشتراكات</h2>
      {/* The owner's rule of 2026-09-27 — the same words as `/terms`. */}
      <ul>
        <li>إلغاء الاشتراك تتولّاه المنصّة، ويُغلق الوصول عند الإلغاء.</li>
        <li>
          يُردّ لك الجزء غير المستعمل من الاشتراك فقط: في اشتراك المدّة بنسبة الأيام المتبقّية منه،
          وفي اشتراك عدد الحصص بعدد الحصص التي لم تُقدَّم لك بعد.
        </li>
        <li>الحصص التي قُدِّمت لك لا يُردّ ثمنها، إلا في حالة تأخّر المدرّس المبيّنة أعلاه.</li>
        <li>إن كنت قد اشتريت تجديداً، يبدأ التجديد من يوم الإلغاء.</li>
        <li>لا يتجدّد أي اشتراك تلقائياً، فلا حاجة لإلغاء شيءٍ إن لم تُرد مدّةً أخرى.</li>
      </ul>

      <h2>المتجر</h2>
      <ul>
        {storeRefund && <li>{storeRefund}</li>}
        <li>إن نفد المخزون بعد دفعك، يصير طلبك مستحقَّ الردّ تلقائياً ونُبلغك بذلك.</li>
        <li>يبقى الطلب «مستحقّ الردّ» حتى تحوّل إليك الإدارةُ المبلغ فعلاً، ثم يُغلق.</li>
      </ul>

      <h2>القانون الواجب التطبيق</h2>
      <p>
        تخضع هذه السياسة وتُفسَّر وفقاً لقوانين جمهورية مصر العربية، وتختصّ المحاكم المصرية بالفصل في أي
        نزاع ينشأ عنها.
      </p>
    </LegalDocument>
  );
}
