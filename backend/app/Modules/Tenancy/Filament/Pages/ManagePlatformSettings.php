<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Filament\Pages;

use App\Filament\NavigationGroups;
use App\Filament\Support\MoneyInput;
use App\Filament\Support\PercentInput;
use App\Models\User;
use App\Modules\Community\Support\CommunitySettings;
use App\Modules\Compliance\Actions\SaveDataCategory;
use App\Modules\Compliance\Models\DataCategory;
use App\Modules\LiveSessions\Enums\ClassSessionType;
use App\Modules\Marketplace\Support\ListingPageSizes;
use App\Modules\Marketplace\Support\MarketplaceCache;
use App\Modules\Payments\Support\BillingSettings;
use App\Modules\Payments\Support\TransferInstructions;
use App\Modules\Schools\Support\SchoolsSettings;
use App\Modules\Tenancy\Support\PlatformSettings;
use App\Modules\Whiteboard\Support\WhiteboardSettings;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Auth;
use UnitEnum;

/**
 * The operational dials, editable without a deploy.
 *
 * Platform-level, so the gate is `is_super_admin` and not a tenant permission:
 * the device limit governs a student account that enrols with many teachers, and
 * no single teacher may decide it.
 *
 * @property-read Schema $form
 */
class ManagePlatformSettings extends Page
{
    protected string $view = 'filament.pages.manage-platform-settings';

    protected static ?string $slug = 'platform-settings';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCog6Tooth;

    protected static string|UnitEnum|null $navigationGroup = NavigationGroups::SETTINGS_AND_ACCESS;

    protected static ?int $navigationSort = 10;

    /** بالقسمةِ نفسِها التي يطبعُ بها `MediaLimits::humanBytes()` رسالةَ الرفض. */
    private const BYTES_PER_MEGABYTE = 1_048_576;

    /** @var array<string, mixed>|null */
    public ?array $data = [];

    public static function canAccess(): bool
    {
        /** @var User|null $user */
        $user = Auth::user();

        return $user?->isSuperAdmin() ?? false;
    }

    public static function getNavigationLabel(): string
    {
        return 'إعدادات المنصّة';
    }

    public function getTitle(): string
    {
        return 'إعدادات المنصّة';
    }

