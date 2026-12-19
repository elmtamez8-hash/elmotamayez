<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Analytics\Filament\Widgets\GrowthChartWidget;
use App\Modules\Analytics\Filament\Widgets\MoneyPulseWidget;
use App\Modules\Analytics\Filament\Widgets\PlatformPulseWidget;
use App\Modules\Analytics\Filament\Widgets\RegionSpreadWidget;
use App\Modules\Analytics\Filament\Widgets\RevenueChartWidget;
use App\Modules\Analytics\Filament\Widgets\StudentMoneyWidget;
use App\Modules\Analytics\Filament\Widgets\StudentPerformanceWidget;
use App\Modules\Analytics\Filament\Widgets\TopTeachersWidget;
use App\Modules\Analytics\Filament\Widgets\TrustPulseWidget;
use App\Modules\Analytics\Filament\Widgets\ViolationsWidget;
use App\Modules\Assessments\Models\Attempt;
use App\Modules\Assessments\Models\Exam;
use App\Modules\Community\Models\ModerationAction;
use App\Modules\Courses\Models\Course;
use App\Modules\Learning\Models\Enrollment;
use App\Modules\LiveSessions\Models\ClassSession;
use App\Modules\LiveSessions\Models\ClassSessionFeedback;
use App\Modules\Marketplace\Models\Complaint;
use App\Modules\Marketplace\Models\Review;
use App\Modules\Marketplace\Models\Subject;
use App\Modules\Marketplace\Models\TeacherProfile;
use App\Modules\Payments\Models\CreditBalance;
use App\Modules\Payments\Models\Order;
use App\Modules\Payments\Models\PaymentTransaction;
use App\Modules\Tenancy\Models\Workspace;
use App\Shared\Support\CountedNoun;
use App\Shared\Support\WorkspaceContext;
use Database\Seeders\RolesAndPermissionsSeeder;
use Filament\Facades\Filament;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Filament\Widgets\Widget;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

/*
| لوحةُ المؤشّرات — القراءةُ الحيّةُ للمنصّة.
|
| ⚠️ **مساحتانِ دائماً، ومديرٌ تُشيرُ `last_workspace_id` عندَه إلى إحداهما.**
| `WorkspaceContext::id()` يرتدُّ إلى ذلك العمودِ لكلِّ مستخدمٍ بمن فيهم مديرُ
| المنصّة، فقراءةٌ بقيَ عليها النطاقُ تعرضُ أرقامَ مساحةٍ واحدةٍ على أنّها أرقامُ
| المنصّة — **وتمرُّ خضراءَ في تجهيزةٍ بمساحةٍ واحدة**. سطرٌ واحدٌ في ٠٢٤ (إسنادُ
| مساحةٍ لموظّفِ المال) كشفَ خمسَ طبقاتٍ من هذا العطلِ بعينِه.
*/

beforeEach(function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);

    [$this->alpha] = $this->createWorkspaceWithOwner(['name' => 'أكاديميّة ألف']);
    [$this->beta] = $this->createWorkspaceWithOwner(['name' => 'أكاديميّة باء']);

    $this->admin = User::factory()->create(['is_super_admin' => true]);

    // ⚠️ هذا السطرُ هو ما يُسلِّحُ التجهيزةَ كلَّها: بدونِه سياقُ المديرِ فارغٌ
    // والنطاقُ خاملٌ، فيمرُّ استعلامٌ منطاقٌ كأنّه غيرُ منطاق.
    $this->admin->forceFill(['last_workspace_id' => $this->alpha->getKey()])->save();

    $this->actingAs($this->admin);

    armWorkspaceFallback();
    Filament::setCurrentPanel('admin');
});

/** طالبٌ في مساحةٍ بعينِها، مع كورسٍ وتسجيل. */
function insightStudent(Workspace $workspace, string $first = 'طالب'): User
{
    $test = test();

    $student = User::factory()->create(['platform_role' => 'student', 'first_name' => $first]);

    app(WorkspaceContext::class)->forWorkspace($workspace, function () use ($workspace, $student): void {
        $course = Course::factory()->create(['workspace_id' => $workspace->getKey()]);

        Enrollment::query()->create([
            'workspace_id' => $workspace->getKey(),
            'course_id' => $course->getKey(),
            'student_user_id' => $student->getKey(),
            'status' => 'active',
            'progress_pct' => 40,
            'enrolled_at' => now(),
        ]);
    });

    $test->actingAs($test->admin);
    armWorkspaceFallback();

    return $student;
}

