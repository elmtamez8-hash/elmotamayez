# Implementation Plan: رصيد الحصص بنوعه

**Branch**: `security/typed-credits` | **Date**: 2026-12-23 | **Spec**: [spec.md](./spec.md)

## Summary

النوع على **صف الرصيد** (`credit_balances.session_type`)، لا على الدفعة. للطالب في الكورس حتى ثلاثة صفوف: `any` (كل ما سبق الإطلاق) و`individual` و`group`. كل صف يحتفظ بقواعد اليوم كما هي: دفعاته، مجمّده، دينه، انتهاؤه، وفحصه الليلي.

## القرارات

**D1. صف لكل نوع، لا نوع لكل دفعة.** النوع على الدفعة يجعل الدين والمجمّد وفتح الدفعة والانتهاء والاسترداد والفحص الليلي كلها تحسب من جديد بنوعين داخل عدّاد واحد. النوع على الصف يُبقي `sum(lots) = max(remaining, 0)` و`remaining = purchased − consumed` و`held = عدد المجمّد` صحيحة لكل صف بلا تعديل.

**D2. العمود `session_type` نص غير قابل للفراغ، افتراضيه `any`.** الفهرس الفريد يصير `(student_credit_account_id, course_id, session_type)`. لا `NULL`: الفهرس الفريد لا يعضّ عليه. الترحيل: إضافة العمود، ثم الفهرس الجديد، ثم إسقاط القديم.

**D3. اختيار الصف عند الحجز.** داخل معاملة الحجز، وبعد قفل صفوف الطالب في الكورس (`UPDATE … SET id = id`): صف النوع إن كان فيه متاح موجب، ثم `any` إن كان فيه متاح موجب، ثم صف النوع بالآجل إن سمح الحد. الادعاء نفسه يبقى الجملة الشرطية القائمة في `PlaceCreditHold`.

**D4. الخصم من صف المقعد.** `ChargeSessionSeats` يخصم من صف التجميد المفتوح لهذا المقعد. بلا تجميد: صف النوع. تكرار الخصم محمي اليوم بمفتاح يبدأ برقم الصف، فاختيار الصف يجب ألا يتغير بين محاولتين: إن وُجد قيد `class_session` لهذه الحصة على أي صف للطالب فهو المرجع.

**D5. الرد** يقرأ `charge->balance`، فيعود بنوعه وبتاريخ دفعته بلا تعديل.

**D6. حد واحد للآجل (FR-008).** الحد يُكتب على كل صفوف الطالب في الكورس معاً، ويولد به أي صف جديد. شرط الحجز بالآجل: مجموع الدين والمجمّد غير المموّل عبر الصفوف لا يتجاوز الحد، ويُقرأ تحت قفل D3. التقييم الليلي (`EvaluateCreditLimit`) يُسأل مرة لكل طالب وكورس: متأخر إن تأخر أي صف.

**D7. الدين القديم على `any`.** شراء أي نوع يسدّده أولاً بحركتين في معاملة واحدة: إضافة الشراء إلى صف النوع، ثم نقل بقدر الدين من صف النوع إلى `any`. نوع حركة النقل جديد، ومصدرها رقم الطلب. بغير ذلك لا يستطيع مدين قديم أن يسدّد أبداً، لأن كل شراء بعد الإطلاق له نوع.

**D8. لا قيمة افتراضية.** `CreditAccounts::balanceFor()` و`existingBalanceFor()` و`existingBalanceInCourse()` تطلب النوع صراحةً. phpstan يكشف كل نداء ناسٍ.

**D9. الإيقاف بنوع الحصة.** `refusalFor()` يستقبل `sessionType` اليوم. بنوع: متاح النوع أو `any`. بلا نوع (الملفات عالية القيمة والمتجر): الكورس موقوف إن كان أي صف مديناً فوق حده، أو كانت كل الصفوف بلا متاح.

**D10. الواجهة.** `GET /billing/balance` يبقى صفاً لكل كورس (لا تتكرر البطاقة)، ويزيد `by_type: {individual, group, any}` للمتاح. `available_credits` يبقى المجموع.

## Constitution Check

| المبدأ | الحكم |
|---|---|
| I. العزل | ✅ لا جدول جديد. كل قراءة بمفتاح الطالب والكورس |
| II. Actions | ✅ القواعد في `PlaceCreditHold` و`CreditLedger` و`RecordCreditPurchase` |
| III. الأحداث | ✅ لا حدث جديد |
| IV. العقود | ✅ `SessionCreditHolds` يزيد وسيط النوع في `availableFor` و`heldFor` |
| V. التفويض | ✅ لا صلاحية جديدة |

## المواضع التي تفترض صفاً واحداً

- **تكتب**: `PurchaseCredits`، `RecordCreditPurchase`، `ActivateSubscription`، `ChargeSessionSeats`، `UnlockSessionContent`، `EloquentSessionCreditHolds`، `AdjustCredits` (تستقبل صفاً)، `SetCreditLimit`، `RecordTermsConsent`، `CreditLimitController`.
- **تقرأ صفاً واحداً بالكورس**: `EloquentAccountStanding::refusalFor`، `EloquentSessionCreditHolds::availableFor/heldFor`، `EloquentSessionContentAccess::unlockOfferFor`، `EloquentOutstandingCreditsDirectory`.
- **تعرض صفوفاً**: `BillingController`، `ListStudentBalances`، `CountWithheldStudents`، بطاقات لوحة التحكم.
- **تجمع أو تمر على كل صف** (صحيحة لكل صف، ويُراجع العدّ بالطالب): `MoneyPulseWidget`، `StudentMoneyWidget`، `RollUpPlatformMetricsJob`، `EvaluateCreditLimitsJob`، `NotifyDormantBalancesJob`، `ReconcileCreditBalancesJob`، `BalanceAnnouncer`، `ManageExamModeWindow`.
- **لا تتغير**: `CreditLedger`، `ExpireCreditLotsJob`، `ReverseCreditOrder`، `SettleCreditHold`، `EloquentSessionSeatCharges`.

## الاختبارات

- كل سيناريو في المواصفة، ومساعد `grantCredits` بنوع صريح.
- ترتيب عشوائي من شراء وحجز وخصم ورد وانتهاء واسترداد على النوعين، ثم الفحص الليلي بلا نتائج (SC-003).
- ادعاء التجميد يُختبر بجملته الشرطية على صف قديم القراءة، لا بنداءين متتاليين. والتزامن الحقيقي على MySQL (SC-004).
- الترحيل على صفوف فيها دين ومجمّد.
