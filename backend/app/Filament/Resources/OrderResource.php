<?php

declare(strict_types=1);

namespace App\Filament\Resources;

use App\Filament\Concerns\AuthorizesPagesWithCanMethods;
use App\Filament\Contracts\AwaitsDecision;
use App\Filament\NavigationGroups;
use App\Filament\Resources\OrderResource\Pages;
use App\Filament\Support\MoneyInput;
use App\Filament\Support\RecordLink;
use App\Models\User;
use App\Modules\Courses\Models\Course;
use App\Modules\Identity\Support\TwoFactorMandate;
use App\Modules\Payments\Actions\ApproveOrder;
use App\Modules\Payments\Actions\RejectOrder;
use App\Modules\Payments\Actions\ReverseCourseOrder;
use App\Modules\Payments\Actions\ReverseCreditOrder;
use App\Modules\Payments\Actions\SettleRefundDue;
use App\Modules\Payments\Enums\OrderKind;
use App\Modules\Payments\Enums\OrderStatus;
use App\Modules\Payments\Models\Order;
use App\Modules\Payments\Support\RefundNotice;
use App\Modules\Tenancy\Support\Permissions;
use App\Shared\Contracts\CohortDirectory;
use App\Shared\Contracts\CohortScheduleDirectory;
use App\Shared\Scopes\WorkspaceScope;
use App\Shared\Support\MinorUnits;
use BackedEnum;
use DomainException;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Auth\Access\Response;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\HtmlString;
use RuntimeException;
use UnitEnum;

class OrderResource extends Resource implements AwaitsDecision
{
    use AuthorizesPagesWithCanMethods;

    protected static ?string $model = Order::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedShoppingCart;

    protected static string|UnitEnum|null $navigationGroup = NavigationGroups::DECISIONS;

    protected static ?int $navigationSort = 10;

    /*
    | «اعتماد المدفوعات» على القائمة، و«الطلبات» فوقَ الجدول: البندُ في مجموعةِ
    | «ينتظر قرارك» يُسمّي القرارَ الذي يُنتظَر، والجدولُ يعرضُ كلَّ الطلباتِ
    | بحالاتِها كلِّها — فعنوانٌ يقولُ «تنتظر الاعتماد» فوقَ صفوفٍ معتمَدةٍ يكذب.
    */
    public static function getNavigationLabel(): string
    {
        return 'اعتماد المدفوعات';
    }

    /**
     * ما ينتظرُ الموظّفَ هو: طلبٌ رُفِعَ إيصالُه (`under_review`).
     *
     * ⚠️ **لا `awaitingDecision()`** مع أنّها ما يقبلُه `ApproveOrder`: `pending`
     * طلبٌ ينتظرُ أن يدفعَ الطالب، ولا شيءَ يكنسُ الطلباتِ المتروكة — فعدُّه
     * يُبقي العدّادَ فوقَ الصفرِ أبداً. قاعدةُ المالكِ نفسُها في طلباتِ
     * المدرّسين: «يعدّ اللي مستنينك إنت بس».
     */
    public static function pendingCount(): int
    {
        return Order::query()->withoutWorkspaceScope()
            ->where('status', OrderStatus::UnderReview->value)
            ->count();
    }

    /** مبالغُ دُفِعَت ويجبُ ردُّها — طابورٌ ثانٍ على الشاشةِ نفسِها. */
    public static function refundDueCount(): int
    {
        return Order::query()->withoutWorkspaceScope()
            ->where('status', OrderStatus::RefundDue->value)
            ->count();
    }

    /**
     * ⛔ **البابُ صلاحيّةُ الاعتمادِ المنصّيّة، لا `ORDERS_VIEW_ALL` (قرارُ المالكِ
     * ٢٠٢٦-٠٩-٢٨).** كانَ البابُ `OrderPolicy::viewAny()` = `ORDERS_VIEW_ALL`، وهي
     * صلاحيّةُ **مساحة**: فمسؤولُ الامتثالِ الذي يملكُ مساحةً كانَ يفتحُ هذه
     * الشاشةَ ويرى طلباتِ مساحتِه ظانّاً أنّها المنصّة — القاعدةُ المكتوبةُ في
     * `docs/gotchas/tenancy.md` §٢٩ أنّ قائمةً منصّيّةً لا يحرسُها إذنُ مساحةٍ أبداً.
     *
     * `PAYMENTS_APPROVE` و`BILLING_PURCHASE_APPROVE` لا يحملُهما دورُ مساحةٍ
     * (`RolePermissionMatrix`)، بل موظّفُ الماليّةِ ومديرُ المنصّة (`Gate::before`).
     * والبابانِ في `OrderPolicy` للـAPI باقيانِ كما هما.
     */
    private static function isOrderOfficer(): bool
    {
        $user = Auth::user();

        return $user instanceof User
            && ($user->can(Permissions::PAYMENTS_APPROVE) || $user->can(Permissions::BILLING_PURCHASE_APPROVE));
    }

    public static function canViewAny(): bool
    {
        return self::isOrderOfficer();
    }

    /**
     * ⚠️ صفحةُ الطلبِ تسألُ `canEdit()`، و`OrderPolicy` بلا `update()` — وFilament
     * يقرأُ الدالّةَ الغائبةَ «مسموح». فبلا هذا يفتحُ من أُغلِقَت عليه القائمةُ
     * أيَّ طلبٍ بعنوانِه، والاستعلامُ صارَ منصّيّاً.
     */
    public static function getEditAuthorizationResponse(Model $record): Response
    {
        return self::isOrderOfficer() ? Response::allow() : Response::deny();
    }

    public static function decisionQueueVisible(): bool
    {
        return static::canViewAny();
    }

    public static function getNavigationBadge(): ?string
    {
        if (! static::decisionQueueVisible()) {
            return null;
        }

        $pending = static::pendingCount();

        return $pending === 0 ? null : (string) $pending;
    }

    public static function getNavigationBadgeColor(): string
    {
        return 'warning';
    }