/**
 * ⛔ **`forget()` لا يصلحُ هنا، وهو ما جعلَ نقضَ هذا الملفِّ يمرُّ أخضرَ.**
 *
 * `WorkspaceContext::forget()` يكتبُ `resolvedId = null` **و`resolved = true`** —
 * أي يُجمِّدُ المفردةَ على الفراغ. و`WorkspaceScope::apply()` لا يُضيفُ شرطاً حينَ
 * يكونُ المعرِّفُ فارغاً، فالنطاقُ يصيرُ **خاملاً**: حذفُ
 * `withoutWorkspaceScope()` من الويدجتِ لا يُغيِّرُ رقماً واحداً، والتوكيدُ يمرُّ
 * فوقَ العطلِ الذي وُضِعَ ليمسكَه.
 *
 * قِيسَ 2026-09-04: بحذفِ التخطّي بقيَ الاختبارُ أخضرَ، والمِسبارُ أظهرَ
 * `ctx=null` و`scoped == bare == 3`.
 *
 * إسقاطُ المفردةِ من الحاويةِ يُعيدُ الحلَّ من الصفرِ — فيرتدُّ إلى
 * `users.last_workspace_id` كما يفعلُ الإنتاجُ تماماً، ويصيرُ النطاقُ حيّاً.
 */
function armWorkspaceFallback(): void
{
    app()->forgetInstance(WorkspaceContext::class);
}

/**
 * ويدجتاتُ المنصّةِ التسعة — قائمةٌ واحدةٌ يقرؤها التوكيدانِ معاً.
 *
 * ⚠️ نسختانِ من قائمةٍ واحدةٍ تفترقانِ عندَ أوّلِ ويدجتٍ يُضاف، فيبقى الجديدُ
 * محروساً في أحدِ الاختبارَينِ ومكشوفاً في الآخر.
 *
 * @return list<class-string<Widget>>
 */
function platformWidgets(): array
{
    return [
        PlatformPulseWidget::class,
        MoneyPulseWidget::class,
        TrustPulseWidget::class,
        RevenueChartWidget::class,
        GrowthChartWidget::class,
        StudentPerformanceWidget::class,
        StudentMoneyWidget::class,
        TopTeachersWidget::class,
        ViolationsWidget::class,
        RegionSpreadWidget::class,
    ];
}

it('shows the teacher none of the platform widgets on the dashboard they share', function (): void {
    $owner = $this->alpha->owner;
    $this->actingAs($owner);
    $this->setCurrentWorkspace($this->alpha, $owner);

    /*
    | ⛔ هذا هو الحارسُ كلُّه. الويدجتاتُ مسجَّلةٌ على لوحةِ `/admin` المشتركةِ التي
    | يصلُها كلُّ مدرّس، و`Page::filterVisibleWidgets()` ينادي `canView()` على كلٍّ
    | منها قبلَ التصيير — فحذفُ `PlatformWideWidget` من صنفٍ واحدٍ يُسلِّمُ كلَّ
    | مدرّسٍ أرقامَ منافسيه، بلا خطأٍ في أيِّ مكان.
    */
    foreach (platformWidgets() as $widget) {
        expect($widget::canView())->toBeFalse();
    }
});

it('counts both academies, not the one the reader falls back into', function (): void {
    insightStudent($this->alpha);
    insightStudent($this->beta);
    insightStudent($this->beta);

    $rendered = Livewire::test(PlatformPulseWidget::class)->assertSuccessful()->html();

    /*
    | ⛔ التوكيدُ على **الجملةِ كاملةً**، لا على الرقمِ وحدَه.
    |
    | `toContain('3')` كان يمرُّ فوقَ الحذفِ التامِّ لـ`withoutWorkspaceScope()`:
    | الرقمُ ٣ موجودٌ في الصفحةِ على أيِّ حال — في عدَّةِ الطلابِ غيرِ المنطاقةِ
    | وفي معرِّفِ Livewire — فالتوكيدُ كان يقيسُ وجودَ محرفٍ لا صحّةَ قراءة. قِيسَ
    | بالنقضِ قبلَ الشحن: بحذفِ التخطّي بقيَ أخضرَ.
    |
    | ومع النطاقِ يقرأُ العدّادُ ١ — تسجيلَ «ألف» وحدَه، وهي المساحةُ التي يرتدُّ
    | إليها `last_workspace_id` عندَ المدير.
    */
    expect($rendered)->toContain('3 منهم يدرسون الآن')
        ->and($rendered)->not->toContain('1 منهم يدرسون الآن');
});

