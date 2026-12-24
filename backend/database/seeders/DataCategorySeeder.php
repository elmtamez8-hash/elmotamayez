<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Modules\Compliance\Models\DataCategory;
use App\Shared\Database\TranslatableColumns;
use App\Shared\Support\ErasureMode;
use App\Shared\Support\ExpiryBehaviour;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Schema;

/**
 * The catalogue — REFERENCE DATA, not fixtures (spec 013 · FR-004 · SC-002).
 *
 * ⚠️ AN EMPTY CATALOGUE MAKES EVERY ASSERTION IN THIS PHASE PASS VACUOUSLY. The
 * consent screen lists categories, the sweep iterates categories, and the schema
 * coverage test compares against categories — over zero rows all three are
 * green and none of them tested anything. It is therefore seeded in
 * `tests/Pest.php` before every Feature test, exactly as
 * `NotificationTemplateSeeder` and `GamificationCatalogSeeder` are, and for the
 * same reason each of those carries in its own docblock.
 *
 * ⚠️ `class_recording` IS SEEDED REQUIRED, AND THAT ROW IS THE WHOLE OF DECISION
 * Q4. There is no separate recording-consent entity: appearing in a class
 * recording — voice and image — is a REQUIRED category inside the one consent, so
 * it cannot be withdrawn: `PrivacyConsentController::update()` adds every
 * required category back to whatever set the client sends. Nothing in any
 * enrolment path reads this category — refusing it does not block enrolment,
 * because the code offers no way to refuse it at all. Making it optional would
 * produce a class the teacher may not record because one seat withdrew.
 *
 * ⚠️ AND `retain_days` IS NULL WHEREVER THE ROW MUST OUTLIVE THE STUDENT. A
 * certificate is a credential, and a payment record is a legal obligation; a
 * duration on either is a sweep that destroys them on a schedule.
 */
class DataCategorySeeder extends Seeder
{
    public function run(): void
    {
        // The conversion migration has not run yet — see {@see TranslatableColumns::converted}.
        if (! TranslatableColumns::converted('data_categories', 'label')) {
            return;
        }

        /*
        | ⚠️ **العمودُ قد لا يكونُ موجوداً بعد، والباذرُ يُنادى من هجرةِ ٢٠٢٦-٠٨.**
        | Laravel يُرتِّبُ الهجراتِ بالاسم، وهجرةُ الإملاءِ الخلفيِّ للكتالوجِ
        | أقدمُ من الهجرةِ التي تُضيفُ `subject_roles` — فعلى قاعدةٍ جديدةٍ
        | (وهي كلُّ تشغيلٍ لـ`RefreshDatabase`) يُنادى هذا الباذرُ والعمودُ لم
        | يُخلَقْ بعد، فتسقطُ الحزمةُ كلُّها داخلَ `migrate:fresh` لا في اختبارٍ
        | واحد. وهي القاعدةُ عينُها التي يحرسُها `TranslatableColumns::converted`
        | فوقَ هذا السطر، مقروءةً من بابٍ ثانٍ. والهجرةُ الجديدةُ تكتبُ القيمَ
        | حينَ يصلُ دورُها.
        */
        $writable = Schema::hasColumn('data_categories', 'subject_roles');

        foreach (self::categories() as $category) {
            if (! $writable) {
                unset($category['subject_roles']);
            }

            /*
            | `firstOrCreate` on the KEY alone. These rows are reference data at
            | birth and operator data ever after — an operator who shortened a
            | retention or reworded a purpose must not have it undone by the next
            | deploy. Precedent, in the same words: `CreditPackageSeeder`.
            */
            DataCategory::query()->firstOrCreate(['key' => $category['key']], $category);
        }
    }