    /**
     * ⚠️ المستحَقُّ ردُّه يُقالُ هنا لا في رقمٍ ثانٍ: بندُ القائمةِ يحملُ عدّاداً
     * واحداً، وجمعُ الطابورَينِ فيه يخلطُ «اعتمِدْ» بـ«رُدَّ المال». وله بطاقتُه
     * الحمراءُ على لوحةِ «ينتظر قرارك».
     */
    public static function getNavigationBadgeTooltip(): ?string
    {
        if (! static::decisionQueueVisible()) {
            return null;
        }

        $refunds = static::refundDueCount();

        return $refunds === 0 ? null : 'مبالغ يجب ردّها: '.$refunds;
    }

    public static function getModelLabel(): string
    {
        return 'طلب';
    }

    public static function getPluralModelLabel(): string
    {
        return 'الطلبات';
    }

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('الطلب')
                    ->description('المبلغُ والمشتري والكورسُ ثابتة — تُكتَبُ عندَ إنشاءِ الطلبِ ولا تُعدَّلُ بعدَه.')
                    ->columns(2)
                    ->schema([
                        // ⚠️ `searchable()` على حقلٍ معطَّل: بدونِه القائمةُ أصليّةٌ
                        // فتُحمِّلُ كلَّ مستخدمي المنصّةِ وكلَّ كورساتِها في كلِّ عرض —
                        // ومعه يُقرَأُ الاسمُ المختارُ وحدَه.
                        Select::make('user_id')
                            ->label('المشتري')
                            ->relationship('user', 'email')
                            ->searchable()
                            ->disabled(),
                        Select::make('course_id')
                            ->label('الكورس')
                            // ⚠️ بلا نطاق: كورسُ طلبٍ من مساحةٍ أخرى كانَ يُعرَضُ فارغاً.
                            ->relationship('course', 'title', modifyQueryUsing: fn (Builder $query): Builder => $query->withoutGlobalScope(WorkspaceScope::class))
                            ->searchable()
                            ->disabled(),
                        // للعرضِ وحدَه (معطَّلٌ فلا يُحفَظ)، وبالوحدةِ الكبرى كبقيّةِ اللوحة.
                        MoneyInput::make('amount', fn (?Order $record): ?string => $record?->currency)
                            ->label('المبلغ')
                            ->disabled(),
                        TextInput::make('currency')
                            ->label('العملة')
                            ->disabled(),
                    ]),

                /*
                | ⛔ **المجموعةُ تختفي من الشاشةِ في اللحظةِ التي تصيرُ فيها
                | حقيقةً** — وهذا ما كانَ ناقصاً، لا حقلاً في جدولٍ أسفلَ الصفحة.
                |
                | مُنتقي المجموعةِ يعيشُ داخلَ استمارةِ الاعتمادِ وحدَها، ويُخفي
                | نفسَه بمجرّدِ أن يصيرَ للطالبِ عضويّةٌ مفتوحة
                | ({@see self::assignableCohorts()}). فبعدَ الاعتمادِ **لا شيءَ
                | في الصفحةِ كلِّها يقولُ إلى أيِّ مجموعةٍ ذهبَ الطالبُ ولا متى
                | تجتمع** — والموظّفُ الذي يسألُ «ما الذي حُجِزَ بالضبط؟» يجدُ
                | جدولَ المعاملاتِ وحدَه، وهو يجيبُ سؤالاً آخر.
                |
                | ⚠️ وهي قراءةٌ لا حقلٌ محفوظ: العضويّةُ تتغيّرُ بالنقلِ بعدَ
                | الاعتماد، فنسخةٌ مكتوبةٌ على الطلبِ تصيرُ كاذبةً عندَ أوّلِ نقل.
                |
                | ⚠️ والمواعيدُ من `CohortScheduleDirectory` نفسِه الذي يغذّي
                | المُنتقي، لا من استعلامٍ ثانٍ هنا: إملاءانِ لجدولِ مجموعةٍ
                | واحدةٍ يفترقانِ عندَ أوّلِ تعديل، وقد دفعَ هذا المستودعُ ثمنَ
                | ذلك مراراً.
                */
                Section::make('المجموعة والحصص')
                    ->description('إلى أينَ ذهبَ الطالبُ بعدَ الاعتماد، ومتى تجتمعُ مجموعتُه.')
                    ->visible(fn (Order $record): bool => self::cohortSummary($record) !== null)
                    ->schema([
                        Placeholder::make('cohort_summary')
                            ->hiddenLabel()
                            ->content(function (Order $record): string {
                                $summary = self::cohortSummary($record);

                                if ($summary === null) {
                                    return '—';
                                }

                                return implode("\n", array_filter([
                                    'المجموعة: '.$summary['name'],
                                    'المواعيد: '.$summary['schedule'],
                                    $summary['next'],
                                ]));
                            }),
                    ]),

                /*
                | ⛔ الإيصالُ لم يكن على هذه الشاشةِ إطلاقاً — والشاشةُ هي مكانُ
                | الاعتماد.
                |
                | تعليقُ المسارِ في `routes/api.php` يقولُ «`OrderResource` هو من
                | يسكُّ التوقيع، ولمن أجازَته سياسةُ `view` وحدَه»، وتعليقُ
                | {@see GrantCreditSubscription} يقولُ إنّ الاعتمادَ «خطوةٌ ثانيةٌ
                | يُفتَحُ فيها الإيصالُ ويُطابَقُ المبلغ» — و**لا كلمةَ `receipt`
                | كانت في هذا الملفِّ كلِّه**. فالموظّفُ يرفعُ الإيصالَ ثمّ لا يجدُه،
                | ويعتمدُ على بياضٍ: وهو بعينُه ما وُجِدَت خطوةُ الاعتمادِ لتمنعَه.
                |
                | ⚠️ ورابطٌ موقَّعٌ مؤقّتٌ لا مسارٌ عامّ: الملفُّ على قرصٍ خاصّ،
                | والمتصفّحُ يفتحُ الرابطَ كتنقّلٍ أعلى المستوى فلا يحملُ رأسَ
                | مصادقة. التوقيعُ يُسَكُّ هنا لمن فتحَ الصفحةَ سلفاً، وينتهي —
                | فهو إذنٌ مُنِحَ لا طريقٌ يمشي إليه أحد.
                */
                Section::make('الإيصال')
                    ->description('صورةُ التحويل كما رفعها الطالب أو الموظّف. افتحْها وطابقِ المبلغَ قبلَ الاعتماد.')
                    ->schema([
                        Placeholder::make('receipt')
                            ->hiddenLabel()
                            ->content(function (?Order $record): HtmlString|string {
                                // The LATEST, not the first: a rejected order may carry a replacement, and
                                // the collection appends rather than replaces (FR-032).
                                $media = $record?->latestReceipt();

                                if ($media === null) {
                                    return 'لا إيصالَ على هذا الطلب.';
                                }

                                $url = self::receiptUrl($record);

                                $link = '<a href="'.e($url).'" target="_blank" rel="noopener" '
                                    .'class="fi-link fi-size-sm" style="text-decoration:underline">'
                                    .e($media->file_name).' — '.number_format($media->size / 1024).' ك.ب</a>';

                                // معاينةٌ داخلَ الصفحةِ للصور: المطابقةُ عينٌ على
                                // رقمٍ، لا نقرةٌ على تبويبٍ جديد. وPDF لا يُعرَضُ
                                // في `img`، فيبقى له الرابطُ وحدَه.
                                $preview = str_starts_with((string) $media->mime_type, 'image/')
                                    ? '<img src="'.e($url).'" alt="" style="max-width:28rem;margin-top:.5rem;border-radius:.5rem">'
                                    : '';

                                return new HtmlString($link.$preview);
                            }),
                    ]),