it('never adds two currencies into one number', function (): void {
    foreach ([['QAR', 48000], ['USD', 4999]] as [$currency, $amount]) {
        $order = Order::query()->create([
            'workspace_id' => $this->beta->getKey(),
            'user_id' => User::factory()->create()->getKey(),
            'amount_minor' => $amount,
            'currency' => $currency,
            'status' => 'approved',
        ]);

        PaymentTransaction::query()->create([
            'workspace_id' => $this->beta->getKey(),
            'order_id' => $order->getKey(),
            'provider' => 'manual',
            'amount_minor' => $amount,
            'currency' => $currency,
            'status' => 'captured',
            'reference' => 'TRX-'.$currency,
        ]);
    }

    $rendered = Livewire::test(MoneyPulseWidget::class)->assertSuccessful()->html();

    /*
    | ⚠️ التوكيدُ على العملتَينِ معاً **وعلى غيابِ المجموع**: ‏٥٢٩٫٩٩ رقمٌ صحيحُ
    | الحساب ولا معنى له، وهو ما كان سيُعرَضُ بثقةٍ على شاشةِ إدارة.
    */
    expect($rendered)->toContain('480.00 ر.ق')
        ->and($rendered)->toContain('49.99 دولار')
        ->and($rendered)->not->toContain('529.99')
        /*
        | ⚠️ وعدّادانِ منفصلان، لا سطرٌ واحدٌ يضمُّهما. «‏99.98 USD · 480.00 QAR»
        | شُحِنَ وأُبلِغَ عنه «غيرُ مفهوم»: رقمانِ لعملتَينِ في خانةٍ واحدةٍ يُقرآنِ
        | مجموعاً، وهو الوهمُ الذي مُنِعَ الجمعُ لأجلِه.
        */
        ->and($rendered)->not->toContain('ر.ق ·')
        ->and($rendered)->toContain('المحصَّل — ريال قطري');
});

it('says there are no ratings yet instead of printing a zero', function (): void {
    $rendered = Livewire::test(TrustPulseWidget::class)->assertSuccessful()->html();

    // ⚠️ «٠٫٠٠ / 5» عن منصّةٍ لم يُقيَّمْ فيها أحدٌ حكمٌ كاذبٌ على المدرّسين.
    expect($rendered)->toContain('لا تقييمات بعد')
        ->and($rendered)->not->toContain('0.00 / 5');
});

it('ranks students across academies and keeps the never-examined out of the bottom list', function (): void {
    $strong = insightStudent($this->alpha, 'مجتهد');
    $weak = insightStudent($this->beta, 'متعثّر');
    $untested = insightStudent($this->beta, 'جديد');

    foreach ([[$strong, 90], [$weak, 30]] as [$student, $score]) {
        $enrollment = Enrollment::query()->withoutWorkspaceScope()
            ->where('student_user_id', $student->getKey())->sole();

        $exam = Exam::factory()->create(['workspace_id' => $enrollment->workspace_id]);

        Attempt::query()->create([
            'workspace_id' => $enrollment->workspace_id,
            'exam_id' => $exam->getKey(),
            'enrollment_id' => $enrollment->getKey(),
            'student_user_id' => $student->getKey(),
            'status' => 'graded',
            'is_practice' => false,
            'score' => $score,
            'max_score' => 100,
            // ⚠️ `random_seed` ليس فارغاً في الهجرة: ترتيبُ الأسئلةِ لهذه الورقةِ
            // مُثبَتٌ عندَ البدءِ لا مُعادٌ عندَ كلِّ فتح.
            'random_seed' => 1234,
        ]);
    }

    // ⚠️ `loadTable()`: جدولُ Filament مؤجَّلُ التحميل، فبدونِه لا يُنفَّذُ
    // مُنسِّقُ عمودٍ واحدٍ ويمرُّ التوكيدُ فوقَ العطلِ نفسِه.
    Livewire::test(StudentPerformanceWidget::class)
        ->loadTable()
        ->assertSuccessful()
        /*
        | ⚠️ `inOrder` على **مفاتيحِ الصفوف** لا `assertSeeInOrder` على النصّ:
        | لقطةُ Livewire هي JSON، والعربيّةُ فيها مهروبةٌ `\u` — فإبرةٌ عربيّةٌ
        | لا تُطابِقُ شيئاً مهما كانت الحمولة. عائلةُ `getContent()` نفسُها التي
        | جعلَت ملفَّ تسريبٍ كاملاً يمرُّ خضراءَ فوقَ استجابةٍ تُسرِّبُ كلَّ شيء.
        */
        ->assertCanSeeTableRecords([$strong, $weak, $untested])
        ->assertCanSeeTableRecords([$strong, $weak], inOrder: true);

    /*
    | ⚠️ «الأدنى» يشترطُ ورقةً مصحَّحة. بدونِ الشرطِ يتصدّرُ الطالبُ الذي لم يجلسْ
    | لامتحانٍ قطُّ قائمةَ المتأخّرين — وهو عكسُ ما تُبحَثُ عنه.
    */
    Livewire::test(StudentPerformanceWidget::class)
        ->filterTable('rank', 'bottom')
        ->loadTable()
        ->assertCanSeeTableRecords([$weak, $strong])
        ->assertCanNotSeeTableRecords([$untested]);
});