    /**
     * ⚠️ **`subject_roles` — عن مَن هذه الفئة، لا مَن يراها.** العمودُ `audience`
     * جوابٌ عن السؤالِ الثاني (نصٌّ حرٌّ: «المدرّس المسجَّل عنده · ولي الأمر»)،
     * فلا يصلحُ ترشيحاً: كلُّ صفٍّ من الثلاثةِ والثلاثينَ كانَ يُعرَضُ على كلِّ
     * حساب، فقرأَ مدرّسٌ على شاشةِ «خصوصيّتي» عن «تقدّمك في الدروس» و«محاولاتك في
     * الاختبارات» و«الأفكار التي أتقنتها» — بلاغُ مستخدِمٍ ٢٠٢٦-٠٩-١٦.
     *
     * ⚠️ **واتّجاهُ الخطأِ هو الذي حسمَ كلَّ صفٍّ مشكوكٍ فيه.** عرضُ فئةٍ لا تخصُّ
     * القارئَ ضجيج؛ وإخفاءُ فئةٍ بياناتُه فيها **شاشةُ موافقةٍ تكذِب**. فما لم
     * يكنِ الجوابُ يقيناً كُتِبَ بالثلاثةِ جميعاً — و`report_subscription` منها
     * صراحةً.
     *
     * والمفرداتُ مفرداتُ `PlatformRole` نفسُها (`student` · `teacher` · `parent`)
     * ولا ثالثةَ لها: قاموسٌ ثانٍ لثلاثةِ أدوارٍ يفترقُ عن الحمولةِ عندَ أوّلِ
     * تعديل، وقد سبقَ لهذا المستودعِ أن دفعَ ثمنَ «parent في الحمولةِ وguardian
     * على الشاشة» مرّةً.
     *
     * The shipped catalogue.
     *
     * ⚠️ PUBLIC AND STATIC BECAUSE THE `erasure_mode` MIGRATION READS IT, and the
     * alternative was a second copy of seventeen keys inside `Compliance`. Two
     * lists answering one question diverge at the first category anybody adds —
     * and the copy would additionally name `lesson_progress`, `exam_answer` and
     * every other module's table from inside `Compliance`, which is precisely
     * what `ContextIsolationTest` fails the build over.
     *
     * @return list<array<string, mixed>>
     */
    public static function categories(): array
    {
        return [
            // ── Identity ────────────────────────────────────────────────────
            /*
            | ⛔ الرابطُ بينَ وليِّ الأمرِ وطفلِه — ولم يكنْ له صفٌّ في الكتالوجِ
            | إلى ٢٠٢٦-٠٩-١٦، وهو بياناتٌ شخصيّةٌ عن اثنَينِ لا عن واحد.
            |
            | ⚠️ **وأثرُ غيابِه مكتوبٌ في `IdentityPersonalData` بخطِّ مَن كتبَه**:
            | مشيُ التصديرِ كانَ يُودِعُ هذه الصفوفَ تحتَ مفتاحِ `student_name`،
            | «لأنّ مفتاحاً لا يُصرِّحُ به صفٌّ في `data_categories` ملفٌّ بلا
            | قاعدةِ حفظٍ وبلا مالك». فصارَ له مفتاحُه.
            |
            | ⚠️ **و`student_name` في هذا الجدولِ اسمٌ يكتبُه وليُّ الأمرِ بيدِه عن
            | طفلٍ قد لا يملكُ حساباً أصلاً** (العمودُ `student_user_id` قابلٌ
            | للفراغِ عن قصد). فهو الحقلُ الأحدُّ هنا، ولذلك يُحذَفُ الصفُّ كاملاً
            | ولا يُجهَّل: تجهيلُ صفٍّ نصفُه اسمٌ حرٌّ لا يُجهِّلُ شيئاً.
            |
            | و`subject_roles` طرفانِ لا طرف: الطالبُ ووليُّ أمرِه كلاهما موصوفٌ
            | في الصفِّ نفسِه، وإخفاؤُه عن أحدِهما إخفاءٌ لعلاقةٍ هو نصفُها.
            |
            | ⛔ **و`erasure_mode` هنا `Anonymise` لا `Delete`، وكتابةُ `Delete`
            | أطفأَتِ المسحَ في وحدةِ `Identity` كلِّها.** `ExecuteDataErasure::modeFor()`
            | يجمعُ أوضاعَ فئاتِ الوحدةِ ويطلبُها **مُجمَعةً**: فإن اختلفَت سجَّلَ
            | `unclear_mode` ورجعَ بـ`Retain` — فلا اسمٌ يُجهَّلُ ولا بريدٌ ولا
            | هاتف. قِيسَ: خمسُ حالاتٍ انقلبَت حمراءَ، ورسالتُها «الاسمُ ما زالَ
            | Zubaida» لا «الوضعُ مختلف».
            |
            | والوضعُ يصفُ ما يقعُ **بصاحبِ البيانات**، لا بكلِّ صفٍّ على حدة:
            | تجهيلُ الحسابِ يشملُ حذفَ صفوفٍ لا يُجهِّلُها شيء — وهو ما كانَ
            | `IdentityPersonalData` يفعلُه بهذه الصفوفِ أصلاً تحتَ `student_name`.
            */
            [
                'key' => 'guardian_link',
                'subject_roles' => ['student', 'parent'],
                'label' => 'ارتباطك بوليِّ أمرك — أو بطفلك',
                'purpose' => 'لنعرف من يحقُّ له متابعة دراستك، وبأيِّ صلاحيّة: المواعيد أو النتائج أو الحضور. ويشمل ما كتبه وليُّ الأمر عن طفله عند الربط — الاسم والسنّ والصفّ — حتى قبل أن يكون للطفل حساب.',
                'audience' => 'وليّ الأمر · الطالب · إدارة المنصّة',
                'is_required' => true,
                'owning_module' => 'identity',
                'table_name' => 'parent_student_relations',
                'column_name' => 'student_name',
                'retain_days' => null,
                'expiry_behaviour' => null,
                'erasure_mode' => ErasureMode::Anonymise,
            ],
            [
                'key' => 'student_name',
                'subject_roles' => ['student', 'teacher', 'parent'],
                'label' => 'الاسم',
                'purpose' => 'لمخاطبتك باسمك، ولطباعة اسمك على الشهادة، وليعرف مدرّسك من في صفّه.',
                'audience' => 'المدرّسون المسجَّل عندهم · ولي الأمر · إدارة المنصّة',
                'is_required' => true,
                'owning_module' => 'identity',
                'table_name' => 'users',
                'column_name' => 'first_name',
                'retain_days' => null,
                'expiry_behaviour' => null,
                'erasure_mode' => ErasureMode::Anonymise,
            ],
            [
                'key' => 'contact_phone',
                'subject_roles' => ['student', 'teacher', 'parent'],
                'label' => 'رقم الهاتف',
                'purpose' => 'لإرسال تنبيهات الحصص والتقارير إليك أو إلى وليّ أمرك، وللتحقّق من حسابك.',
                'audience' => 'إدارة المنصّة · مزوّد الرسائل',
                'is_required' => true,
                'owning_module' => 'identity',
                'table_name' => 'users',
                'column_name' => 'phone',
                'retain_days' => null,
                'expiry_behaviour' => null,
                'erasure_mode' => ErasureMode::Anonymise,
            ],
            /*
            | ⚠️ البريدُ كانَ يُصدَّرُ تحتَ `student_name` ويُجهَّلُ في المسحِ ولا
            | صفَّ له — فشاشةُ الموافقةِ لم تقلْ لأحدٍ إنّنا نحفظُه، وهو اسمُ
            | الدخولِ نفسُه (مراجعةٌ قانونيّةٌ ٢٠٢٦-٠٩-٢٦).
            |
            | ⚠️ وكلمةُ المرورِ ومفتاحُ التحقّقِ بخطوتينِ مذكوران في الغرضِ لا
            | صنفاً ولا حقلاً في التصدير: هما بيانا اعتمادٍ، و`ExportFieldAllowlist`
            | يحظرُ `password` و`secret` عمداً. والمنطقةُ الزمنيّةُ تُصدَّرُ هنا لأنّها
            | إعدادٌ على الصفِّ نفسِه لا يستحقُّ مدّةَ حفظٍ خاصّة.
            |
            | و`Anonymise` لا غيرُه: وحدةُ `Identity` كلُّها على وضعٍ واحد، ووضعٌ
            | مخالفٌ يُطفئُ مسحَها كلَّه (`ErasureModeAgreementTest`).
            */
            [
                'key' => 'account_email',
                'subject_roles' => ['student', 'teacher', 'parent'],
                'label' => 'البريد الإلكتروني وبيانات الدخول',
                'purpose' => 'لتسجيل دخولك، ولنرسل إليك رابط استعادة كلمة المرور. نحفظ كلمة المرور مشفّرةً تشفيراً لا يُعكس فلا يقرؤها أحد، ونحفظ مفتاح التحقّق بخطوتين إن فعّلته، ومنطقتك الزمنية لنعرض المواعيد على ساعتك.',
                'audience' => 'أنت · إدارة المنصّة · مزوّد البريد',
                'is_required' => true,
                'owning_module' => 'identity',
                'table_name' => 'users',
                'column_name' => 'email',
                'retain_days' => null,
                'expiry_behaviour' => null,
                'erasure_mode' => ErasureMode::Anonymise,
            ],
            [
                'key' => 'date_of_birth',
                'subject_roles' => ['student'],
                'label' => 'تاريخ الميلاد',
                'purpose' => 'لمعرفة هل أنت دون الثامنة عشرة، فتُطلب موافقةُ وليّ أمرك — ولتنتقل إليك ملكيةُ بياناتك يوم تبلغ.',
                'audience' => 'إدارة المنصّة',
                'is_required' => true,
                'owning_module' => 'identity',
                'table_name' => 'student_profiles',
                'column_name' => 'date_of_birth',
                'retain_days' => null,
                'expiry_behaviour' => null,
                'erasure_mode' => ErasureMode::Anonymise,
            ],

            // ── Learning ────────────────────────────────────────────────────
            [
                'key' => 'enrollment_record',
                'subject_roles' => ['student'],
                'label' => 'سجلّ التسجيل في الكورسات',
                'purpose' => 'ليعرف النظامُ ما يحقّ لك فتحُه، وليتابع مدرّسُك تقدّمك.',
                'audience' => 'المدرّس المسجَّل عنده · ولي الأمر',
                'is_required' => true,
                'owning_module' => 'learning',
                'table_name' => 'enrollments',
                'column_name' => 'student_user_id',
                'retain_days' => null,
                'expiry_behaviour' => null,
                'erasure_mode' => ErasureMode::Delete,
            ],
            [
                'key' => 'lesson_progress',
                'subject_roles' => ['student'],
                'label' => 'تقدّمك في الدروس',
                'purpose' => 'لحفظ موضعِ توقّفك ولحساب نسبة إتمامك للكورس.',
                'audience' => 'المدرّس المسجَّل عنده · ولي الأمر',
                'is_required' => true,
                'owning_module' => 'learning',
                'table_name' => 'lesson_progress',
                'column_name' => 'enrollment_id',
                // Three years: long enough that a student returning after a gap
                // still sees where they stopped, short enough that a childhood of
                // click-by-click behaviour is not kept for ever.
                'retain_days' => 1095,
                'expiry_behaviour' => ExpiryBehaviour::Delete->value,
                'erasure_mode' => ErasureMode::Delete,
            ],
            [
                'key' => 'course_waitlist',
                'subject_roles' => ['student'],
                'label' => 'تسجيلك في دَور كورس مكتمل',
                'purpose' => 'ليعرف المدرّس من ينتظر مكاناً، وليدعوك بالترتيب حين يُفتح واحد.',
                'audience' => 'المدرّس صاحب الكورس · إدارة المنصّة',
                'is_required' => false,
                'owning_module' => 'learning',
                'table_name' => 'course_waitlist_entries',
                'column_name' => 'student_user_id',
                /*
                | سنةٌ واحدة، وهي أطولُ من عمرِ السؤالِ الذي يُجيبُه الصفّ.
                | الصفُّ يقولُ «أعلِمْني إن فُتِحَ مكان» — ودَورٌ عمرُه عامٌ ونصفٌ
                | يدعو إلى كورسٍ لم يعُدْ أحدٌ يذكرُ أنّه طلبَه.
                */
                'retain_days' => 365,
                'expiry_behaviour' => ExpiryBehaviour::Delete->value,
                'erasure_mode' => ErasureMode::Delete,
            ],

            // ── Assessments ─────────────────────────────────────────────────
            [
                'key' => 'exam_attempt',
                'subject_roles' => ['student'],
                'label' => 'محاولاتك في الاختبارات',
                'purpose' => 'لاحتساب درجتك، ولتعرف أنت ومدرّسك مواضعَ الضعف.',
                'audience' => 'المدرّس المسجَّل عنده · ولي الأمر إن كان مُخوَّلاً بالنتائج',
                'is_required' => true,
                'owning_module' => 'assessments',
                'table_name' => 'exam_attempts',
                'column_name' => 'student_user_id',
                'retain_days' => 1825,
                /*
                | ⚠️ `Delete`, AND IT SHIPPED AS `Anonymise` UNTIL THE SWEEP WAS
                | WRITTEN AGAINST THE ACTUAL SCHEMA. `exam_attempts.student_user_id`
                | is NOT NULL, so anonymising a row here means either a `->change()`
                | on a table carrying eight indexes — which re-declares the column
                | and REBUILDS THE TABLE on SQLite, the trade this repository has
                | already refused twice in writing — or a sentinel account, which is
                | a second answer to "who is this row about".
                |
                | And it buys nothing. `exam_answers` are deleted at 1095 days, so at
                | five years an attempt is a bare score with its detail already gone,
                | and the item analysis it might have fed is a nightly rollup that
                | was materialised into `concept_stats` the day it was taken. What
                | is left is a row naming a person for no reader.
                */
                'expiry_behaviour' => ExpiryBehaviour::Delete->value,
                'erasure_mode' => ErasureMode::Delete,
            ],
            [
                'key' => 'exam_answer',
                'subject_roles' => ['student'],
                'label' => 'إجاباتك التفصيلية',
                'purpose' => 'لتصحيح المحاولة، ولبناء دفتر أخطائك.',
                'audience' => 'المدرّس المسجَّل عنده',
                'is_required' => true,
                'owning_module' => 'assessments',
                'table_name' => 'exam_answers',
                'column_name' => 'student_user_id',
                'retain_days' => 1095,
                'expiry_behaviour' => ExpiryBehaviour::Delete->value,
                'erasure_mode' => ErasureMode::Delete,
            ],
            [
                'key' => 'submission',
                'subject_roles' => ['student'],
                'label' => 'واجباتك وملاحظات المدرّس عليها',
                'purpose' => 'لتصحيح الواجب ومتابعة ما سلّمته.',
                'audience' => 'المدرّس المسجَّل عنده · ولي الأمر إن كان مُخوَّلاً بالنتائج',
                'is_required' => true,
                'owning_module' => 'assessments',
                'table_name' => 'submissions',
                'column_name' => 'student_user_id',
                'retain_days' => 1095,
                'expiry_behaviour' => ExpiryBehaviour::Delete->value,
                'erasure_mode' => ErasureMode::Delete,
            ],
            [
                'key' => 'accommodation',
                'subject_roles' => ['student'],
                'label' => 'التسهيلات الممنوحة لك',
                'purpose' => 'لتحصل على الوقت الإضافي أو المهلة التي منحها لك مدرّسك.',
                'audience' => 'المدرّس المسجَّل عنده',
                'is_required' => true,
                'owning_module' => 'assessments',
                'table_name' => 'accommodations',
                'column_name' => 'student_user_id',
                'retain_days' => 1095,
                'expiry_behaviour' => ExpiryBehaviour::Delete->value,
                'erasure_mode' => ErasureMode::Delete,
            ],
            [
                'key' => 'unlock_exemption',
                'subject_roles' => ['student'],
                'label' => 'إعفاءاتك من شروط فتح الحصص',
                'purpose' => 'لتدخل حصة أعفاك مدرّسك من شرطها.',
                'audience' => 'المدرّس المسجَّل عنده',
                'is_required' => true,
                'owning_module' => 'assessments',
                'table_name' => 'unlock_exemptions',
                'column_name' => 'student_user_id',
                'retain_days' => 1095,
                'expiry_behaviour' => ExpiryBehaviour::Delete->value,
                'erasure_mode' => ErasureMode::Delete,
            ],
            /*
            | Spec 012 — the adaptive path's two tables.
            |
            | ⚠️ BOTH `Delete`, and `Anonymise` is not available for either:
            | `student_user_id` is NOT NULL on both, so anonymising means either a
            | `->change()` that REBUILDS the table on SQLite — a trade this
            | repository has refused three times in writing — or a sentinel
            | account, which is a second answer to «who is this row about».
            */
            [
                'key' => 'adaptive_session',
                'subject_roles' => ['student'],
                'label' => 'جلسات التدريب التكيّفي',
                'purpose' => 'لتضبط صعوبة السؤال التالي على مستواك، ولتتابع تقدّمك في كل فكرة.',
                'audience' => 'المدرّس المسجَّل عنده',
                'is_required' => true,
                'owning_module' => 'assessments',
                'table_name' => 'adaptive_sessions',
                'column_name' => 'student_user_id',
                // Three years, matching `exam_answer`: the session is the frame
                // around answers that are themselves deleted at 1095 days, so
                // keeping it longer would leave a shell naming a person for no
                // reader.
                'retain_days' => 1095,
                'expiry_behaviour' => ExpiryBehaviour::Delete->value,
                'erasure_mode' => ErasureMode::Delete,
            ],
            [
                'key' => 'concept_mastery',
                'subject_roles' => ['student'],
                'label' => 'الأفكار التي أتقنتها',
                'purpose' => 'لتعرف أنت ومدرّسك ما أتقنته، ولئلّا يُعاد تدريبك عليه.',
                'audience' => 'المدرّس المسجَّل عنده',
                'is_required' => true,
                'owning_module' => 'assessments',
                'table_name' => 'concept_masteries',
                'column_name' => 'student_user_id',
                // Five years, matching `exam_attempt`: it is a result, and it
                // outlives the working detail that produced it.
                'retain_days' => 1825,
                'expiry_behaviour' => ExpiryBehaviour::Delete->value,
                'erasure_mode' => ErasureMode::Delete,
            ],
            /*
            | Spec 012 · US3. TWO categories, because a room and a participation
            | are two facts about two different sets of people: the room is the
            | HOST's (they chose the concept, the difficulty and the hour), and
            | the participation is each participant's own.
            |
            | ⚠️ AND `study_room_questions` HAS NO CATEGORY OF ITS OWN, because it
            | names nobody. It is the frozen paper — reachable only through its
            | room id — so it is deleted with the room by `AssessmentsPersonalData`
            | rather than by a category, exactly as `attempt_items` is deleted with
            | its attempt. A table with no personal column that got its own
            | category would be a retention clock nothing could ever justify.
            */
            [
                'key' => 'study_room',
                'subject_roles' => ['student'],
                'label' => 'غرف المذاكرة التي أنشأتها',
                'purpose' => 'لتفتح غرفةً تحلّ فيها مع أصدقائك المجموعةَ نفسها في الوقت نفسه.',
                'audience' => 'من انضمّ إلى الغرفة',
                'is_required' => true,
                'owning_module' => 'assessments',
                'table_name' => 'study_rooms',
                'column_name' => 'host_user_id',
                // Three years, matching `exam_answer`: a room is a working
                // session, not a result, and the answers inside it go at the same
                // clock.
                'retain_days' => 1095,
                'expiry_behaviour' => ExpiryBehaviour::Delete->value,
                'erasure_mode' => ErasureMode::Delete,
            ],
            [
                'key' => 'study_room_participation',
                'subject_roles' => ['student'],
                'label' => 'مشاركاتك في غرف المذاكرة',
                'purpose' => 'لتستأنف من حيث توقّفت إن انقطع اتّصالك، ولتظهر درجتك على لوحة الغرفة.',
                'audience' => 'من في الغرفة نفسها',
                'is_required' => true,
                'owning_module' => 'assessments',
                'table_name' => 'study_room_participants',
                'column_name' => 'user_id',
                'retain_days' => 1095,
                'expiry_behaviour' => ExpiryBehaviour::Delete->value,
                'erasure_mode' => ErasureMode::Delete,
            ],

            // ── Certificates ────────────────────────────────────────────────
            [
                'key' => 'certificate',
                'subject_roles' => ['student'],
                'label' => 'شهاداتك',
                'purpose' => 'إفادةٌ بما أتممتَه، يمكن لأيّ جهةٍ التحقّق منها برقمها.',
                'audience' => 'علنيّ لمن يحمل رمز التحقّق',
                'is_required' => true,
                'owning_module' => 'certificates',
                'table_name' => 'certificates',
                'column_name' => 'student_user_id',
                // ⚠️ NEVER EXPIRES, AND NEVER ERASED EITHER. A credential the
                // student earned, verifiable by its code — a duration here would
                // destroy it on a schedule, and nulling its owner would leave a
                // certificate that verifies as belonging to nobody.
                'retain_days' => null,
                'expiry_behaviour' => null,
                'erasure_mode' => ErasureMode::Retain,
            ],

            /*
            | Spec 011 · US3 — who invited whom.
            |
            | ⚠️ THIS ROW SHIPS WITH THE TABLES IT DESCRIBES, because nothing
            | would have told us otherwise: `PersonalDataContractCoverageTest` is
            | a per-MODULE guard and `Identity` was already covered, so two new
            | tables holding two users' identities could land inside it with the
            | whole suite green. That limit is written down in `docs/README.md`
            | and this is the first change made after it.
            |
            | ⚠️ AND IT IS `Retain` WITH NO EXPIRY, for `payment_record`'s reason.
            | A completed referral is the audit trail behind points that were
            | actually awarded; deleting it while the `award_entries` rows stand
            | leaves a balance nobody can explain — and the referral names TWO
            | people, so erasing it on one party's request would delete the other
            | party's record of their own invitation. Identity is severed at the
            | `users` row instead, which is what makes SC-007 assertable.
            */
            [
                'key' => 'referral_record',
                'subject_roles' => ['student', 'teacher', 'parent'],
                'label' => 'دعواتك وكود الدعوة',
                'purpose' => 'لتتبُّع من دعوتَ ومن دعاك، ولصرف نقاط الدعوة عند اشتراك فعليّ.',
                'audience' => 'إدارة المنصّة',
                'is_required' => false,
                'owning_module' => 'identity',
                'table_name' => 'referrals',
                'column_name' => 'referrer_user_id',
                'retain_days' => null,
                'expiry_behaviour' => null,
                'erasure_mode' => ErasureMode::Anonymise,
            ],

            /*
            | ⛔ SPEC 038 — THE TWO TABLES THAT WERE NEVER SWEPT, NEVER EXPORTED
            | AND NEVER ERASED. `PersonalDataContractCoverageTest` is a per-MODULE
            | guard and says so in its own comment, so a new table inside an
            | already-registered module is invisible to it: identity's five rows
            | above all sit on `users` / `student_profiles` /
            | `parent_student_relations` / `referrals`, and neither of these two
            | was named by any of them. Second time this limit has been paid for
            | here (the first was `announcements.author_user_id` in spec 010).
            |
            | ⛔ `erasure_mode` IS NOT A CHOICE. `ExecuteDataErasure::modeFor()`
            | unions the erasure modes of every category a module declares and
            | requires the result to be EXACTLY ONE; anything else logs
            | `compliance.erasure.unclear_mode` and returns `Retain`, which
            | switches erasure off for the WHOLE of Identity with no visible
            | error. The five rows above are all `Anonymise`.
            |
            | ⛔ AND `retain_days` IS A NUMBER, NEVER NULL. `DataCategory::expires()`
            | requires the duration AND the behaviour, so a null duration makes the
            | sweep skip the row entirely — and `DataCategoryResource` then prints
            | «يُحفظ ما دام الحساب قائماً» on the privacy screen, which is a notice
            | that lies. 90 days is the shipped default; the operator edits it from
            | the platform-settings screen, through `SaveDataCategory`.
            |
            | ⚠️ `is_required` because every account signs in — an optional
            | category can be WITHDRAWN, and a consent screen offering to withdraw
            | from having a sign-in log is a control that cannot be honoured.
            */
            [
                'key' => 'auth_session',
                'subject_roles' => ['student', 'teacher', 'parent'],
                'label' => 'سجلّ دخولك',
                'purpose' => 'لتعرف من دخل حسابك ومتى ومن أين، ولتُنهي أيّ جلسة لا تعرفها.',
                'audience' => 'أنت · إدارة المنصّة',
                'is_required' => true,
                'owning_module' => 'identity',
                'table_name' => 'auth_sessions',
                'column_name' => 'ip_hash',
                'retain_days' => 90,
                'expiry_behaviour' => ExpiryBehaviour::Anonymise,
                'erasure_mode' => ErasureMode::Anonymise,
            ],
            [
                'key' => 'device',
                'subject_roles' => ['student', 'teacher', 'parent'],
                'label' => 'أجهزتك',
                'purpose' => 'لتمييز الأجهزة التي تدخل منها، ولتطبيق حدّ الأجهزة على الحساب الواحد.',
                'audience' => 'أنت · إدارة المنصّة',
                'is_required' => true,
                'owning_module' => 'identity',
                'table_name' => 'devices',
                'column_name' => 'fingerprint_hash',
                'retain_days' => 90,
                'expiry_behaviour' => ExpiryBehaviour::Anonymise,
                'erasure_mode' => ErasureMode::Anonymise,
            ],

            // ── Payments ────────────────────────────────────────────────────
            [
                'key' => 'payment_record',
                'subject_roles' => ['student', 'parent'],
                'label' => 'سجلّ المدفوعات',
                'purpose' => 'إثباتُ ما دُفع ومقابلَ ماذا — ونحن ملزمون بحفظه.',
                'audience' => 'إدارة المنصّة · المدرّس المسجَّل عنده',
                'is_required' => true,
                'owning_module' => 'payments',
                'table_name' => 'orders',
                'column_name' => 'user_id',
                // ⚠️ A LEGAL OBLIGATION, so no sweep touches it. Erasure detaches
                // the subject from it instead — which is why `SC-007` can be
                // asserted at all.
                'retain_days' => null,
                'expiry_behaviour' => null,
                'erasure_mode' => ErasureMode::Anonymise,
            ],
            /*
            | ٠٣٥ — الحجزُ يُجمِّدُ الرصيدَ ولا يخصمُه.
            |
            | ⚠️ NULL RETENTION, AND NOT BY INERTIA. `ReconcileCreditBalancesJob`
            | reads these rows every night: `held_credits` must equal the number
            | of unsettled holds, and one consumption entry must exist per seat
            | of a charged session. A sweep that deleted either side of that
            | would report a drift with no cause anybody could find.
            */
            [
                'key' => 'credit_hold',
                'subject_roles' => ['student'],
                'label' => 'الحصص المحجوزة من رصيدك',
                'purpose' => 'لتجميد حصّة من رصيدك عند الحجز، فتُخصَم بالحضور أو تعود إليك.',
                'audience' => 'إدارة المنصّة · المدرّس المسجَّل عنده',
                'is_required' => true,
                'owning_module' => 'payments',
                'table_name' => 'credit_holds',
                'column_name' => 'student_user_id',
                'retain_days' => null,
                'expiry_behaviour' => null,
                'erasure_mode' => ErasureMode::Anonymise,
            ],
            [
                'key' => 'session_unlock',
                'subject_roles' => ['student'],
                'label' => 'موافقتك على فتح محتوى حصّة',
                'purpose' => 'لتسجيل موافقتك على خصم حصّة مقابل فتح محتوى حصّة لم تحضرها.',
                'audience' => 'إدارة المنصّة · المدرّس المسجَّل عنده',
                'is_required' => true,
                'owning_module' => 'payments',
                'table_name' => 'session_unlocks',
                'column_name' => 'student_user_id',
                // A consent is evidence of what the student agreed to, and the
                // ledger entry beside it is the money it moved. Both stay.
                'retain_days' => null,
                'expiry_behaviour' => null,
                'erasure_mode' => ErasureMode::Anonymise,
            ],

            // ── LiveSessions ────────────────────────────────────────────────
            [
                'key' => 'attendance_record',
                'subject_roles' => ['student'],
                'label' => 'حضورك وغيابك',
                'purpose' => 'لتسجيل حضورك الحصص ومدّة بقائك، ولإخبار وليّ أمرك.',
                'audience' => 'المدرّس المسجَّل عنده · ولي الأمر إن كان مُخوَّلاً بالحضور',
                'is_required' => true,
                'owning_module' => 'livesessions',
                'table_name' => 'attendances',
                'column_name' => 'student_user_id',
                'retain_days' => 1095,
                'expiry_behaviour' => ExpiryBehaviour::Anonymise->value,
                'erasure_mode' => ErasureMode::Anonymise,
            ],

            /*
            | ⛔ `freeze_periods` AND `freeze_period_starts` BOTH NAME ONE STUDENT
            | AND NEITHER WAS EXPORTED, SWEPT OR ERASED — the per-MODULE limit of
            | `PersonalDataContractCoverageTest` a fourth time: `livesessions` was
            | already covered by `attendance_record`, so two tables landed inside it
            | with the suite green. Both are walked by `LiveSessionsPersonalData`
            | under this one key; this row names the first because it is the one a
            | reader of the privacy screen would recognise.
            |
            | ⛔ `erasure_mode` IS `Anonymise` BECAUSE `attendance_record` IS —
            | `ExecuteDataErasure::modeFor()` requires ONE mode per module and
            | switches LiveSessions' erasure off entirely otherwise. What
            | «anonymise» does to these rows is the module's, and it is DELETE: on
            | both tables a null `student_user_id` means THE WHOLE WORKSPACE, so
            | severing the pointer would turn one student's holiday into everyone's.
            |
            | 1095 days, `Delete`: a freeze is the explanation for a gap in the
            | attendance register beside it, so it lives as long as that register
            | and not a day longer.
            */
            [
                'key' => 'freeze_period',
                'subject_roles' => ['student'],
                'label' => 'فترات تجميد حصصك',
                'purpose' => 'لإيقاف احتساب حصصك وحضورك واشتراكك أثناء فترة التجميد، ولتطبيق حدّ التجميد الشهري.',
                'audience' => 'المدرّس المسجَّل عنده · ولي الأمر إن كان مُخوَّلاً بالحضور',
                'is_required' => true,
                'owning_module' => 'livesessions',
                'table_name' => 'freeze_periods',
                'column_name' => 'student_user_id',
                'retain_days' => 1095,
                'expiry_behaviour' => ExpiryBehaviour::Delete->value,
                'erasure_mode' => ErasureMode::Anonymise,
            ],

            // ── Media ───────────────────────────────────────────────────────
            [
                'key' => 'class_recording',
                'subject_roles' => ['student', 'teacher'],
                'label' => 'الظهور في تسجيلات الحصص (‏صوتاً وصورةً)',
                'purpose' => 'تُسجَّل الحصص لتتمكّن أنت وزملاؤك من مراجعتها. قد يظهر صوتُك وصورتُك في التسجيل، ويصل إلى كلّ من حجز الحصة.',
                'audience' => 'من حجز الحصة · المدرّس · مزوّد الفيديو',
                // ⚠️ REQUIRED, AND THIS ROW IS ALL OF Q4. There is no second
                // consent entity for recordings: it is a required category inside
                // the one consent, so it cannot be withdrawn (the consent endpoint
                // adds it back) — rather than a class the teacher may not record
                // because one seat said no. No enrolment path reads it.
                'is_required' => true,
                'owning_module' => 'media',
                'table_name' => 'media_assets',
                'column_name' => 'owner_id',
                'retain_days' => 730,
                /*
                | ⚠️ `Archive`, NOT `Delete`, AND THE DIFFERENCE IS A LESSON IN A
                | COURSE TREE. A recording IS a lesson (spec 017), so deleting the
                | asset row leaves that lesson pointing at an id nothing resolves —
                | with no record anywhere that a retention rule rather than a bug is
                | why the video is gone. Archived, the row keeps the duration, the
                | filename and the date; the FILE is deleted at the provider, which
                | is the part that costs money and holds a student's face.
                |
                | It is also the one category that exercises `ExpiryBehaviour::Archive`
                | at all, and a behaviour with no shipped category is a code path
                | nothing runs — every assertion about it green, vacuously.
                */
                'expiry_behaviour' => ExpiryBehaviour::Archive->value,
                'erasure_mode' => ErasureMode::Delete,
            ],

            // ── Notifications ───────────────────────────────────────────────
            [
                /*
                | Spec 012 · US2 · T074. ⚠️ THE PER-MODULE
                | `PersonalDataContractCoverageTest` CANNOT SEE A MISSING ROW FOR A
                | NEW TABLE INSIDE AN ALREADY-REGISTERED MODULE — its own docblock
                | says so, and spec 010 shipped `announcements.author_user_id`
                | uncovered with 1916 tests green. So this row, its three walks in
                | `NotificationsPersonalData` and the backfill migration are one
                | change, because nothing will tell us otherwise.
                |
                | 730 days: a subscription nobody has used in two years belongs to a
                | browser profile that no longer exists. `Delete`, not `Anonymise` —
                | an endpoint with its user cleared is a device identifier belonging
                | to nobody, which is worse than no row at all.
                */
                'key' => 'push_subscription',
                'subject_roles' => ['student', 'teacher', 'parent'],
                'label' => 'الأجهزة المشتركة في الإشعارات الفوريّة',
                'purpose' => 'ليصلك إشعار الحصّة أو الرصيد على هاتفك دون فتح الموقع.',
                'audience' => 'أنت',
                'is_required' => false,
                'owning_module' => 'notifications',
                'table_name' => 'push_subscriptions',
                'column_name' => 'user_id',
                'retain_days' => 730,
                'expiry_behaviour' => ExpiryBehaviour::Delete->value,
                'erasure_mode' => ErasureMode::Delete,
            ],
            [
                'key' => 'notification_record',
                'subject_roles' => ['student', 'teacher', 'parent'],
                'label' => 'الإشعارات المرسَلة إليك',
                'purpose' => 'لتقرأها في مركز الإشعارات، ولنعرف ما أُرسل ومتى.',
                'audience' => 'أنت · ولي الأمر بحسب تخويله',
                'is_required' => true,
                'owning_module' => 'notifications',
                'table_name' => 'notifications',
                'column_name' => 'recipient_user_id',
                'retain_days' => 180,
                'expiry_behaviour' => ExpiryBehaviour::Delete->value,
                'erasure_mode' => ErasureMode::Delete,
            ],

            // ── Marketplace ─────────────────────────────────────────────────
            [
                'key' => 'review',
                'subject_roles' => ['student'],
                'label' => 'تقييماتك للمدرّسين',
                'purpose' => 'لتساعد غيرَك على الاختيار. يظهر باسمٍ مختصر.',
                'audience' => 'علنيّ',
                'is_required' => false,
                'owning_module' => 'marketplace',
                'table_name' => 'reviews',
                'column_name' => 'student_id',
                'retain_days' => null,
                'expiry_behaviour' => null,
                'erasure_mode' => ErasureMode::Anonymise,
            ],

            // ── Settlement ──────────────────────────────────────────────────
            [
                'key' => 'teacher_earnings',
                'subject_roles' => ['teacher'],
                'label' => 'سجلّ أجر المدرّس',
                'purpose' => 'لحساب مستحقّات المدرّس وصرفها. لا يخصّ الطلاب.',
                'audience' => 'المدرّس · إدارة المنصّة',
                'is_required' => true,
                'owning_module' => 'settlement',
                'table_name' => 'ledger_entries',
                'column_name' => 'teacher_profile_id',
                'retain_days' => null,
                'expiry_behaviour' => null,
                'erasure_mode' => ErasureMode::Retain,
            ],

            // ── Courses ─────────────────────────────────────────────────────
            [
                'key' => 'authored_content',
                'subject_roles' => ['teacher'],
                'label' => 'المحتوى الذي ألّفته',
                'purpose' => 'كورساتُك ودروسُك. يخصّ المدرّسين، ويُسلَّم لهم نسخةً عند الخروج.',
                'audience' => 'المدرّس · طلابه المسجَّلون',
                'is_required' => true,
                'owning_module' => 'courses',
                'table_name' => 'courses',
                'column_name' => 'created_by',
                'retain_days' => null,
                'expiry_behaviour' => null,
                'erasure_mode' => ErasureMode::Retain,
            ],

            // ── Tenancy ─────────────────────────────────────────────────────
            [
                'key' => 'workspace_invitation',
                'subject_roles' => ['teacher'],
                'label' => 'دعوات الانضمام',
                'purpose' => 'بريدُ من دُعي للانضمام إلى مساحة عمل، حتى يقبل الدعوة أو تنتهي.',
                'audience' => 'صاحب مساحة العمل · إدارة المنصّة',
                'is_required' => true,
                'owning_module' => 'tenancy',
                'table_name' => 'invitations',
                'column_name' => 'email',
                // A bare email address with no account behind it. Ninety days is
                // well past any invitation's own expiry.
                'retain_days' => 90,
                'expiry_behaviour' => ExpiryBehaviour::Delete->value,
                'erasure_mode' => ErasureMode::Delete,
            ],

            // ── CMS ─────────────────────────────────────────────────────────
            [
                'key' => 'cms_authorship',
                'subject_roles' => ['teacher'],
                'label' => 'ما نشرتَه من مقالات',
                'purpose' => 'مقالاتُ المدوّنة ومن كتبها.',
                'audience' => 'علنيّ',
                'is_required' => false,
                'owning_module' => 'cms',
                'table_name' => 'cms_articles',
                'column_name' => 'author_id',
                'retain_days' => null,
                'expiry_behaviour' => null,
                'erasure_mode' => ErasureMode::Anonymise,
            ],

            // ── Community ───────────────────────────────────────────────────
            //
            // ⚠️ ALL THREE ARE `Delete`, AND THE REASON IS THE SCHEMA RATHER THAN
            // A PREFERENCE. `messages.sender_user_id`, `periodic_reviews`'
            // student and teacher columns and `report_card_segments`'
            // `student_user_id` are every one of them `NOT NULL` — anonymising
            // means a `->change()`, which rebuilds the table on SQLite, a trade
            // this repository has refused twice in writing (`exam_attempts` is
            // the precedent, and it shipped as `Anonymise` until the sweep was
            // written against the actual schema).
            [
                'key' => 'chat_message',
                'subject_roles' => ['student', 'teacher', 'parent'],
                'label' => 'رسائلك في المحادثات',
                'purpose' => 'لتسأل مدرّسك ويجيبك، ولتُراجَع أيّ إساءة عند البلاغ.',
                'audience' => 'الطرف الآخر في المحادثة · المشرف عند البلاغ',
                'is_required' => false,
                'owning_module' => 'community',
                'table_name' => 'messages',
                'column_name' => 'sender_user_id',
                // Two years: long enough that «ما الذي اتّفقنا عليه؟» has an
                // answer across a school year and the one after it, short enough
                // that a childhood of conversations is not kept indefinitely.
                'retain_days' => 730,
                'expiry_behaviour' => ExpiryBehaviour::Delete->value,
                'erasure_mode' => ErasureMode::Delete,
            ],
            [
                'key' => 'periodic_review',
                'subject_roles' => ['student'],
                'label' => 'تقييمات مدرّسك الدورية عنك',
                'purpose' => 'ليعرف الطالب ووليّ أمره موضعَه ويتابعا تحسّنه.',
                'audience' => 'الطالب · وليّ أمره المخوَّل بالنتائج · المدرّس الكاتب',
                'is_required' => false,
                'owning_module' => 'community',
                'table_name' => 'periodic_reviews',
                'column_name' => 'student_user_id',
                'retain_days' => 1825,
                'expiry_behaviour' => ExpiryBehaviour::Delete->value,
                'erasure_mode' => ErasureMode::Delete,
            ],
            [
                'key' => 'report_card',
                'subject_roles' => ['student'],
                'label' => 'كشوف تقديراتك',
                'purpose' => 'سجلُّ تقديرك في كلّ فترة عبرَ مدرّسيك جميعاً.',
                'audience' => 'الطالب · وليّ أمره المخوَّل بالنتائج',
                'is_required' => false,
                'owning_module' => 'community',
                'table_name' => 'report_cards',
                'column_name' => 'student_user_id',
                // Five years, matching `exam_attempt`: the card is the summary of
                // the same term those attempts belong to, and two different
                // durations would leave a card citing marks that no longer exist.
                'retain_days' => 1825,
                'expiry_behaviour' => ExpiryBehaviour::Delete->value,
                'erasure_mode' => ErasureMode::Delete,
            ],
            /*
            | ⚠️ THE TEACHER'S ROW, NOT THE STUDENT'S — `author_user_id`, and the
            | student's copy of the same words is a `notifications` row that
            | Notifications already owns. Two categories over one message on
            | purpose: the announcement is the teacher's outbound record and it
            | outlives the feed entries it produced.
            |
            | ⚠️ AND IT ARRIVED SILENTLY. Phase 8 added this table inside a module
            | that was already registered, and `PersonalDataContractCoverageTest`
            | is a per-MODULE guard — its own docblock says so — so the suite
            | stayed green over an author column with no export path and no
            | expiry. The table-level version of that check was measured before
            | this line was written: it lights up forty-two tables across every
            | module, which is the guard-silenced-by-exemptions shape the file
            | already rejected once. Recorded rather than half-built.
            */
            [
                'key' => 'announcement',
                'subject_roles' => ['teacher'],
                'label' => 'الإعلانات التي نشرتَها',
                'purpose' => 'لتبلّغ طلابك أمراً يخصّ الصفَّ أو الحصّة.',
                'audience' => 'طلاب المدرّس المعنيّون بنطاق الإعلان',
                'is_required' => false,
                'owning_module' => 'community',
                'table_name' => 'announcements',
                'column_name' => 'author_user_id',
                // Two years, matching `chat_message`: an announcement is the same
                // conversation addressed to a class instead of to one person, and
                // two durations over one exchange leave a reply citing a notice
                // that no longer exists.
                'retain_days' => 730,
                'expiry_behaviour' => ExpiryBehaviour::Delete->value,
                'erasure_mode' => ErasureMode::Delete,
            ],

            // ── Store (spec 011) ──────────────────────────────────────
            [
                'key' => 'store_purchase',
                'subject_roles' => ['student', 'parent'],
                'label' => 'مشترياتك من المتجر',
                'purpose' => 'إثباتُ ما اشتريتَه ومتى — ولفتحِ الكتابِ الرقميِّ الذي دفعتَ ثمنَه.',
                'audience' => 'إدارة المنصّة · المدرّس البائع',
                'is_required' => true,
                'owning_module' => 'store',
                'table_name' => 'store_orders',
                'column_name' => 'buyer_user_id',
                // ⚠️ A SALE IS A LEGAL RECORD, so no sweep touches it — the same
                // reasoning as `payment_record`, and the same consequence: erasure
                // severs the identity at the `users` row rather than deleting the
                // purchase. It is ALSO what entitles the buyer to open the file
                // they paid for, so a duration here would take a book away from
                // somebody who owns it.
                'retain_days' => null,
                'expiry_behaviour' => null,
                'erasure_mode' => ErasureMode::Anonymise,
            ],
            [
                'key' => 'shipping_address',
                'subject_roles' => ['student', 'parent'],
                'label' => 'عنوان الشحن',
                'purpose' => 'لإيصالِ النسخةِ المطبوعةِ إلى الباب.',
                'audience' => 'المدرّس البائع · شركة الشحن',
                'is_required' => false,
                'owning_module' => 'store',
                'table_name' => 'shipments',
                'column_name' => 'recipient_name',
                // Two years. It is a place where a child lives, no invariant
                // counts it, and nobody reads it again once the parcel arrives.
                // The ROW survives — the purchase still shows something was
                // posted — and only the address inside it is cleared.
                'retain_days' => 730,
                'expiry_behaviour' => ExpiryBehaviour::Anonymise->value,
                'erasure_mode' => ErasureMode::Anonymise,
            ],

            // ── Whiteboard (spec 039) ─────────────────────────────────
            /*
            | Who authored a board. The drawings are the academy's teaching
            | material (constitution I), so nothing sweeps them and erasure
            | re-points the author to the workspace owner rather than deleting a
            | lesson's preparation (`WhiteboardPersonalData`).
            */
            [
                'key' => 'whiteboard_board',
                'subject_roles' => ['teacher'],
                'label' => 'السبّورات التي أعددتَها',
                'purpose' => 'لتعرفَ الأكاديميةُ مَن أعدَّ كلَّ سبّورة، ومَن يعدّلُها الآن.',
                'audience' => 'الأكاديمية التي تدرّس فيها',
                'is_required' => true,
                'owning_module' => 'whiteboard',
                'table_name' => 'boards',
                'column_name' => 'owner_user_id',
                'retain_days' => null,
                'expiry_behaviour' => null,
                'erasure_mode' => ErasureMode::Anonymise,
            ],
            // The academy's shared board library (2026-10-05): who shared each shape.
            [
                'key' => 'whiteboard_library_item',
                'subject_roles' => ['teacher'],
                'label' => 'الأشكال التي شاركتَها في مكتبة الأكاديمية',
                'purpose' => 'ليعرفَ زملاؤك مَن شاركَ الشكل، وليحذفَه مَن شاركه.',
                'audience' => 'مدرّسو الأكاديمية التي تدرّس فيها',
                'is_required' => true,
                'owning_module' => 'whiteboard',
                'table_name' => 'board_library_items',
                'column_name' => 'created_by_user_id',
                'retain_days' => null,
                'expiry_behaviour' => null,
                'erasure_mode' => ErasureMode::Anonymise,
            ],

            // ── Schools (spec 041 · A9) ───────────────────────────────
            /*
            | ⚠️ `student_school` IS IDENTITY'S, NOT SCHOOLS': the two columns sit
            | on `student_profiles`, and `IdentityPersonalData` clears them with
            | the rest of the profile. Its erasure mode is therefore `Anonymise`
            | like every Identity category — one `Delete` among them and
            | `ExecuteDataErasure::modeFor()` falls back to `Retain` for the whole
            | module, erasing no student at all (`ErasureModeAgreementTest`).
            */
            [
                'key' => 'student_school',
                'subject_roles' => ['student'],
                'label' => 'مدرستك ومسارك الدراسي',
                'purpose' => 'لنعرضَ لك كتبَ مدرستِك وصفِّك ومسارِك.',
                'audience' => 'الطالب · وليّ أمره · إدارة المنصّة',
                'is_required' => true,
                'owning_module' => 'identity',
                'table_name' => 'student_profiles',
                'column_name' => 'school_id',
                // Held while the account is: it is a fact about the student
                // today, and the profile row it sits on has no age of its own.
                'retain_days' => null,
                'expiry_behaviour' => null,
                'erasure_mode' => ErasureMode::Anonymise,
            ],
            [
                'key' => 'school_suggestion',
                'subject_roles' => ['student'],
                'label' => 'أسماء المدارس التي اقترحتَها',
                'purpose' => 'لنضيفَ مدرستَك إلى القائمة إن لم تكن فيها.',
                'audience' => 'إدارة المنصّة',
                'is_required' => false,
                'owning_module' => 'schools',
                'table_name' => 'school_suggestions',
                'column_name' => 'student_user_id',
                // A year after the DECISION; a pending one never ages out.
                'retain_days' => 365,
                'expiry_behaviour' => ExpiryBehaviour::Delete->value,
                'erasure_mode' => ErasureMode::Delete,
            ],
            [
                'key' => 'broken_link_report',
                'subject_roles' => ['student', 'parent', 'teacher'],
                'label' => 'بلاغاتك عن روابط كتب لا تعمل',
                'purpose' => 'لنُصلحَ الرابطَ المعطَّل.',
                'audience' => 'إدارة المنصّة',
                'is_required' => false,
                'owning_module' => 'schools',
                'table_name' => 'school_link_reports',
                'column_name' => 'reporter_user_id',
                // A year after it was RESOLVED; an open report never ages out.
                'retain_days' => 365,
                'expiry_behaviour' => ExpiryBehaviour::Delete->value,
                'erasure_mode' => ErasureMode::Delete,
            ],
            [
                'key' => 'teacher_school',
                'subject_roles' => ['teacher'],
                'label' => 'المدارس التي تدرّس فيها',
                'purpose' => 'لنعرضَ لك كتبَ مدارسِك في مراحلِك.',
                'audience' => 'المدرّس وحدَه · إدارة المنصّة',
                'is_required' => false,
                'owning_module' => 'schools',
                'table_name' => 'school_teacher',
                'column_name' => 'teacher_profile_id',
                // Held while the teacher keeps it; they remove it themselves.
                'retain_days' => null,
                'expiry_behaviour' => null,
                'erasure_mode' => ErasureMode::Delete,
            ],

            // ── Analytics (spec 011 · US6) ────────────────────────────
            /*
            | ⚠️ ONE ROW FOR ONE TABLE, AND IT IS WHAT TAKES `Analytics` OFF
            | `PersonalDataContractCoverageTest`'s EXEMPTION LIST. That list
            | carried «Analytics — has no `Schema::create` of its own», which
            | stopped being true the moment `report_subscriptions` landed; an
            | exemption whose stated reason has expired is a guard passing over a
            | lie.
            |
            | `Delete` on both counts, and unusually easy to justify: the row is a
            | preference, not a record of anything that happened. Nobody's rights
            | depend on remembering that somebody once asked for a weekly report,
            | and no invariant counts it.
            */
            [
                'key' => 'report_subscription',
                'subject_roles' => ['student', 'teacher', 'parent'],
                'label' => 'اشتراكك في التقارير المجدولة',
                'purpose' => 'لإرسالِ أرقامِ المنصّةِ التي طلبتَها في موعدِها.',
                'audience' => 'إدارة المنصّة',
                'is_required' => false,
                'owning_module' => 'analytics',
                'table_name' => 'report_subscriptions',
                'column_name' => 'user_id',
                'retain_days' => 730,
                'expiry_behaviour' => ExpiryBehaviour::Delete->value,
                'erasure_mode' => ErasureMode::Delete,
            ],
        ];
    }
}