                /*
                | ⛔ الحالةُ كانت حقلاً قابلاً للكتابة — وهو بابٌ ثانٍ للقرارِ
                | يتخطّى الإجراءَ بأكملِه، وقد استُعمِلَ فعلاً.
                |
                | حفظُ النموذجِ يكتبُ `status = approved` عبرَ `handleRecordUpdate`،
                | فلا `PaymentApproved` ولا حركةَ دفعٍ ولا `approved_by` ولا صفَّ
                | تدقيقٍ ولا إشعار — وستّةُ مستمعينَ معلَّقينَ على ذلك الحدثِ لا
                | يعملُ منها واحد: التسجيلُ وسكُّ الأرصدةِ وتفعيلُ الاشتراكِ وتسليمُ
                | المتجرِ وإتمامُ الإحالة.
                |
                | قِيسَ على الإنتاج 2026-09-04: الطلبُ ٧ (‏٤٨٠ ر.ق · أربعةُ أرصدة)
                | حالتُه «معتمَد» و`approved_by` فارغٌ و`approved_at` فارغٌ وبلا
                | حركةِ دفعٍ واحدة، و`purchased_credits = 0`. الطالبُ دفعَ ولم يأخذْ
                | شيئاً، والطلبُ يقرأُ «معتمَد» فلا يعودُ إليه أحدٌ أبداً — والتوقيعُ
                | الثلاثيُّ (حالةٌ معتمَدةٌ بلا معتمِدٍ ولا وقت) هو ما يميّزُ هذا
                | الكتبَ عن قرارٍ حقيقيّ، لأنّ {@see ApproveOrder} يكتبُ الثلاثةَ في
                | جملةٍ واحدة.
                |
                | ⚠️ `Placeholder` لا `Select::disabled()`: المعطَّلُ يعتمدُ على
                | ألّا يُرطِّبَ Filament قيمتَه، والنائبُ لا يحملُ مفتاحاً في
                | الحمولةِ أصلاً. القرارُ بالزرِّ وحدَه.
                */
                Section::make('القرار')
                    ->description('القرارُ بالزرَّينِ أعلى الصفحة — هما ما يُنشئُ التسجيلَ أو يسكُّ الأرصدة. الحالةُ هنا للقراءةِ فقط.')
                    ->schema([
                        Placeholder::make('status')
                            ->label('الحالة')
                            ->content(fn (?Order $record): string => $record === null
                                ? '—'
                                : OrderStatus::labelFor($record->status)),
                    ]),
            ]);
    }

    /**
     * القرارُ نفسُه، معروضاً على السطحَين — الجدولِ وصفحةِ الطلب.
     *
     * ⚠️ THE APPROVAL LIVES HERE, AND WITHOUT THESE TWO BUTTONS THE MOVE IS A
     * REMOVAL. `payments.approve` left the teacher's role on 2026-09-03 and the
     * teacher's own «الطلبات» screen lost its buttons with it — a permission with
     * no surface behind it is every pending transfer on the platform sitting
     * unanswered, this repository's «إذنٌ لا يصلُه رابط» wearing money.
     *
     * ⚠️ `authorize()`, NEVER A RE-DERIVED `can()`. `OrderPolicy` is where the
     * two questions are answered — a credit purchase asks
     * `billing.purchase.approve` and a course order asks `payments.approve` — and
     * a second spelling here would put one answer on the button and another at
     * the Action.
     *
     * ⚠️ AND THE ACTIONS ARE THE ACTIONS. `ApproveOrder` writes the
     * conditional-UPDATE claim, the enrolment, the audit row and the
     * notification; a status written from a panel skips all four silently.
     * Filament must produce exactly what the endpoint produces —
     * `TeacherApplicationResource`'s own standard. **قِيسَ على الإنتاج
     * 2026-09-04**: حقلُ الحالةِ في النموذجِ كان الطريقَ الثاني، وسلَكَه موظّفٌ
     * فعلاً — فبقيَ الطالبُ بلا أرصدةٍ دفعَ ثمنَها. الحقلُ صارَ نائباً للقراءةِ
     * لا حقلاً يُحفَظ.
     *
     * ⚠️ AND THE PREDICATE IS NOW `isApprovable()` (2026-09-28), which drops a
     * receipt-less `pending` order (a zero amount excepted). History, kept
     * because it is why the model owns the spelling: it was `isPending()`, and
     * before that
     * `status === 'pending'` was a SECOND one, and it hid both buttons on exactly
     * the orders that have a receipt: {@see UploadPaymentReceipt} stamps
     * `under_review`, which `ApproveOrder`'s claim accepts and this test did not.
     * So the order an officer is most likely to be deciding was the one with no
     * button on it — which is how the writable status field came to be used at
     * all.
     *
     * ⚠️ ومعروضةٌ على صفحةِ الطلبِ كذلك ({@see EditOrder::getHeaderActions()}):
     * الإيصالُ هناك، وتعليقُه يقولُ «افتحْها وطابقِ المبلغَ قبلَ الاعتماد» — وشاشةٌ
     * تطلبُ المطابقةَ ولا تحملُ زرَّ القرارِ تدفعُ القارئَ إلى أيِّ بابٍ آخرَ يجدُه.
     */
    public static function approveAction(): Action
    {
        return Action::make('approve')
            ->label('اعتمد')
            ->icon(Heroicon::OutlinedCheckCircle)
            ->color('success')
            // ⛔ `isApprovable()`, NOT `isPending()` (owner decision 2026-09-28):
            // no receipt, no approve button. Reject below keeps `isPending()` so
            // an abandoned `pending` order can still be turned down. The Action
            // refuses the same thing again — this only stops offering it.
            ->visible(fn (Order $record): bool => $record->isApprovable())
            ->authorize('approve')
                // A confirmation, because approving mints an entitlement and
                // nothing here takes it back.
            ->requiresConfirmation()
            ->modalHeading('اعتماد التحويل')
            /*
            | ⚠️ «افتحِ الإيصال» BESIDE A LINK TO IT (2026-09-26). The sentence
            | asked the officer to open a receipt the window did not carry, from
            | the orders LIST, where the only way to it was to cancel, open the
            | order and come back. The same signed link the order page mints —
            | one helper, so the two cannot disagree about the route or the ttl.
            */
            ->modalDescription(function (Order $record): HtmlString {
                $lead = 'يُنشئ هذا التسجيل أو الرصيد فوراً. ';
                $media = $record->latestReceipt();

                if ($media === null) {
                    // Reachable only by the zero-amount exception now
                    // ({@see Order::scopeApprovable()}): nothing was transferred.
                    return new HtmlString(e($lead.'لا إيصالَ على هذا الطلب لأنّ مبلغَه صفر — لا تحويلَ يُطابَق.'));
                }

                return new HtmlString(e($lead).'<a href="'.e(self::receiptUrl($record)).'" target="_blank" '
                    .'rel="noopener" class="fi-link" style="text-decoration:underline">افتحِ الإيصال</a>'
                    .e(' وطابقِ المبلغ قبل الاعتماد.'));
            })
            ->schema([
                /*
                | ٠٣٤ · FR-016 — **المجموعةُ تُختارُ في اللحظةِ نفسِها التي
                | يُعتمَدُ فيها الطلب**، لا في خطوةٍ لاحقةٍ اختياريّة: فيكونُ
                | انتظارُ الطالبِ صفراً في الحالةِ العاديّة.
                |
                | ⚠️ **ويظهرُ للكورساتِ التي لها مجموعةٌ صالحةٌ للإسنادِ وحدَها.**
                | حقلٌ مطلوبٌ على كلِّ طلبٍ يجعلُ طلبَ كورسٍ بلا مجموعاتٍ **لا
                | يُعتمَدُ أبداً** — وهو العطبُ نفسُه الذي تمنعُه FR-015، منقولاً
                | خطوةً إلى الوراء. والاشتراطُ في `ApproveOrder` لا هنا (FR-016ب).
                |
                | ⚠️ **وقراءةٌ متجاوِزةُ النطاقِ مع إعادةِ شرطِ الكورسِ بيدِك** —
                | وهذه الطبقةُ السادسةُ لعيبِ ٠٢٤: موظَّفٌ يملكُ مساحةً يفتحُ طلبَ
                | مساحةٍ أخرى فيجدُ المُنتقيَ **فارغاً**، ولأنّ الاختيارَ مطلوبٌ
                | لا يستطيعُ اعتمادَ طلبٍ مدفوعٍ إطلاقاً.
                */
                Select::make('cohort_uuid')
                    ->label('المجموعة')
                    ->required()
                    ->visible(fn (Order $record): bool => self::assignableCohorts($record) !== [])
                    ->options(fn (Order $record): array => self::assignableCohorts($record))
                    ->helperText('المفتوحةُ والمغلَقةُ غيرُ المكتمِلة. يُحجَز المقعد قبل قبض المبلغ — '
                        .'فإن امتلأت قبلك، يُرفَض الاعتماد ويبقى الطلب معلّقاً بلا خصم.'),
            ])
            ->action(function (Order $record, array $data): void {
                if (self::refusedForTwoFactor()) {
                    return;
                }

                /*
                | ⚠️ THE CATCH IS NOT DEFENSIVE PROGRAMMING — IT IS THE ONLY WAY
                | THE OFFICER LEARNS WHY. Two refusals are ORDINARY outcomes of
                | pressing this button: the race loser («اتُّخِذ القرار على هذا
                | الطلب بالفعل»), and — since spec 027 — a subscription whose
                | group filled between the order and the review (FR-026). Both
                | are `DomainException` with an Arabic sentence written for a
                | reader; uncaught they become a stack trace over the panel.
                |
                | Caught HERE and not on the page, because there are two surfaces
                | now: the orders screen and the pending-subscription queue. A
                | try/catch around one of them guards what is pressed there and
                | leaves the other bare.
                */
                try {
                    app(ApproveOrder::class)->handle(
                        $record,
                        self::actor(),
                        request()->ip(),
                        request()->userAgent(),
                        is_string($data['cohort_uuid'] ?? null) ? $data['cohort_uuid'] : null,
                    );
                } catch (DomainException $e) {
                    Notification::make()->danger()->title($e->getMessage())->persistent()->send();

                    return;
                }

                Notification::make()->success()->title('اعتُمد الطلب')->send();
            });
    }

    /**
     * The receipt's signed, short-lived link — minted for a reader already on
     * a screen the `view` policy admitted (the route's own comment says so).
     */
    public static function receiptUrl(Order $record): string
    {
        return URL::temporarySignedRoute(
            'orders.receipt',
            now()->addMinutes(15),
            ['order' => $record->uuid],
        );
    }

    /** The refusal, beside its twin — see {@see approveAction()}. */
    public static function rejectAction(): Action
    {
        return Action::make('reject')
            ->label('ارفض')
            ->icon(Heroicon::OutlinedXCircle)
            ->color('danger')
            ->visible(fn (Order $record): bool => $record->isPending())
            ->authorize('reject')
            ->requiresConfirmation()
            ->modalHeading('رفض التحويل')
            ->schema([
                // ⚠️ REQUIRED, because `RejectOrder` takes it and the
                // buyer reads it: a refusal the student cannot act on is
                // a refusal they ask about by message instead.
                Textarea::make('reason')
                    ->label('السبب')
                    ->required()
                    ->maxLength(500)
                    ->helperText('يصل هذا النصّ إلى المشتري، فاكتبْ ما يمكنه التصرّف بناءً عليه.'),
            ])
            ->action(function (Order $record, array $data): void {
                if (self::refusedForTwoFactor()) {
                    return;
                }

                // Its twin's catch, for its twin's reason: the race loser reads a
                // sentence rather than a trace.
                try {
                    app(RejectOrder::class)->handle(
                        $record,
                        self::actor(),
                        (string) $data['reason'],
                        request()->ip(),
                        request()->userAgent(),
                    );
                } catch (DomainException $e) {
                    Notification::make()->danger()->title($e->getMessage())->persistent()->send();

                    return;
                }

                Notification::make()->warning()->title('رُفض الطلب')->send();
            });
    }

    /**
     * «عكس الدفع» — المالُ عادَ إلى الطالب، فالوصولُ يُغلَقُ معه.
     *
     * ⛔ `ReversePayment` لم يكنْ له بابٌ لطلبِ كورس: مُناديه الوحيدُ
     * `CancelSubscription`. فاستردادٌ تمَّ خارجَ المنصّةِ كانَ يتركُ الكورسَ
     * مفتوحاً للطالبِ إلى الأبد، والطلبُ يقرأُ «معتمَد».
     *
     * ⚠️ الزرُّ يُنادي {@see ReverseCourseOrder} وحدَه، ولا منطقَ هنا: المطالبةُ
     * الشرطيّةُ وإغلاقُ التسجيلِ والعكسُ والتدقيقُ هناك — والإشعارُ يصلُ الطالبَ
     * من مستمِعِ `PaymentReversed`، لا من هذا الملفّ.
     *
     * ⚠️ والحارسانِ هما حارسا الاعتماد: `authorize('reverse')` يُجيبُ بما يُجيبُ به
     * `approve()` في `OrderPolicy`، والتحقّقُ بخطوتَينِ يُسأَلُ بيدٍ لأنّ `/admin`
     * لا يمرُّ بوسيطِ `2fa.required`.
     */
    public static function reverseAction(): Action
    {
        return Action::make('reverse')
            ->label('عكس الدفع')
            ->icon(Heroicon::OutlinedArrowUturnLeft)
            ->color('danger')
            ->visible(fn (Order $record): bool => $record->kind === OrderKind::Course
                && $record->status === OrderStatus::Approved->value)
            ->authorize('reverse')
            ->requiresConfirmation()
            ->modalHeading('عكس الدفع')
            ->modalDescription('تُسجَّلُ الدفعةُ معكوسةً ويُغلَقُ تسجيلُ الطالبِ في هذا الكورس ويُلغى الطلب، ويصلُ الطالبَ إشعارٌ بالسبب. لا تراجُعَ عن هذا من الشاشة.')
            ->schema([
                // ⚠️ مطلوبٌ لأنّ الطالبَ يقرؤُه في إشعارِه، والتدقيقُ يحفظُه.
                Textarea::make('reason')
                    ->label('السبب')
                    ->required()
                    ->maxLength(500)
                    ->helperText('يصل هذا النصّ إلى الطالب مع إشعار العكس.'),
            ])
            ->action(function (Order $record, array $data): void {
                if (self::refusedForTwoFactor()) {
                    return;
                }

                try {
                    app(ReverseCourseOrder::class)->handle($record, self::actor(), (string) $data['reason']);
                } catch (DomainException $e) {
                    Notification::make()->danger()->title($e->getMessage())->persistent()->send();

                    return;
                }

                RefundNotice::toOfficer('عُكست الدفعة وأُغلق التسجيل', $record->id);
            });
    }

    /**
     * «عكس الدفع» لشراءِ أرصدةٍ أو باقةِ حصص — المالُ يعودُ ومعه ما لم يُصرَفْ من
     * الأرصدةِ التي اشتراها.
     *
     * ⛔ لم يكنْ لهذينِ البيعَينِ بابُ عكسٍ: `ReverseCourseOrder` يرفضُهما، وباقةُ
     * الحصصِ لا صفَّ اشتراكٍ لها يبلغُه `CancelSubscription`، و`AdjustCredits` بلا
     * شاشة.
     *
     * ⚠️ العددُ يُقرَأُ للموظّفِ قبلَ التأكيد من الإجراءِ نفسِه
     * ({@see ReverseCreditOrder::refundableFor()})، لا من تقديرٍ بجانبِه. والحارسانِ
     * هما حارسا زرِّ الكورس: `authorize('reverse')` (صلاحيةُ اعتمادِ شراءِ الأرصدة
     * لطلبٍ منصّيّ) والتحقّقُ بخطوتَين يُسأَلُ بيد.
     */
    public static function reverseCreditsAction(): Action
    {
        return Action::make('reverse_credits')
            ->label('عكس الدفع')
            ->icon(Heroicon::OutlinedArrowUturnLeft)
            ->color('danger')
            ->visible(fn (Order $record): bool => $record->status === OrderStatus::Approved->value
                && ReverseCreditOrder::reverses($record))
            ->authorize('reverse')
            ->requiresConfirmation()
            ->modalHeading('عكس الدفع')
            // ⛔ The money line (2026-09-27): an hours plan refunds only its
            // unused sessions, so the amount is no longer «the whole payment».
            ->modalDescription(fn (Order $record): string => sprintf(
                'تُسجَّلُ الدفعةُ معكوسةً ويُلغى الطلب، ويُسحَبُ من رصيدِ الطالبِ ما لم يُستهلَكْ من أرصدةِ هذا الشراء: %d، وتُلغى الحجوزُ القادمةُ المموَّلةُ منه: %d. المبلغُ المستحقُّ ردُّه: %s (باقةُ الحصصِ تَرُدُّ الحصصَ غيرَ المستخدَمةِ فقط، مقرَّبةً إلى الأدنى). المُستهلَكُ يبقى مُستهلَكاً، وباقةُ الحصصِ يُغلَقُ كورسُها ما لم يغطِّه اشتراكٌ سارٍ. لا تراجُعَ عن هذا من الشاشة.',
                app(ReverseCreditOrder::class)->refundableFor($record),
                app(ReverseCreditOrder::class)->seatsReleasedFor($record),
                MinorUnits::display(
                    app(ReverseCreditOrder::class)->moneyRefundFor($record),
                    MoneyInput::currencyLabel($record->currency),
                ),
            ))
            ->schema([
                Textarea::make('reason')
                    ->label('السبب')
                    ->required()
                    ->maxLength(500)
                    ->helperText('يصل هذا النصّ إلى الطالب مع إشعار العكس.'),
            ])
            ->action(function (Order $record, array $data): void {
                if (self::refusedForTwoFactor()) {
                    return;
                }

                try {
                    app(ReverseCreditOrder::class)->handle($record, self::actor(), (string) $data['reason']);
                } catch (DomainException $e) {
                    Notification::make()->danger()->title($e->getMessage())->persistent()->send();

                    return;
                }

                RefundNotice::toOfficer('عُكست الدفعة وسُحب الرصيد غير المستهلك', $record->id);
            });
    }

    /**
     * «تمّ الردّ» — المالُ المستحَقُّ للمشتري أُرسِلَ إليه.
     *
     * ⛔ `refund_due` لم يكنْ له مخرج: المتجرُ يكتبُه (استردادُ المشتري داخلَ
     * المهلة، ونفادُ النسخِ بعدَ الدفع) ولا شيءَ يقرؤُه — فالطلبُ يبقى معلّقاً
     * والدفعةُ «محصَّلة» في تقريرِ التحصيلِ إلى الأبد.
     *
     * ⚠️ الزرُّ يُنادي {@see SettleRefundDue} وحدَه. والحارسانِ حارسا «عكس
     * الدفع» بعينِهما: `authorize('reverse')` — وهو لطلبِ المتجرِ صلاحيّةُ
     * المنصّةِ الماليّة (`billing.purchase.approve`) عبرَ `platformReads()` —
     * والتحقّقُ بخطوتَينِ يُسأَلُ بيدٍ لأنّ `/admin` لا يمرُّ بوسيطِ `2fa.required`.
     */
    public static function settleRefundAction(): Action
    {
        return Action::make('settleRefund')
            ->label('تمّ الردّ')
            ->icon(Heroicon::OutlinedBanknotes)
            ->color('warning')
            ->visible(fn (Order $record): bool => $record->status === OrderStatus::RefundDue->value)
            ->authorize('reverse')
            ->requiresConfirmation()
            ->modalHeading('تسجيل ردّ المبلغ')
            ->modalDescription('أكِّد بعد أن تُرسِل المبلغ إلى المشتري فعلاً: تُسجَّل الدفعة معكوسةً ويُغلَق الطلب، ويصل المشتري إشعار. لا تراجُعَ عن هذا من الشاشة.')
            ->schema([
                Textarea::make('reason')
                    ->label('بيان الردّ')
                    ->required()
                    ->maxLength(500)
                    ->helperText('رقم التحويل أو وسيلة الردّ. يصل هذا النصّ إلى المشتري مع الإشعار.'),
            ])
            ->action(function (Order $record, array $data): void {
                if (self::refusedForTwoFactor()) {
                    return;
                }

                try {
                    app(SettleRefundDue::class)->handle($record, self::actor(), (string) $data['reason']);
                } catch (DomainException $e) {
                    Notification::make()->danger()->title($e->getMessage())->persistent()->send();

                    return;
                }

                Notification::make()->success()->title('سُجِّل ردّ المبلغ وأُغلق الطلب')->send();
            });
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('created_at', 'desc')
            ->columns([
                /*
                | ⚠️ البحثُ والترتيبُ يبنيانِ استعلامَ الكورسِ بأنفسِهما، فيرجعُ
                | نطاقُ المساحةِ عليه: بحثٌ عن كورسِ مساحةٍ أخرى لا يجدُ شيئاً،
                | وترتيبٌ يقرأُ عنوانَه `null`. التجاوزُ يُكرَّرُ في الموضعَين.
                */
                TextColumn::make('course.title')
                    ->label('الكورس')
                    ->placeholder('—')
                    ->searchable(query: fn (Builder $query, string $search): Builder => $query->whereHas(
                        'course',
                        fn (Builder $course): Builder => $course->withoutGlobalScope(WorkspaceScope::class)
                            ->where('title', 'like', '%'.$search.'%'),
                    ))
                    ->sortable(query: fn (Builder $query, string $direction): Builder => $query->orderBy(
                        Course::query()->withoutGlobalScope(WorkspaceScope::class)
                            ->select('title')
                            ->whereColumn('courses.id', 'orders.course_id'),
                        $direction === 'desc' ? 'desc' : 'asc',
                    ))
                    // ⚠️ رابطٌ لمن يفتحُ الكورسَ وحدَه: شاشةُ الكورساتِ لمديرِ المنصّة،
                    // ومسؤولُ الماليّةِ الذي يقرأُ هذا الجدولَ يرى نصّاً لا رابطاً.
                    ->url(fn (Order $record): ?string => RecordLink::to(CourseResource::class, $record->course))
                    ->wrap(),
                // ⚠️ بلا بحثٍ ولا ترتيب: `name` سِمةٌ محسوبةٌ لا عمود. {@see CourseResource}
                TextColumn::make('user.name')
                    ->label('اسم المشتري')
                    ->placeholder('—'),
                // من لا يفتحُ الحسابَ يبقى له النسخ؛ ومن يفتحُه ينقرُ فيصل.
                TextColumn::make('user.email')
                    ->label('بريد المشتري')
                    ->searchable()
                    ->url(fn (Order $record): ?string => RecordLink::to(UserResource::class, $record->user))
                    ->copyable(fn (Order $record): bool => RecordLink::to(UserResource::class, $record->user) === null)
                    ->copyMessage('نُسخ البريد'),
                TextColumn::make('kind')
                    ->label('النوع')
                    ->badge()
                    ->formatStateUsing(fn (mixed $state): string => (
                        $state instanceof OrderKind ? $state : OrderKind::tryFrom(is_scalar($state) ? (string) $state : '')
                    )?->label() ?? (is_scalar($state) ? (string) $state : '—')),
                // The model's major-unit attribute; the sort stays on the stored column.
                TextColumn::make('amount')
                    ->label('المبلغ')
                    ->money(fn (Order $record): string => $record->currency)
                    ->sortable(['amount_minor']),
                TextColumn::make('status')->label('الحالة')->badge()
                    ->formatStateUsing(fn (string $state): string => OrderStatus::labelFor($state))
                    ->color(fn (string $state): string => match ($state) {
                        'approved' => 'success',
                        'pending' => 'warning',
                        'under_review' => 'info',
                        'rejected', 'cancelled' => 'danger',
                        'refund_due' => 'warning',
                        default => 'gray',
                    }),
                TextColumn::make('approver.email')
                    ->label('اعتمده')
                    ->placeholder('—')
                    ->toggleable(),
                TextColumn::make('created_at')
                    ->label('تاريخ الطلب')
                    ->dateTime('Y-m-d H:i')
                    ->sortable(),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->label('الحالة')
                    ->options(OrderStatus::options()),
            ])
            ->actions([
                EditAction::make(),
                self::approveAction(),
                self::rejectAction(),
                self::reverseAction(),
                self::reverseCreditsAction(),
                self::settleRefundAction(),
            ]);
    }

    /**
     * ⚠️ The panel is session-authenticated, so the actor is never null here —
     * but the Actions type it as `User` and a `??` returning something else would
     * put the wrong name in the audit row that records who decided.
     */
    /**
     * ⚠️ THE PANEL NEVER PASSED THROUGH `2fa.required`, AND THAT WAS THE HOLE.
     *
     * `/orders/{uuid}/approve` and `/reject` each carry that middleware in their
     * own route definition — but `/admin` is session-authenticated and reaches
     * the same Actions without touching it. So moving the approval here would
     * have moved it out from behind the second factor, on the one decision that
     * mints an entitlement.
     *
     * ⚠️ AND IT IS ASKED HERE RATHER THAN ON `canViewAny()`. This repository's
     * rule is «route by route, never a group»: refusing the whole panel would
     * lock every teacher out of screens that were never sensitive, and would grow
     * an exception list nobody prunes.
     *
     * The sentence is `TwoFactorMandate`'s, not one written here — the API
     * answers with the same words for the same operation.
     */
    private static function refusedForTwoFactor(): bool
    {
        $refusal = TwoFactorMandate::refusalFor(self::actor());

        if ($refusal === null) {
            return false;
        }

        // Told, never hidden: a control that vanishes reads as a broken screen,
        // and the reader cannot act on what they are not shown.
        Notification::make()->danger()->title('التحقّق بخطوتين مطلوب')->body($refusal)->persistent()->send();

        return true;
    }

    /**
     * مجموعةُ هذا الطالبِ في كورسِ هذا الطلب، ومواعيدُها — أو `null` إن لم تكن.
     *
     * ⚠️ `null` هنا يعني «لا شيءَ يُعرَض»، وله ثلاثةُ أسبابٍ متساوية: الطلبُ ليس
     * شراءَ كورسٍ أصلاً (رصيدٌ أو اشتراك)، أو لم يُعتمَدْ بعدُ فلا عضويّةَ له،
     * أو الطالبُ خارجُ كلِّ مجموعة. الثلاثةُ حالاتٌ يكونُ فيها القسمُ فارغاً،
     * وقسمٌ فارغٌ على شاشةِ قرارٍ أسوأُ من غيابِه.
     *
     * @return array{name: string, schedule: string, next: ?string}|null
     */
    private static function cohortSummary(Order $record): ?array
    {
        if ($record->kind !== OrderKind::Course || $record->course_id === null) {
            return null;
        }

        $cohorts = app(CohortDirectory::class);
        $cohortId = $cohorts->openMembershipCohortId($record->user, (int) $record->course_id);

        if ($cohortId === null) {
            return null;
        }

        $schedule = app(CohortScheduleDirectory::class);
        $slots = $schedule->schedulePreviewFor([$cohortId])[$cohortId] ?? [];
        $next = $schedule->nextSessionFor($cohortId);

        return [
            'name' => $cohorts->namesFor([$cohortId])[$cohortId] ?? '—',
            'schedule' => $slots === [] ? 'لم تُجدول حصص بعد' : implode(' · ', $slots),
            /*
             | ⚠️ «لا حصّةَ قادمة» جملةٌ مكتوبةٌ لا فراغ. المجموعةُ قد تكونُ
             | انتهت حصصُها كلُّها، وسطرٌ غائبٌ يُقرأُ «لم نقرأْ» لا «لا يوجد».
             */
            /*
             | ⛔ وبتوقيتِ المنصّةِ لا بـUTC. `config('app.timezone')` هو `UTC`
             | بينما `sessions.timezone` هو `Asia/Qatar`، وتنسيقٌ بلا تحويلٍ
             | يكتبُ حصّةَ الخامسةِ «14:00» — وهو ما كانَ يفعلُه مُنتقي المجموعةِ
             | نفسُه حتّى قِيسَ على الإنتاجِ في ٢٠٢٦-٠٩-١٥.
             */
            'next' => $next === null
                ? 'لا حصّةَ قادمةً مجدولة'
                : 'الحصّةُ القادمة: '.$next['label'],
        ];
    }

    /**
     * مجموعاتُ كورسِ هذا الطلبِ الصالحةُ للإسناد — أو لا شيء.
     *
     * ⚠️ **`assignable` لا `joinable`** (FR-030): المغلَقةُ غيرُ المكتمِلةِ وجهةٌ
     * مشروعةٌ للإدارةِ وممنوعةٌ على الطالب. والسؤالانِ باسمٍ واحدٍ كانا يُفرِغانِ
     * هذا المُنتقي عن كورسٍ له مجموعةٌ نصفُ ممتلئة.
     *
     * ⚠️ **ولطلبِ الكورسِ وحدَه**: اشتراكُ ٠٢٧ يحملُ مجموعةَ الطالبِ في لقطتِه،
     * ورصيدُ الحصصِ لا مجموعةَ له — وحقلٌ يظهرُ على الثلاثةِ يسألُ الموظَّفَ
     * سؤالاً لا معنى له على اثنَينِ منها.
     *
     * @return array<int|string, string>
     */
    private static function assignableCohorts(Order $record): array
    {
        if ($record->kind !== OrderKind::Course || $record->course_id === null) {
            return [];
        }

        $directory = app(CohortDirectory::class);

        // الطالبُ في مجموعةٍ سلفاً: لا اختيارَ يُطلَب — و`ApproveOrder` يقرأُ
        // الشرطَ نفسَه فلا يشترطُ شيئاً.
        if ($directory->openMembershipCohortId($record->user, (int) $record->course_id) !== null) {
            return [];
        }

        // ⚠️ مُفوَّضةٌ إلى الدليل، لا حلقةً تسألُ صفّاً صفّاً: شاشةُ الإسنادِ
        // تسألُ السؤالَ نفسَه، وإملاءانِ لشرطٍ واحدٍ يفترقانِ عندَ أوّلِ تعديل
        // (FR-030) — والحلقةُ كذلك استعلامٌ لكلِّ مجموعةٍ على ضغطةِ زرّ.
        return $directory->assignableOptionsFor((int) $record->course_id);
    }

    private static function actor(): User
    {
        $user = Auth::user();

        if (! $user instanceof User) {
            throw new RuntimeException('لا مستخدم في الجلسة.');
        }

        return $user;
    }

    /**
     * The credit-purchase cut, repeated here because a TABLE takes no row policy.
     *
     * ⚠️ `OrderPolicy::view()` refuses a credit purchase to anyone without
     * `BILLING_PURCHASE_APPROVE` — a purchase is a sale between the student and the
     * PLATFORM (Q-4), so a teacher holding `ORDERS_VIEW_ALL` may read their own
     * course orders and none of the platform's sales. A Filament list never calls
     * `view()`, so without this the panel handed the teacher every credit total,
     * and two totals across two package sizes solve for the platform's constants —
     * the one inference `billing.collection.view` exists to hold.
     *
     * `OrderController::index()` makes the identical cut in the identical words.
     * Two places, because a list and a record are two different questions, and the
     * one that has no policy behind it is the one that gets forgotten.
     */
    public static function getEloquentQuery(): Builder
    {
        $query = parent::getEloquentQuery();

        $user = Auth::user();

        // ⚠️ `whereIn`, NOT `!= Credits`. The denylist this replaces was correct
        // over an enum of two cases and grew a hole at four: spec 011's store
        // sales and subscriptions would have landed on this table for anyone
        // without the platform permission, which on a panel that admits
        // `assistant-teacher` by role name is the FR-003 breach `viewAny()` was
        // fixed for. One spelling, in the enum — see `teacherListedValues()`.
        //
        // ⚠️ منذ ٢٠٢٦-٠٩-٢٨ لا يصلُ هذه الشاشةَ إلّا حاملُ صلاحيّةِ اعتمادٍ منصّيّة
        // ({@see self::canViewAny()})، فالقائمةُ منصّيّةٌ لكلِّ قارئِها. قطعُ
        // الأنواعِ باقٍ لحاملِ `PAYMENTS_APPROVE` وحدَه (اعتمادُ الكورسات) إن وُجِد.
        if ($user instanceof User && ! $user->can(Permissions::BILLING_PURCHASE_APPROVE)) {
            $query->whereIn('kind', OrderKind::teacherListedValues());
        }

        /*
        | ⚠️ 024 — THE FIFTH LAYER OF THE SAME DEFECT, AND THE LIST IS WHERE
        | IT LOOKS LIKE NOTHING IS WRONG.
        |
        | The kind cut above was already right; the workspace was not. This
        | query runs through `BelongsToWorkspace`, and a platform officer's
        | context falls back to `users.last_workspace_id` like everybody
        | else's — so an officer who also owns a workspace saw that
        | workspace's orders and no others, on the one screen whose whole
        | purpose is approving sales across every teacher. No error, no empty
        | state, just a short list that reads as a quiet week.
        |
        | Only for the holder of the platform permission, and the row-level
        | answer is unchanged: `OrderPolicy::view()` still decides what may be
        | opened.
        */
        // `withoutGlobalScope(WorkspaceScope::class)` and not the model's
        // `withoutWorkspaceScope()` helper: Filament's parent hands back a
        // `Builder<Model>`, on which the model's local scope is not typed.
        // The two are the same call — see `BelongsToWorkspace::scopeWithoutWorkspaceScope()`.
        $query->withoutGlobalScope(WorkspaceScope::class);

        /*
        | ⚠️ THE BYPASS IS PER MODEL, AND THE EAGER LOAD IS A SECOND QUERY.
        | Dropping the scope above only frees the OUTER read; `->with('course')`
        | runs its own query, on which `Course`'s `BelongsToWorkspace` scope
        | applies afresh — so every order outside the officer's fallback
        | workspace came back with a null course and rendered «—», with no error
        | anywhere. That is the fifth layer of the 024 defect, and it was still
        | here: the four fixed layers all raised a status code, and this one
        | raises nothing at all.
        |
        | `user` and `approver` need no bypass: `users` is platform-owned and
        | carries no workspace scope.
        */
        return $query->with([
            'course' => fn ($relation) => $relation->withoutGlobalScope(WorkspaceScope::class),
            'user',
            'approver',
        ]);
    }

    /**
     * البحثُ العامّ برقمِ الطلبِ (`uuid`) أو ببريدِ المشتري.
     *
     * الاستعلامُ هو {@see self::getEloquentQuery()} بعينِه — تجاوزُ النطاقِ وقطعُ
     * الأنواعِ والتحميلُ المسبقُ للكورسِ والمشتري — فالبحثُ لا يرى ما لا تراه
     * القائمة، والتفاصيلُ أدناه لا تسألُ قاعدةَ البياناتِ لكلِّ نتيجة.
     *
     * @return array<int, string>
     */
    public static function getGloballySearchableAttributes(): array
    {
        return ['uuid', 'user.email'];
    }

    public static function getGlobalSearchResultTitle(Model $record): string
    {
        /** @var Order $record */
        return 'طلب '.mb_substr((string) $record->uuid, 0, 8).' — '.$record->user->email;
    }

    /** @return array<string, string> */
    public static function getGlobalSearchResultDetails(Model $record): array
    {
        /** @var Order $record */
        return array_filter([
            'الكورس' => $record->course?->title,
            'الحالة' => OrderStatus::labelFor($record->status),
            'المبلغ' => $record->amount.' '.$record->currency,
        ]);
    }

    public static function getRelations(): array
    {
        return [
            OrderResource\RelationManagers\TransactionsRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListOrders::route('/'),
            'edit' => Pages\EditOrder::route('/{record}/edit'),
        ];
    }
}