it('separates the biggest payers from the students in arrears', function (): void {
    $payer = insightStudent($this->alpha, 'دافع');
    $debtor = insightStudent($this->beta, 'مدين');

    $order = Order::query()->create([
        'workspace_id' => $this->alpha->getKey(),
        'user_id' => $payer->getKey(),
        'amount_minor' => 48000,
        'currency' => 'QAR',
        'status' => 'approved',
    ]);

    PaymentTransaction::query()->create([
        'workspace_id' => $this->alpha->getKey(),
        'order_id' => $order->getKey(),
        'provider' => 'manual',
        'amount_minor' => 48000,
        'currency' => 'QAR',
        'status' => 'captured',
        'reference' => 'TRX-PAYER',
    ]);

    CreditBalance::factory()->create([
        'workspace_id' => $this->beta->getKey(),
        'student_user_id' => $debtor->getKey(),
        'remaining_credits' => -3,
        'negative_since' => now()->subDays(20),
    ]);

    Livewire::test(StudentMoneyWidget::class)
        ->loadTable()
        ->assertSuccessful()
        ->assertCanSeeTableRecords([$payer]);

    Livewire::test(StudentMoneyWidget::class)
        ->filterTable('lens', 'defaulters')
        ->loadTable()
        ->assertCanSeeTableRecords([$debtor])
        ->assertCanNotSeeTableRecords([$payer]);
});

/** طالبٌ دفعَ مبلغاً مُلتقَطاً بعملةٍ واحدةٍ أو أكثر. */
function paidStudent(Workspace $workspace, string $first, array $payments): User
{
    $student = User::factory()->create(['platform_role' => 'student', 'first_name' => $first]);

    foreach ($payments as $i => [$amount, $currency]) {
        $order = Order::query()->withoutWorkspaceScope()->create([
            'workspace_id' => $workspace->getKey(),
            'user_id' => $student->getKey(),
            'amount_minor' => $amount,
            'currency' => $currency,
            'status' => 'approved',
        ]);

        PaymentTransaction::query()->withoutWorkspaceScope()->create([
            'workspace_id' => $workspace->getKey(),
            'order_id' => $order->getKey(),
            'provider' => 'manual',
            'amount_minor' => $amount,
            'currency' => $currency,
            'status' => 'captured',
            'reference' => 'TRX-'.$student->getKey().'-'.$i,
        ]);
    }

    return $student;
}

/*
| ⚠️ The per-currency line is a column body, and a column body runs once per
| row — a query inside it is an N+1 by construction, paid again on every page,
| sort and search. The totals for the visible page are read in one query.
*/
it('reads the paid line of every visible student in one query, and keeps each student’s own', function (): void {
    paidStudent($this->alpha, 'أ', [[12345, 'QAR'], [67890, 'EGP']]);

    Livewire::test(StudentMoneyWidget::class)->loadTable()->assertSuccessful();

    DB::flushQueryLog();
    DB::enableQueryLog();
    Livewire::test(StudentMoneyWidget::class)->loadTable()->assertSuccessful();
    $withOne = count(DB::getQueryLog());
    DB::disableQueryLog();

    paidStudent($this->beta, 'ب', [[11111, 'QAR']]);
    paidStudent($this->beta, 'ج', [[22222, 'QAR']]);
    paidStudent($this->alpha, 'د', [[33333, 'EGP']]);

    DB::flushQueryLog();
    DB::enableQueryLog();
    $html = Livewire::test(StudentMoneyWidget::class)->loadTable()->assertSuccessful()->html();
    $withFour = count(DB::getQueryLog());
    DB::disableQueryLog();

    expect($withFour)->toBe($withOne);

    foreach (['123.45', '678.90', '111.11', '222.22', '333.33'] as $amount) {
        expect($html)->toContain($amount);
    }
});