    public function mount(BillingSettings $billing): void
    {
        /** @var array<string, int> $limits */
        $limits = PlatformSettings::get('auth.device_limits', []);

        $this->form->fill([
            'platform_name' => PlatformSettings::get('platform.name'),
            'support_whatsapp' => PlatformSettings::get('platform.support_whatsapp'),
            'legal_name' => PlatformSettings::get('platform.legal_name'),
            'postal_address' => PlatformSettings::get('platform.postal_address'),
            'contact_email' => PlatformSettings::get('platform.contact_email'),
            ...self::transferFormState(),
            'student_device_limit' => $limits['student'] ?? 1,
            'two_factor_grace_days' => PlatformSettings::get('auth.two_factor_grace_days'),
            /*
            | ⚠️ المدّةُ تُقرَأُ من صفِّ الفئةِ لا من `platform_settings`: شاشةُ
            | «خصوصيّتي» تقرؤُها من هناك وتطبعُها جملةً، فنسختانِ مخزَّنتانِ
            | تعنيانِ شاشةً تقولُ شيئاً ومكنسةً تفعلُ غيرَه.
            */
            'auth_session_retain_days' => DataCategory::query()->where('key', 'auth_session')->value('retain_days'),
            'auth_session_cap_per_user' => PlatformSettings::get('auth.auth_session_cap_per_user'),
            'auth_session_cap_min_age_days' => PlatformSettings::get('auth.auth_session_cap_min_age_days'),
            'session_idle_days' => PlatformSettings::get('auth.session_idle_days'),
            // `CommunitySettings` carries the fallback and the clamp.
            'prospect_message_cap' => CommunitySettings::prospectMessageCap(),
            // `SchoolsSettings` carries the fallback and the clean-up.
            'schools_required_countries' => SchoolsSettings::requiredCountries(),
            // Read through the class, so a list with no row yet shows the number it really uses.
            'page_size_store' => ListingPageSizes::store(),
            'page_size_courses' => ListingPageSizes::courses(),
            'page_size_teachers' => ListingPageSizes::teachers(),
            'page_size_reviews' => ListingPageSizes::reviews(),
            // `WhiteboardSettings` carries the config fallback and the floor of one.
            'whiteboard_max_scene_mb' => round(WhiteboardSettings::maxSceneBytes() / self::BYTES_PER_MEGABYTE, 2),
            'whiteboard_max_board_mb' => round(WhiteboardSettings::maxBoardBytes() / self::BYTES_PER_MEGABYTE, 2),
            'whiteboard_max_pages_per_board' => WhiteboardSettings::maxPagesPerBoard(),
            'whiteboard_max_board_file_mb' => round(WhiteboardSettings::maxBoardFileBytes() / self::BYTES_PER_MEGABYTE, 2),
            'workspace_files_gb' => round((int) PlatformSettings::get('media.max_workspace_bytes') / (self::BYTES_PER_MEGABYTE * 1024), 2),
            'workspace_boards_gb' => round(WhiteboardSettings::maxWorkspaceBoardBytes() / (self::BYTES_PER_MEGABYTE * 1024), 2),
            'workspace_boards_count' => WhiteboardSettings::maxBoardsPerWorkspace(),
            'max_size_bytes' => PlatformSettings::get('media.max_size_bytes'),
            'max_duration_seconds' => PlatformSettings::get('media.max_duration_seconds'),
            'grant_ttl_seconds' => PlatformSettings::get('media.grant_ttl_seconds'),
            'trial_link_ttl_seconds' => PlatformSettings::get('media.trial_link_ttl_seconds'),
            'trial_requests_per_minute' => PlatformSettings::get('media.trial_requests_per_minute'),
            'max_renewals' => PlatformSettings::get('media.max_renewals'),
            'watched_share' => PlatformSettings::get('media.watched_share'),
            'watched_fallback_seconds' => PlatformSettings::get('media.watched_fallback_seconds'),
            /*
            | ⚠️ يُقرَأُ من {@see BillingSettings} لا من `PlatformSettings::get()`
            | مباشرةً: تلك الطرقُ تحملُ الارتدادَ إلى `config/billing.php` وحدَّ
            | `max(0, …)`، و`stop_selling_after_days` **لا صفَّ له أصلاً** على
            | الإنتاج. قراءةٌ خامٌّ هنا تعرضُ خانةً فارغةً عن رقمٍ يعملُ فعلاً،
            | فيحفظُها المشغِّلُ صفراً ظانّاً أنّه لم يغيّرْ شيئاً.
            */
            // بالوحدةِ الكبرى، والتحويلُ في `BillingSettings` صاحبِ المفاتيح.
            'operating_fee_individual' => $billing->operatingFee(ClassSessionType::Individual),
            'operating_fee_group' => $billing->operatingFee(ClassSessionType::Group),
            'gateway_fee_bps' => $billing->gatewayFeeBps(),
            'gateway_fixed_fee' => $billing->gatewayFixedFee(),
            'stop_selling_after_days' => $billing->stopSellingAfterDays(),
            'max_unredeemed_credits' => $billing->maxUnredeemedCredits(),
        ]);
    }