it('draws the region chart without reading the rest of the platform report', function (): void {
    Livewire::test(RegionSpreadWidget::class)->assertSuccessful();

    DB::flushQueryLog();
    DB::enableQueryLog();
    Livewire::test(RegionSpreadWidget::class)->assertSuccessful();
    $queries = collect(DB::getQueryLog())->pluck('query');
    DB::disableQueryLog();

    // The chart is the regions alone; the top teachers and students belong to
    // the full report and were read here only to be thrown away.
    expect($queries->filter(fn (string $sql): bool => str_contains($sql, 'teacher_profiles')
        || str_contains($sql, 'leaderboard_entries'))->all())->toBe([]);
});

it('counts a teacher students inside the filtered subject, not their whole roll', function (): void {
    $physics = Subject::query()->firstOrCreate(
        ['slug' => 'physics-insight'],
        ['name' => 'الفيزياء', 'is_active' => true, 'sort_order' => 90],
    );

    $teacher = User::factory()->create(['platform_role' => 'teacher']);

    $profile = TeacherProfile::factory()->create([
        'workspace_id' => $this->alpha->getKey(),
        'user_id' => $teacher->getKey(),
    ]);

    $profile->subjects()->attach($physics->getKey());

    // كورسانِ لمدرّسٍ واحد: واحدٌ في الفيزياء وواحدٌ في مادّةٍ أخرى.
    foreach ([[$physics->getKey(), 'فيزيائيّ'], [null, 'آخر']] as [$subjectId, $name]) {
        $course = Course::factory()->create([
            'workspace_id' => $this->alpha->getKey(),
            'teacher_profile_id' => $profile->getKey(),
            'subject_id' => $subjectId ?? Subject::query()->where('id', '!=', $physics->getKey())->value('id'),
        ]);

        Enrollment::query()->create([
            'workspace_id' => $this->alpha->getKey(),
            'course_id' => $course->getKey(),
            'student_user_id' => User::factory()->create(['platform_role' => 'student', 'first_name' => $name])->getKey(),
            'status' => 'active',
            'enrolled_at' => now(),
        ]);
    }

    Livewire::test(TopTeachersWidget::class)
        ->loadTable()
        ->assertSuccessful()
        ->assertCanSeeTableRecords([$profile]);

    /*
    | ⚠️ اثنانِ بلا مرشِّحٍ وواحدٌ تحتَ «الفيزياء». عدَدٌ ثابتٌ بجانبِ مرشِّحٍ يجعلُ
    | مدرّسَ ثلاثِ موادَّ يتصدّرُ قائمةَ الفيزياءِ بطلابِ الرياضيّات.
    | ⚠️ والتحقّقُ من القيمةِ نفسِها: `assertCanSeeTableRecords` يمرُّ على عدَدٍ
    | خاطئٍ تماماً كما يمرُّ على صحيح.
    */
    $narrowed = Livewire::test(TopTeachersWidget::class)
        ->filterTable('subject', $physics->getKey())
        ->loadTable();

    $rows = $narrowed->instance()->getTable()->getRecords();

    expect((int) $rows->first()?->getAttribute('students'))->toBe(1);
});

it('shows a complaint raised in an academy the reader does not belong to', function (): void {
    $profile = TeacherProfile::factory()->create(['workspace_id' => $this->beta->getKey()]);

    $complaint = Complaint::query()->create([
        'workspace_id' => $this->beta->getKey(),
        'teacher_profile_id' => $profile->getKey(),
        'reported_by' => User::factory()->create()->getKey(),
        'reason' => 'تأخّر عن الحصص مرّتين.',
        'status' => 'pending',
    ]);

    Livewire::test(ViolationsWidget::class)
        ->loadTable()
        ->assertSuccessful()
        ->assertCanSeeTableRecords([$complaint])
        ->assertSee('قيد البتّ');
});