    /**
     * @return array<string, string>
     */
    private static function transferFormState(): array
    {
        /** @var array<string, mixed> $stored */
        $stored = PlatformSettings::get('billing.transfer', []);

        $state = [];

        foreach (TransferInstructions::FIELDS as $field) {
            $state['transfer_'.$field] = (string) ($stored[$field] ?? '');
        }

        return $state;
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Form::make([
                    /*
                    | ⚠️ الاسمُ يُقرأُ وقتَ التشغيلِ من هذا الصفّ، لا من متغيّرِ
                    | بيئةٍ يُدمَجُ وقتَ البناء. الشكلُ الأوّلُ (`NEXT_PUBLIC_PLATFORM_NAME`)
                    | كانَ غيرَ مضبوطٍ على الخادمِ شهوراً، فقرأَ كلُّ عنوانٍ في
                    | الموقعِ الاسمَ البديلَ «منصّتي» بلا خطأٍ في أيِّ مكان.
                    */
                    Section::make('هويّة المنصّة')
                        ->description('الاسم يظهر في عنوان كل صفحة وفي رأس اللوحة، ورقم الواتساب هو الزرّ العائم في صفحات الموقع. التغيير يسري بلا إعادة نشر.')
                        ->schema([
                            TextInput::make('platform_name')
                                ->label('اسم المنصّة')
                                ->helperText('الشعار يُرسَم من ملف العلامة، وهذا الاسم هو ما يُقرأ نصّاً — في عنوان التبويب ولقارئ الشاشة.')
                                ->maxLength(60)
                                ->required(),
                            /*
                            | ⚠️ **الزرُّ العائمُ موجودٌ من زمنٍ ولم يرَه أحد.**
                            | الرقمُ كانَ في `NEXT_PUBLIC_WHATSAPP_NUMBER` — يُدمَجُ
                            | وقتَ البناءِ ولم يُضبَطْ قطّ — وهو بعينِه عطبُ اسمِ
                            | المنصّةِ فوقَه مرّةً ثانية. ولم يفشلْ شيء: الرقمُ
                            | الفارغُ هو أيضاً كيفَ يُطفَأُ الزرُّ عن قصد.
                            |
                            | ⚠️ **وليسَ `->required()`**: الفراغُ قرارٌ — منصّةٌ
                            | بلا خطِّ واتسابٍ لا تعرضُ زرّاً يفتحُ محادثةَ غريب.
                            */
                            TextInput::make('support_whatsapp')
                                ->label('رقم الواتساب للدعم')
                                ->helperText('بالصيغة الدوليّة بلا «+» — مثال: 97455512345. اتركه فارغاً ليختفي زرّ الواتساب من الموقع.')
                                ->tel()
                                ->maxLength(20),
                            /*
                            | ⚠️ ثلاثتُها اختياريّة، والفراغُ يُسقِطُ السطرَ من صفحاتِ
                            | الخصوصيّةِ والشروطِ والاسترجاع — لا تسميةً بلا قيمة.
                            */
                            TextInput::make('legal_name')
                                ->label('الاسم القانوني')
                                ->helperText('يظهر في سياسة الخصوصية والشروط وسياسة الاسترجاع بوصفه الجهة المسؤولة.')
                                ->maxLength(160),
                            TextInput::make('postal_address')
                                ->label('العنوان البريدي')
                                ->maxLength(300),
                            TextInput::make('contact_email')
                                ->label('إيميل التواصل')
                                ->email()
                                ->maxLength(160),
                        ]),
                    /*
                    | ⛔ **المنتَجُ كانَ يطلبُ تحويلاً إلى مكانٍ لا يُسمّيه.** شاشةُ
                    | الاشتراكِ تقولُ «حوِّلْ قيمة الباقة إلى حساب المنصّة» — ولا
                    | تقولُ أيُّ حساب. بلاغُ مستخدِمٍ ٢٠٢٦-٠٩-١٦، وقِيسَ أنّ
                    | `platform_settings` لم يكنْ فيه اسمُ بنكٍ ولا آيبان ولا محفظة.
                    |
                    | ⚠️ وكلُّها اختياريّة: منصّةٌ تُحوَّلُ إليها بالبنكِ وحدَه لا
                    | تعرضُ سطرَ محفظةٍ فارغاً. والشاشةُ تُسقِطُ ما لم يُملأ.
                    */
                    Section::make('وجهة التحويل')
                        ->description('يراها المشتري قبل أن يرفع الإيصال. اترك ما لا تستعمله فارغاً — لا يظهر.')
                        ->schema([
                            TextInput::make('transfer_bank_name')->label('اسم البنك')->maxLength(120),
                            TextInput::make('transfer_account_name')->label('اسم صاحب الحساب')->maxLength(120),
                            TextInput::make('transfer_account_number')->label('رقم الحساب')->maxLength(64),
                            TextInput::make('transfer_iban')->label('الآيبان (IBAN)')->maxLength(64),
                            TextInput::make('transfer_wallet_label')->label('اسم المحفظة الإلكترونية')->maxLength(60),
                            TextInput::make('transfer_wallet_number')->label('رقم المحفظة')->maxLength(40),
                            TextInput::make('transfer_note')
                                ->label('ملاحظة للمشتري')
                                ->helperText('مثال: اكتب اسمك في خانة الملاحظات ليُطابَق التحويل بطلبك.')
                                ->maxLength(200),
                        ]),
                    Section::make('الأجهزة والحسابات')
                        ->description('عدد الأجهزة لا الجلسات: جلستان على الجهاز نفسه تبقيان معاً.')
                        ->schema([
                            TextInput::make('student_device_limit')
                                ->label('عدد الأجهزة النشطة لحساب الطالب')
                                ->helperText('الدخول من جهاز إضافي يُنهي جلسات أقدم جهاز تلقائياً.')
                                ->integer()->minValue(1)->maxValue(10)->required(),
                            TextInput::make('two_factor_grace_days')
                                ->label('مهلة إلزام التحقق الثنائي (بالأيام)')
                                ->integer()->minValue(0)->maxValue(365)->required(),
                            /*
                            | ⛔ **الأرقامُ الثلاثةُ في قسمٍ واحدٍ مع حدِّ الأجهزة،
                            | لا في قسمٍ ثالث.** تُقرَأُ معاً وتُحرَّرُ معاً،
                            | وتعليقُ `billing.transfer` في `PlatformSettings`
                            | يكتبُ القاعدةَ بنصِّها: عدّةُ حقولٍ متفرّقةٍ تعني
                            | عدّةَ فرصٍ لأن يُملأَ بعضُها ويُنسى الباقي.
                            */
                            TextInput::make('session_idle_days')
                                ->label('إنهاء الجلسة بعد انقطاع (بالأيام)')
                                ->helperText('جلسةٌ لم تُستخدم هذه المدّة تنتهي، ويُطلب تسجيل الدخول من جديد. صفر يعني «بلا حدّ».')
                                ->integer()->minValue(0)->maxValue(3650)->required(),
                            TextInput::make('auth_session_retain_days')
                                ->label('مدّة الاحتفاظ بسجلّ الجلسات والأجهزة (بالأيام)')
                                ->helperText('بعدها يبقى الصفّ ويذهب «من أين»: يُمسَح العنوان وتُمسَح البصمة. لا يقلّ عن 8 أيّام.')
                                ->integer()->minValue(8)->maxValue(65535)->required(),
                            TextInput::make('auth_session_cap_per_user')
                                ->label('أقصى عدد جلسات منتهية مُجهَّلة لكلّ حساب')
                                ->helperText('صفر يعني «بلا سقف» فلا يُحذَف شيء. والنشطة والحديثة خارج هذا العدّ.')
                                ->integer()->minValue(0)->maxValue(100000)->required(),
                            TextInput::make('auth_session_cap_min_age_days')
                                ->label('أقصر عمر يبلغه السقف (بالأيام)')
                                ->helperText('السقف لا يحذف صفّاً أحدث من هذا. أطول من مدّة الاحتفاظ، وإلّا لم يبقَ للحساب سجلّ يُقرَأ.')
                                ->integer()->minValue(1)->maxValue(65535)->required(),
                        ]),
                    Section::make('المحادثات')
                        ->description('مراسلة المدرّسين من صفحة الكورس وصفحة المدرّس.')
                        ->schema([
                            TextInput::make('prospect_message_cap')
                                ->label('رسائل غير المشترك قبل أوّل ردّ من المدرّس')
                                ->helperText('من لا يدرس عند المدرّس يرسل هذا العدد ثمّ ينتظر الردّ؛ الطالب ووليّ أمره يتشاركان العدد، وأوّل ردّ من فريق المدرّس يرفع الحدّ نهائياً.')
                                ->integer()->minValue(1)->maxValue(50)->required(),
                        ]),
                    Section::make('المدارس')
                        ->description('الدول التي يختار طلابها مدرستهم إلزاماً عند التسجيل.')
                        ->schema([
                            TagsInput::make('schools_required_countries')
                                ->label('دول المدرسة الإجبارية')
                                ->helperText('رمز الدولة بحرفين لاتينيين، مثل QA. الطالب من دولة خارج القائمة لا يُسأل عن مدرسته.')
                                ->nestedRecursiveRules(['string', 'regex:/^[A-Za-z]{2}$/']),
                        ]),
                    Section::make('عدد العناصر في كل صفحة')
                        ->description('كم منتجاً أو كورساً أو مدرّساً أو تقييماً يظهر في الصفحة الواحدة قبل أرقام الصفحات.')
                        ->columns(2)
                        ->schema(array_map(
                            static fn (string $list): TextInput => TextInput::make('page_size_'.$list)
                                ->label(ListingPageSizes::FIELDS[$list][0])
                                ->integer()->minValue(1)->maxValue(ListingPageSizes::MAX)->required(),
                            array_keys(ListingPageSizes::FIELDS),
                        )),
                    Section::make('السبّورة')
                        ->description('حدود سبّورة المدرّس: حجم الصفحة الواحدة، ومجموع صفحات السبّورة، وعدد صفحاتها.')
                        ->schema([
                            TextInput::make('whiteboard_max_scene_mb')
                                ->label('أقصى حجم لمحتوى الصفحة الواحدة')
                                ->suffix('ميغابايت')
                                ->numeric()->minValue(0.1)->step(0.1)->required(),
                            TextInput::make('whiteboard_max_board_mb')
                                ->label('أقصى حجم لكل صفحات السبّورة معاً')
                                ->helperText('تُحمَّل الصفحات كلّها عند فتح السبّورة، فهذا الرقم هو ما ينتظره المدرّس.')
                                ->suffix('ميغابايت')
                                ->numeric()->minValue(1)->step(1)->required(),
                            TextInput::make('whiteboard_max_pages_per_board')
                                ->label('أقصى عدد صفحات في السبّورة الواحدة')
                                ->integer()->minValue(1)->maxValue(1000)->required(),
                            TextInput::make('whiteboard_max_board_file_mb')
                                ->label('أقصى حجم لملفات السبّورة الواحدة (صور وPDF)')
                                ->helperText('الملفّ الذي لم تعد أيّ صفحة تستخدمه يُحذَف ليلاً، فلا يُحسَب بعدها.')
                                ->suffix('ميغابايت')
                                ->numeric()->minValue(1)->step(1)->required(),
                        ]),
                    Section::make('سعة التخزين لكل مدرّس')
                        ->description('أقصى ما يحتفظ به كل حساب مدرّس على خادم المنصة. من لم يُعتمد مدرّسه بعد يأخذ عُشر هذه الأرقام. الفيديو لا يُحسب هنا.')
                        ->schema([
                            TextInput::make('workspace_files_gb')
                                ->label('ملفات الدروس والمتجر والسبّورات معاً')
                                ->suffix('غيغابايت')
                                ->numeric()->minValue(0.5)->step(0.5)->required(),
                            TextInput::make('workspace_boards_gb')
                                ->label('محتوى صفحات كل السبّورات معاً')
                                ->suffix('غيغابايت')
                                ->numeric()->minValue(0.5)->step(0.5)->required(),
                            TextInput::make('workspace_boards_count')
                                ->label('أقصى عدد سبّورات')
                                ->integer()->minValue(10)->required(),
                        ]),
                    Section::make('الفيديو')
                        ->description('هذه هي الحدودُ المعلَنةُ للمزوّد والمفروضةُ عند الرفع معاً؛ رقمان مختلفان يعني وعداً يخالف ما يُقبَل.')
                        ->schema([
                            /*
                            | ⚠️ بالميغابايت على الشاشة وبالبايت في الصفّ. المقسومُ
                            | ‏1,048,576 لا مليون: هو ما يطبعُ به `MediaLimits::humanBytes()`
                            | رسالةَ الرفضِ للمدرّس، فالرقمانِ يتطابقانِ حرفاً.
                            */
                            TextInput::make('max_size_bytes')
                                ->label('الحد الأقصى لحجم الملف')
                                ->suffix('ميغابايت')
                                ->numeric()->minValue(1)->step(1)->rule('decimal:0,2')->required()
                                ->formatStateUsing(fn (mixed $state): mixed => is_numeric($state)
                                    ? round((float) $state / self::BYTES_PER_MEGABYTE, 2)
                                    : $state)
                                ->dehydrateStateUsing(fn (mixed $state): ?int => is_numeric($state)
                                    ? (int) round((float) $state * self::BYTES_PER_MEGABYTE)
                                    : null),
                            TextInput::make('max_duration_seconds')
                                ->label('الحد الأقصى لمدة الفيديو (ثانية)')
                                ->integer()->minValue(1)->required(),
                            TextInput::make('grant_ttl_seconds')
                                ->label('عمر منحة التشغيل (ثانية)')
                                ->helperText('تُجدَّد تلقائياً أثناء المشاهدة؛ القيمة القصيرة تعني توقّفاً أسرع عند انتهاء الجلسة.')
                                ->integer()->minValue(30)->required(),
                            TextInput::make('trial_link_ttl_seconds')
                                ->label('عمر رابط الحصة التجريبية للزوار (ثانية)')
                                ->helperText('يتجدّد أثناء المشاهدة؛ والرابط الصادر يبقى صالحاً حتى نهايته.')
                                ->integer()->minValue(60)->required(),
                            TextInput::make('trial_requests_per_minute')
                                ->label('طلبات الحصة التجريبية في الدقيقة لكل عنوان')
                                ->helperText('مشاهد واحد يحتاج طلبين عند البدء وطلباً كل ثلثي عمر الرابط.')
                                ->integer()->minValue(5)->required(),
                            TextInput::make('max_renewals')
                                ->label('أقصى عدد تجديدات لجلسة مشاهدة واحدة')
                                ->integer()->minValue(1)->required(),
                            PercentInput::make('watched_share', minPercent: 5)
                                ->label('نسبة المشاهدة التي تُعدّ «شاهد التسجيل» (من 5 إلى 100)')
                                ->helperText('من مدة التسجيل، وتُحسب من الأجزاء التي شُغّلت فعلاً لا من التقديم. من بلغها خلال المهلة يتحوّل من «غائب» إلى «حاضر — شاهد التسجيل».')
                                ->step(5)->required(),
                            TextInput::make('watched_fallback_seconds')
                                ->label('مدة «شاهد التسجيل» حين لا تُعرف مدة الفيديو (ثانية)')
                                ->integer()->minValue(1)->required(),
                        ]),
                    /*
                    | ⛔ **هذه الأرقامُ هي «حصّةُ المنصّة»، ولم تكنْ لها شاشةٌ قطّ.**
                    |
                    | `BillingPricingController` موجودٌ بمسارَيه
                    | (`GET`/`PUT /admin/billing/pricing`) وبصلاحيّةِ
                    | `billing.pricing.manage`، وتعليقُه يقولُ إنّ الحارسَينِ
                    | «يُداران من الشاشةِ نفسِها» — **ولا شاشةَ في المنتَجِ كلِّه
                    | تنادِيه**، لا في اللوحةِ ولا في الواجهة. فبقيَت الأربعةُ على
                    | أصفارِها المبذورة، وكلُّ بيعةٍ على المنصّةِ سُجِّلَت بحصّةٍ
                    | صفر: «إذنٌ لا يصلُه رابط» يرتدي مالاً.
                    |
                    | قِيسَ على الإنتاج 2026-09-04: أربعةُ صفوفٍ بقيمةِ `0`، وشراءُ
                    | الأرصدةِ الوحيدُ بـ`operating_fee_minor = 0` و
                    | `gateway_fee_minor = 0` على ‏٤٨٠ ر.ق.
                    |
                    | ⚠️ **وتغييرُها لا يُعيدُ تسعيرَ ما بيعَ سلفاً**: كلُّ شراءٍ
                    | يحملُ لقطتَه الرباعيّةَ تُكتَبُ مرّةً ولا تُحسَبُ ثانيةً
                    | (‏FR-021ح)، فالرقمُ الجديدُ للبيعةِ التالية.
                    */
                    Section::make('التسعير ورسوم المنصّة')
                        ->description('حصّةُ المنصّة من كلّ حصّة. تسري على ما يُباع بعد الحفظ — ولا تمسّ شراءً تمّ سلفاً.')
                        ->columns(2)
                        ->schema([
                            /*
                            | ⛔ بالوحدةِ الكبرى (قرارُ المالك ٢٠٢٦-٠٩-٢٧): ‏٥٫٠٠ تُكتَبُ 5،
                            | ويُخزَّنُ 500. هذه صفوفُ مفتاحٍ وقيمةٍ لا عمودُ نموذج، فالتحويلُ
                            | في `BillingSettings` — صاحبِ المفاتيح — قراءةً وكتابة، لا هنا.
                            */
                            MoneyInput::make('operating_fee_individual', fn (): string => app(BillingSettings::class)->currency())
                                ->label('رسوم التشغيل — حصّة فرديّة')
                                ->helperText('‏5.00 تُكتَبُ 5')
                                ->required(),
                            /*
                            | ⚠️ رسمٌ للمجموعةِ على حدة: استضافةُ حصّةِ مجموعةٍ
                            | تكلِّفُ مرّةً لا مرّةً لكلِّ طالب، ورسمٌ واحدٌ
                            | يُضاعِفُ الهامشَ بصمتٍ على كلِّ حصّةٍ جماعيّة.
                            */
                            MoneyInput::make('operating_fee_group', fn (): string => app(BillingSettings::class)->currency())
                                ->label('رسوم التشغيل — حصّة مجموعة')
                                ->helperText('استضافةُ المجموعة تكلّف مرّةً لا مرّةً لكلّ طالب')
                                ->required(),
                            /*
                            | ⚠️ السقفُ ‏٩٩٩٩ لا ‏١٠٠٠٠: بوّابةٌ تأخذُ الدفعةَ كاملةً
                            | تجعلُ معادلةَ الرفعِ غيرَ قابلةٍ للحلّ، و
                            | `CostPlusPricing` يرمي بدلَ أن يُسعِّرَ برقمٍ خرجَ من
                            | قسمةٍ صارت سالبة.
                            */
                            TextInput::make('gateway_fee_bps')
                                ->label('نسبة بوابة الدفع (نقاط أساس)')
                                ->helperText('‏2.5% تُكتب 250 — والحدّ الأقصى 9999')
                                ->integer()->minValue(0)->maxValue(9999)->required(),
                            MoneyInput::make('gateway_fixed_fee', fn (): string => app(BillingSettings::class)->currency())
                                ->label('الرسم الثابت للبوّابة')
                                ->required(),
                            TextInput::make('stop_selling_after_days')
                                ->label('إيقاف البيع بعد (يوماً)')
                                ->helperText('حارسُ الأمانة: رصيدٌ لم يُستهلَك بعد هذه المدّة يوقف بيع المزيد')
                                ->integer()->minValue(1)->maxValue(3650)->required(),
                            TextInput::make('max_unredeemed_credits')
                                ->label('أقصى رصيد غير مستهلَك (حصص)')
                                ->integer()->minValue(1)->maxValue(1000)->required(),
                        ]),
                    Actions::make([
                        Action::make('save')->label('حفظ')->submit('save'),
                    ]),
                ])->livewireSubmitHandler('save'),
            ])
            ->statePath('data');
    }

    public function save(): void
    {
        /** @var array<string, mixed> $data */
        $data = $this->form->getState();
        $userId = Auth::id();
        $userId = is_int($userId) ? $userId : null;

        // ⚠️ `trim`، فاسمٌ بفراغٍ في طرفِه يظهرُ في `<title>` ولا يُرى في الحقل.
        PlatformSettings::set('platform.name', trim((string) $data['platform_name']), $userId);

        /*
        | ⚠️ الأرقامُ وحدَها، والتطبيعُ عندَ الكتابةِ لا عندَ القراءة. الرابطُ
        | `wa.me/<digits>` لا يقبلُ «+» ولا مسافةً ولا شَرطة، وتطبيعٌ عندَ كلِّ
        | قارئٍ هو تهجئةٌ في كلِّ ملفٍّ يقرأ. يُكتَبُ مرّةً على الشكلِ الذي
        | يُستعمَلُ به.
        */
        foreach (['legal_name', 'postal_address', 'contact_email'] as $field) {
            PlatformSettings::set('platform.'.$field, trim((string) ($data[$field] ?? '')), $userId);
        }

        PlatformSettings::set(
            'platform.support_whatsapp',
            (string) preg_replace('/[^0-9]/', '', (string) ($data['support_whatsapp'] ?? '')),
            $userId,
        );

        /*
        | ⚠️ خريطةٌ واحدةٌ تُكتَبُ كاملةً في كلِّ حفظ، فالخانةُ التي أفرغَها
        | المشغِّلُ تُفرَغُ فعلاً. كتابةُ المملوءِ وحدَه تُبقي رقمَ حسابٍ قديماً
        | حيّاً بعدَ أن مسحَه صاحبُه — وهو رقمٌ يُحوَّلُ إليه مال.
        */
        PlatformSettings::set(
            'billing.transfer',
            collect(TransferInstructions::FIELDS)
                ->mapWithKeys(fn (string $field): array => [
                    $field => trim((string) ($data['transfer_'.$field] ?? '')),
                ])
                ->all(),
            $userId,
        );
        PlatformSettings::set('auth.device_limits', ['student' => (int) $data['student_device_limit']], $userId);
        PlatformSettings::set('auth.two_factor_grace_days', (int) $data['two_factor_grace_days'], $userId);
        PlatformSettings::set('auth.auth_session_cap_per_user', (int) $data['auth_session_cap_per_user'], $userId);
        PlatformSettings::set('auth.auth_session_cap_min_age_days', (int) $data['auth_session_cap_min_age_days'], $userId);
        PlatformSettings::set('auth.session_idle_days', (int) $data['session_idle_days'], $userId);
        $this->saveSessionRetention((int) $data['auth_session_retain_days']);
        PlatformSettings::set('community.chat.prospect_message_cap', max(1, (int) $data['prospect_message_cap']), $userId);
        foreach (array_keys(ListingPageSizes::FIELDS) as $list) {
            PlatformSettings::set(ListingPageSizes::key($list), ListingPageSizes::clamp((int) $data['page_size_'.$list]), $userId);
        }
        PlatformSettings::set(
            'schools.required_countries',
            array_values(array_unique(array_map(
                static fn (mixed $code): string => strtoupper(trim((string) $code)),
                (array) ($data['schools_required_countries'] ?? []),
            ))),
            $userId,
        );
        // The cached course and teacher lists were built at the old size, and
        // `/signup/schools` carries the required countries just written.
        MarketplaceCache::flush();
        PlatformSettings::set('whiteboard.max_scene_bytes', (int) round((float) $data['whiteboard_max_scene_mb'] * self::BYTES_PER_MEGABYTE), $userId);
        PlatformSettings::set('whiteboard.max_board_bytes', (int) round((float) $data['whiteboard_max_board_mb'] * self::BYTES_PER_MEGABYTE), $userId);
        PlatformSettings::set('whiteboard.max_pages_per_board', (int) $data['whiteboard_max_pages_per_board'], $userId);
        PlatformSettings::set('whiteboard.max_board_file_bytes', (int) round((float) $data['whiteboard_max_board_file_mb'] * self::BYTES_PER_MEGABYTE), $userId);
        PlatformSettings::set('media.max_workspace_bytes', (int) round((float) $data['workspace_files_gb'] * (self::BYTES_PER_MEGABYTE * 1024)), $userId);
        PlatformSettings::set('whiteboard.max_workspace_board_bytes', (int) round((float) $data['workspace_boards_gb'] * (self::BYTES_PER_MEGABYTE * 1024)), $userId);
        PlatformSettings::set('whiteboard.max_boards_per_workspace', (int) $data['workspace_boards_count'], $userId);
        PlatformSettings::set('media.max_size_bytes', (int) $data['max_size_bytes'], $userId);
        PlatformSettings::set('media.max_duration_seconds', (int) $data['max_duration_seconds'], $userId);
        PlatformSettings::set('media.grant_ttl_seconds', (int) $data['grant_ttl_seconds'], $userId);
        PlatformSettings::set('media.trial_link_ttl_seconds', (int) $data['trial_link_ttl_seconds'], $userId);
        PlatformSettings::set('media.trial_requests_per_minute', (int) $data['trial_requests_per_minute'], $userId);
        PlatformSettings::set('media.max_renewals', (int) $data['max_renewals'], $userId);
        PlatformSettings::set('media.watched_share', (float) $data['watched_share'], $userId);
        PlatformSettings::set('media.watched_fallback_seconds', (int) $data['watched_fallback_seconds'], $userId);

        // المفاتيحُ بنصِّها كما يقرؤها `BillingSettings` — هجاءٌ ثانٍ هنا يكتبُ
        // صفّاً لا يقرؤه أحدٌ وشاشةً تُظهِرُ ما لا يُسعِّرُ به المنتَج.
        $billing = app(BillingSettings::class);
        $billing->setOperatingFee(ClassSessionType::Individual, $data['operating_fee_individual'], $userId);
        $billing->setOperatingFee(ClassSessionType::Group, $data['operating_fee_group'], $userId);
        PlatformSettings::set('billing.gateway_fee_bps', (int) $data['gateway_fee_bps'], $userId);
        $billing->setGatewayFixedFee($data['gateway_fixed_fee'], $userId);
        PlatformSettings::set('billing.stop_selling_after_days', (int) $data['stop_selling_after_days'], $userId);
        PlatformSettings::set('billing.max_unredeemed_credits', (int) $data['max_unredeemed_credits'], $userId);

        Notification::make()->success()->title('حُفظت الإعدادات')->send();
    }

    /**
     * The retention, written where the privacy screen reads it.
     *
     * ⛔ THROUGH `SaveDataCategory`, NEVER WITH A RAW `update()`. That Action is
     * the only place the bounds live — zero is "erase everything older than this
     * instant", 65,536 runs `created_at + n days` off the end of the calendar and
     * raises ERROR 1441 on MySQL, killing the whole sweep including every other
     * category, and spec 038 adds a floor of its own because
     * `playback_grants.issued_ip_hash` holds the same value as a session's and is
     * pruned only a week after the grant expires. A raw write skips all three.
     *
     * ⚠️ AND THE VALUE STAYS IN `data_categories.retain_days` rather than moving
     * to `platform_settings` beside its two siblings. `DataCategoryResource` sends
     * it to «خصوصيّتي» with a sentence built from it, and a row with no duration
     * prints «يُحفظ ما دام الحساب قائماً» — a privacy notice that lies. The owner
     * asked for one place to EDIT the three numbers, which this is; where each is
     * stored is a different question.
     *
     * ⚠️ AND IT IS THE FIRST TIME A FILAMENT PAGE IN THIS TREE CALLS AN ACTION
     * FROM ANOTHER MODULE (measured: 25 such calls, all within their own module),
     * so it is named as a decision rather than left to read as an oversight. This
     * page already imports `Payments\Support\BillingSettings` and
     * `LiveSessions\Enums\ClassSessionType` — reads across the same boundary.
     * The alternative was writing the column raw, which is the one thing the
     * guards above forbid.
     */
    private function saveSessionRetention(int $days): void
    {
        $save = app(SaveDataCategory::class);

        foreach (['auth_session', 'device'] as $key) {
            $category = DataCategory::query()->where('key', $key)->first();

            if ($category !== null) {
                $save->handle(['retain_days' => $days], $category);
            }
        }
    }
}