/**
 * ⚠️ الشاشةُ الرئيسيّةُ هي المكان، ولا صفحةَ ثانيةً تحتَها.
 *
 * التسجيلُ في `->widgets([])` هو ما يجعلُ اللوحةَ تعرضُ شيئاً؛ صنفٌ مبنيٌّ ولا
 * يُسجَّلُه أحدٌ ملفٌّ لا شاشة — وهو ما شُحِنَ أوّلَ مرّةٍ خلفَ صفحةٍ منفصلةٍ لا
 * يجدُها أحد. هذا التوكيدُ يسقطُ في اللحظةِ التي يُحذَفُ فيها سطرُ التسجيل.
 */
it('registers every platform widget on the dashboard itself', function (): void {
    $shared = Filament::getPanel('admin')->getWidgets();

    foreach (platformWidgets() as $widget) {
        expect($shared)->toContain($widget);
    }
});

/**
 * Every SQL statement the callback runs, as text.
 *
 * @return list<string>
 */
function sqlRunBy(Closure $callback): array
{
    $queries = [];

    DB::listen(function ($event) use (&$queries): void {
        $queries[] = $event->sql;
    });

    $callback();

    return $queries;
}

/**
 * The value and description of each stat a widget draws, in order.
 *
 * @return list<array{0: string, 1: string}>
 */
function statLines(string $widget): array
{
    $instance = Livewire::test($widget)->assertSuccessful()->instance();

    /** @var list<Stat> $stats */
    $stats = (fn (): array => $this->getStats())->call($instance);

    return array_map(
        fn (Stat $stat): array => [(string) $stat->getValue(), (string) $stat->getDescription()],
        $stats,
    );
}

/** A mixed platform: every count the pulse widgets draw has a part that differs from its whole. */
function mixedPlatform(Workspace $alpha, Workspace $beta): void
{
    insightStudent($alpha);
    insightStudent($beta);
    $dropped = insightStudent($beta);
    Enrollment::query()->withoutWorkspaceScope()->where('student_user_id', $dropped->getKey())
        ->update(['status' => 'expired']);

    foreach ([$alpha, $beta] as $workspace) {
        app(WorkspaceContext::class)->forWorkspace($workspace, function () use ($workspace, $beta): void {
            $id = ['workspace_id' => $workspace->getKey()];

            $approved = TeacherProfile::factory()->create([...$id, 'approval_status' => TeacherProfile::STATUS_APPROVED]);
            TeacherProfile::factory()->create($id);
            TeacherProfile::factory()->create([...$id, 'approval_status' => TeacherProfile::STATUS_APPROVED])->delete();

            Course::factory()->published()->create($id);
            Course::factory()->published()->create($id)->delete();

            ClassSession::factory()->create([...$id, 'teacher_profile_id' => $approved->getKey(), 'status' => 'completed',
                'starts_at' => now()->subDays(2), 'ends_at' => now()->subDays(2)->addHour()]);
            ClassSession::factory()->create([...$id, 'teacher_profile_id' => $approved->getKey()]);
            ClassSession::factory()->create([...$id, 'teacher_profile_id' => $approved->getKey(), 'status' => 'scheduled',
                'starts_at' => now()->subDay(), 'ends_at' => now()->subDay()->addHour()]);

            foreach ([5, 4] as $rating) {
                Review::factory()->create([...$id, 'teacher_profile_id' => $approved->getKey(), 'rating' => $rating]);
            }
            ClassSessionFeedback::factory()->create([...$id, 'rating' => $workspace->is($beta) ? 2 : 5]);

            foreach (['confirmed', 'pending', 'pending', 'dismissed'] as $status) {
                Complaint::factory()->create([...$id, 'teacher_profile_id' => $approved->getKey(), 'status' => $status]);
            }
            ModerationAction::factory()->create();
        });
    }

    CreditBalance::factory()->create(['workspace_id' => $alpha->getKey(), 'student_user_id' => User::factory()->create()->getKey(),
        'remaining_credits' => -3, 'negative_since' => now()->subDays(4)]);
    $twice = User::factory()->create();
    CreditBalance::factory()->create(['workspace_id' => $beta->getKey(), 'student_user_id' => $twice->getKey(),
        'remaining_credits' => -2, 'negative_since' => now()->subDays(9)]);
    CreditBalance::factory()->create(['workspace_id' => $alpha->getKey(), 'student_user_id' => $twice->getKey(),
        'remaining_credits' => -1, 'negative_since' => now()->subDays(1)]);
    CreditBalance::factory()->create(['workspace_id' => $beta->getKey(), 'student_user_id' => User::factory()->create()->getKey(),
        'remaining_credits' => 6]);
}

/*
| ⚠️ The pulse widgets fold each table's pair of counts into one conditional
| aggregate. The numbers are pinned against the original one-count-per-number
| form, run here beside the widget, over a platform where every part differs
| from its whole — so a CASE that matches everything, or a dropped soft-delete
| scope, shows up as a wrong number rather than passing over equal ones.
*/
it('draws the same pulse numbers from one query per table', function (): void {
    mixedPlatform($this->alpha, $this->beta);

    $pulse = statLines(PlatformPulseWidget::class);
    $trust = statLines(TrustPulseWidget::class);
    $money = statLines(MoneyPulseWidget::class);

    $sessions = ClassSession::query()->withoutWorkspaceScope();
    $upcoming = (clone $sessions)->where('status', 'scheduled')->where('starts_at', '>=', now())->count();

    expect($pulse)->toBe([
        [number_format(User::query()->where('platform_role', 'student')->count()),
            Enrollment::query()->withoutWorkspaceScope()->where('status', 'active')->distinct()->count('student_user_id').' منهم يدرسون الآن'],
        [number_format(TeacherProfile::query()->withoutWorkspaceScope()->count()),
            TeacherProfile::query()->withoutWorkspaceScope()->where('approval_status', 'approved')->count().' معتمَدون'],
        [number_format(Course::query()->withoutWorkspaceScope()->count()),
            Course::query()->withoutWorkspaceScope()->where('status', 'published')->count().' منشورة'],
        [number_format((clone $sessions)->where('status', 'completed')->count()), CountedNoun::of($upcoming, ['one' => 'حصّة واحدة قادمة', 'two' => 'حصّتان قادمتان', 'few' => 'حصص قادمة', 'many' => 'حصّة قادمة', 'other' => 'حصّة قادمة'])],
    ])
        // Not vacuous: each part differs from its whole and from zero.
        ->and($pulse[1][1])->toBe('2 معتمَدون')
        ->and($pulse[1][0])->not->toBe('2')
        ->and($pulse[2][1])->toBe('2 منشورة')
        ->and($pulse[2][0])->not->toBe('2')
        ->and($upcoming)->toBeGreaterThan(0)
        ->and($pulse[3][0])->toBe('2');

    expect($trust)->toBe([
        ['4.50 / 5', 'من 4 تقييمات'],
        ['3.50 / 5', 'من انطباعين'],
        ['2', '4 شكاوى تنتظر البتّ'],
        ['2', 'حذفُ رسالةٍ أو منعُ كتابةٍ أو حظر'],
    ]);

    expect(end($money))->toBe(['6 حصص', 'طالبان برصيد سالب']);
});

it('reads each table behind the pulse widgets once', function (): void {
    mixedPlatform($this->alpha, $this->beta);

    $touching = fn (array $queries, string $table): int => count(array_filter(
        $queries,
        fn (string $sql): bool => str_contains($sql, 'from "'.$table.'"'),
    ));

    $pulse = sqlRunBy(fn () => Livewire::test(PlatformPulseWidget::class)->assertSuccessful());
    $trust = sqlRunBy(fn () => Livewire::test(TrustPulseWidget::class)->assertSuccessful());
    $money = sqlRunBy(fn () => Livewire::test(MoneyPulseWidget::class)->assertSuccessful());

    expect([
        'teacher_profiles' => $touching($pulse, 'teacher_profiles'),
        'courses' => $touching($pulse, 'courses'),
        'class_sessions' => $touching($pulse, 'class_sessions'),
        'reviews' => $touching($trust, 'reviews'),
        'class_session_feedback' => $touching($trust, 'class_session_feedback'),
        'complaints' => $touching($trust, 'complaints'),
        'credit_balances' => $touching($money, 'credit_balances'),
    ])->toBe([
        'teacher_profiles' => 1,
        'courses' => 1,
        'class_sessions' => 1,
        'reviews' => 1,
        'class_session_feedback' => 1,
        'complaints' => 1,
        'credit_balances' => 1,
    ]);
});

/*
| ⚠️ A native select renders its whole option list inline, so the course,
| teacher and country filters read every course, every teacher with their
| account and a DISTINCT over users on every render of both student tables —
| each sort, page and search included.
*/
it('renders the student tables without listing every course, teacher and country', function (): void {
    insightStudent($this->alpha);
    TeacherProfile::factory()->create(['workspace_id' => $this->beta->getKey()]);

    $queries = [
        ...sqlRunBy(fn () => Livewire::test(StudentPerformanceWidget::class)->loadTable()->assertSuccessful()),
        ...sqlRunBy(fn () => Livewire::test(StudentMoneyWidget::class)->loadTable()->assertSuccessful()),
    ];

    $listings = array_values(array_filter($queries, fn (string $sql): bool => str_contains($sql, 'from "teacher_profiles"')
        || str_starts_with($sql, 'select "title", "id" from "courses"')
        || (str_contains($sql, 'distinct') && str_contains($sql, '"country"'))));

    expect($listings)->toBe([]);
});

it('finds a course and a teacher of any academy by search, and names the chosen one', function (): void {
    $student = insightStudent($this->beta, 'باحث');
    $other = insightStudent($this->alpha, 'آخر');

    $course = Course::query()->withoutWorkspaceScope()
        ->whereHas('enrollments', fn ($q) => $q->withoutWorkspaceScope()->where('student_user_id', $student->getKey()))
        ->sole();
    $course->forceFill(['title' => 'كيمياء عضويّة متقدّمة'])->save();

    $teacher = User::factory()->create(['first_name' => 'منيرة', 'last_name' => 'السعدي']);
    $profile = app(WorkspaceContext::class)->forWorkspace($this->beta, fn () => TeacherProfile::factory()
        ->create(['workspace_id' => $this->beta->getKey(), 'user_id' => $teacher->getKey()]));
    $course->forceFill(['teacher_profile_id' => $profile->getKey()])->save();

    $table = Livewire::test(StudentPerformanceWidget::class)->instance()->getTable();

    // ⚠️ Beta is not the reader's fallback academy: a scoped search finds nothing.
    $courseFilter = $table->getFilter('course');
    expect(($courseFilter->getSearchResultsUsingCallback())('عضويّة'))->toBe([$course->getKey() => 'كيمياء عضويّة متقدّمة'])
        ->and(($courseFilter->getOptionLabelUsingCallback())($course->getKey()))->toBe('كيمياء عضويّة متقدّمة');

    $teacherFilter = $table->getFilter('teacher');
    expect(($teacherFilter->getSearchResultsUsingCallback())('السعدي'))->toBe([$profile->getKey() => 'منيرة السعدي'])
        ->and(($teacherFilter->getOptionLabelUsingCallback())($profile->getKey()))->toBe('منيرة السعدي');

    // The filter still narrows, and the active chip still names the choice.
    $filtered = Livewire::test(StudentPerformanceWidget::class)
        ->filterTable('course', $course->getKey())
        ->loadTable()
        ->assertCanSeeTableRecords([$student])
        ->assertCanNotSeeTableRecords([$other]);

    $labels = array_map(
        fn ($indicator): string => $indicator->getLabel(),
        $filtered->instance()->getTable()->getFilter('course')->getIndicators(),
    );
    expect($labels)->toBe(['الكورس: كيمياء عضويّة متقدّمة']);

    Livewire::test(StudentPerformanceWidget::class)
        ->filterTable('teacher', $profile->getKey())
        ->loadTable()
        ->assertCanSeeTableRecords([$student])
        ->assertCanNotSeeTableRecords([$other]);
});

it('finds a country by its Arabic name or code without reading users', function (): void {
    $qatari = insightStudent($this->alpha, 'قطري');
    $qatari->forceFill(['country' => 'QA'])->save();
    $egyptian = insightStudent($this->beta, 'مصري');
    $egyptian->forceFill(['country' => 'EG'])->save();

    foreach ([StudentPerformanceWidget::class, StudentMoneyWidget::class] as $widget) {
        $filter = Livewire::test($widget)->instance()->getTable()->getFilter('country');

        expect(($filter->getSearchResultsUsingCallback())('قطر'))->toBe(['QA' => 'قطر'])
            ->and(($filter->getSearchResultsUsingCallback())('eg'))->toBe(['EG' => 'مصر'])
            ->and(($filter->getSearchResultsUsingCallback())('عمان'))->toBe(['OM' => 'عُمان'])
            ->and(($filter->getOptionLabelUsingCallback())('QA'))->toBe('قطر');

        $filtered = Livewire::test($widget)
            ->filterTable('country', 'QA')
            ->loadTable()
            ->assertCanSeeTableRecords([$qatari])
            ->assertCanNotSeeTableRecords([$egyptian]);

        $labels = array_map(
            fn ($indicator): string => $indicator->getLabel(),
            $filtered->instance()->getTable()->getFilter('country')->getIndicators(),
        );
        expect($labels)->toBe(['البلد: قطر']);
    }
});
