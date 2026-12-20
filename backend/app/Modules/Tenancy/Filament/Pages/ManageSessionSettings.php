<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Filament\Pages;

use App\Filament\NavigationGroups;
use App\Filament\Support\PercentInput;
use App\Models\User;
use App\Modules\LiveSessions\Support\SessionSettings;
use App\Modules\Tenancy\Support\PlatformSettings;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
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
 * ⛔ **ستّةَ عشرَ رقماً تُدارُ بها كلُّ حصّةٍ حيّةٍ على المنصّة — ولم تكنْ لواحدٍ
 * منها شاشة.**
 *
 * `config/sessions.php` يفتحُ بجملةٍ صريحة: «حدٌّ لا يتغيّرُ إلّا بشحنِ كود هو حدٌّ
 * لا يضبطُه أحد»، و‏FR-021أ يمنعُ تثبيتَ سلّمِ الحضورِ في الشيفرةِ أصلاً. ومع ذلك
 * كانت الطريقةُ الوحيدةُ لتحريكِ أيٍّ منها **تحريرَ صفٍّ في قاعدةِ الإنتاجِ
 * يدويّاً** — وهو أسوأُ من النشرِ لا أفضل: لا يُسجِّلُ من فعلَه، ولا يمرُّ بمدىً
 * مسموح، ولا يُبطِلُ الذاكرةَ المخبّأة.
 *
 * ⚠️ **وأربعةٌ منها لم تكنْ في `PlatformSettings::KEYS` أصلاً** —
 * `ticket_ttl_minutes` و`max_participants` وتنبيها فشلِ التسجيل. كانت تُقرَأُ
 * صحيحةً لأنّ `SessionSettings` يُمرِّرُ ارتدادَها صراحةً، لكنّ مفتاحاً خارجَ
 * الخريطةِ غائبٌ عن `all()` وعن `flush()`: لا تراه اللوحةُ ولا يُبطِلُه مسحُ
 * الذاكرة. نفسُ العطلِ الذي وثّقَه صفّا المتجرِ ثمّ صفّا الفوترةِ من بعدِهما.
 *
 * ⚠️ **والحقولُ تُعلَنُ مرّةً واحدةً في {@see fields()}**، ويقرأُ منها `save()`.
 * ستّةَ عشرَ سطرَ `set()` مكتوبةً بيدٍ هي ستّةَ عشرَ فرصةً لهجاءٍ ثانٍ يكتبُ صفّاً
 * لا يقرؤه أحد — وهو بالضبطِ ما حدثَ لمفاتيحِ الفوترة. والاختبارُ يمشي هذه
 * القائمةَ ويُسقِطُ البناءَ على أيِّ مفتاحٍ فيها ليس في `KEYS`.
 *
 * صلاحيّةُ الوصولِ `is_super_admin` لا صلاحيّةَ مساحة، كجارتِها
 * {@see ManagePlatformSettings}: هذه أرقامُ المنصّةِ كلِّها، ومدرّسٌ واحدٌ لا
 * يقرِّرُ متى يُفتَحُ بابُ الغرفةِ لبقيّةِ المنصّة.
 *
 * @property-read Schema $form
 */
class ManageSessionSettings extends Page
{
    protected string $view = 'filament.pages.manage-session-settings';

    protected static ?string $slug = 'session-settings';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedVideoCamera;

    protected static string|UnitEnum|null $navigationGroup = NavigationGroups::SETTINGS_AND_ACCESS;

    protected static ?int $navigationSort = 20;

    /** @var array<string, mixed>|null */
    public ?array $data = [];

    /**
     * The form field => the `platform_settings` key it writes, and how to cast it.
     *
     * ⚠️ ONE DECLARATION, NOT SIXTEEN HAND-WRITTEN `set()` LINES. A key spelled one
     * way on the way in and another on the way out is a screen showing a number the
     * product does not use — silently, because both spellings resolve to a default.
     * That is exactly how the two billing keys ended up written by a panel and
     * absent from the map they are listed in.
     *
     * @return array<string, array{key: string, cast: 'int'|'float'|'string'}>
     */
    public static function fields(): array
    {
        return [
            'grace_minutes' => ['key' => 'sessions.grace_minutes', 'cast' => 'int'],
            'absence_threshold_ratio' => ['key' => 'sessions.absence_threshold_ratio', 'cast' => 'float'],
            'required_stay_ratio' => ['key' => 'sessions.required_stay_ratio', 'cast' => 'float'],
            'teacher_required_stay_ratio' => ['key' => 'sessions.teacher_required_stay_ratio', 'cast' => 'float'],
            'attendance_edit_window_hours' => ['key' => 'sessions.attendance_edit_window_hours', 'cast' => 'int'],
            'make_up_days' => ['key' => 'sessions.make_up_days', 'cast' => 'int'],
            'join_window_minutes' => ['key' => 'sessions.join_window_minutes', 'cast' => 'int'],
            'ticket_ttl_minutes' => ['key' => 'sessions.ticket_ttl_minutes', 'cast' => 'int'],
            'presence_interval_seconds' => ['key' => 'sessions.presence_interval_seconds', 'cast' => 'int'],
            'max_participants' => ['key' => 'sessions.max_participants', 'cast' => 'int'],
            'cancellation_window_minutes' => ['key' => 'sessions.cancellation_window_minutes', 'cast' => 'int'],
            'private_request_ttl_hours' => ['key' => 'sessions.private_request_ttl_hours', 'cast' => 'int'],
            'private_request_max_pending' => ['key' => 'sessions.private_request_max_pending', 'cast' => 'int'],
            'min_lead_minutes' => ['key' => 'sessions.min_lead_minutes', 'cast' => 'int'],
            'freeze_max_days' => ['key' => 'sessions.freeze_max_days', 'cast' => 'int'],
            'freeze_max_per_month' => ['key' => 'sessions.freeze_max_per_month', 'cast' => 'int'],
            'report_delay_minutes' => ['key' => 'sessions.report_delay_minutes', 'cast' => 'int'],
            'recording_failure_alert_threshold' => ['key' => 'sessions.recording_failure_alert_threshold', 'cast' => 'int'],
            'recording_failure_alert_window_hours' => ['key' => 'sessions.recording_failure_alert_window_hours', 'cast' => 'int'],
        ];
    }

    public static function canAccess(): bool
    {
        /** @var User|null $user */
        $user = Auth::user();

        return $user?->isSuperAdmin() ?? false;
    }

    public static function getNavigationLabel(): string
    {
        return 'إعدادات الحصص';
    }

    public function getTitle(): string
    {
        return 'إعدادات الحصص المباشرة';
    }

    public function mount(SessionSettings $settings): void
    {
        /*
        | ⚠️ يُقرَأُ من {@see SessionSettings} لا من `PlatformSettings::get()`
        | خامّاً — نفسُ السببِ المكتوبِ في `ManagePlatformSettings` عن أرقامِ
        | الفوترة: تلك الطرقُ تحملُ الارتدادَ إلى `config/sessions.php`، وأربعةٌ من
        | هذه المفاتيحِ **لا صفَّ لها على الإنتاج**. قراءةٌ خامٌّ تعرضُ خانةً فارغةً
        | عن رقمٍ يعملُ فعلاً، فيحفظُها المشغِّلُ صفراً ظانّاً أنّه لم يغيّرْ شيئاً
        | — وصفرٌ في نسبةِ البقاءِ المطلوبةِ يجعلُ كلَّ طالبٍ حاضراً في اللحظةِ
        | التي يدخلُ فيها.
        |
        | النِّسَبُ الثلاثُ تُقرَأُ بمفاتيحِها لأنّ `SessionSettings` لا يكشفُها
        | إلّا محلولةً في مقابلِ حصّةٍ بعينِها — وهنا لا حصّةَ نسألُ عنها.
        */
        $this->form->fill([
            'timezone' => $settings->timezone(),
            'grace_minutes' => $settings->graceMinutes(),
            'absence_threshold_ratio' => (float) PlatformSettings::get('sessions.absence_threshold_ratio', 0.5),
            'required_stay_ratio' => (float) PlatformSettings::get('sessions.required_stay_ratio', 0.5),
            'teacher_required_stay_ratio' => (float) PlatformSettings::get('sessions.teacher_required_stay_ratio', 0.8),
            'attendance_edit_window_hours' => $settings->attendanceEditWindowHours(),
            'make_up_days' => $settings->makeUpDays(),
            'join_window_minutes' => $settings->joinWindowMinutes(),
            'ticket_ttl_minutes' => $settings->ticketTtlMinutes(),
            'presence_interval_seconds' => $settings->presenceIntervalSeconds(),
            'max_participants' => $settings->maxParticipants(),
            'cancellation_window_minutes' => $settings->cancellationWindowMinutes(),
            'private_request_ttl_hours' => $settings->privateRequestTtlHours(),
            'private_request_max_pending' => $settings->privateRequestMaxPending(),
            'min_lead_minutes' => $settings->minLeadMinutes(),
            'freeze_max_days' => $settings->freezeMaxDays(),
            'freeze_max_per_month' => $settings->freezeMaxPerMonth(),
            'report_delay_minutes' => $settings->reportDelayMinutes(),
            'recording_failure_alert_threshold' => $settings->recordingFailureAlertThreshold(),
            'recording_failure_alert_window_hours' => $settings->recordingFailureAlertWindowHours(),
        ]);
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Form::make([
                    /*
                    | ⛔ **للقراءةِ فقط، والمجدوِلُ هو السبب.** كانَ هذا الحقلُ يكتبُ
                    | صفّاً في `platform_settings`، بينما `routes/console.php`
                    | يقرأُ `SESSIONS_TIMEZONE` لأنّه يُحمَّلُ عندَ إقلاعِ
                    | `schedule:work` وقبلَ أن تكونَ القاعدةُ متاحة — فحفظٌ هنا كانَ
                    | يُحرِّكُ يومَ الفوترةِ وحدودَ الأسبوعِ ويتركُ المهامَّ الليليّةَ
                    | على الساعةِ القديمة. مصدرٌ واحدٌ الآن: البيئة.
                    |
                    | ⚠️ وهذه منطقةُ **حدودِ اليوم** لا منطقةُ العرض: كلُّ مستخدمٍ
                    | يرى المواعيدَ بتوقيتِه هو (`users.timezone`، وإلّا متصفّحُه).
                    */
                    Section::make('التوقيت')
                        ->description('منطقةُ المنصّة التي يُحسَب بها حدُّ اليوم والأسبوع (يوم الفوترة، أيام التجميد، أسبوع المكافآت، مواعيد المهام الليلية). كلُّ مستخدم يرى المواعيد بتوقيته هو. التخزين UTC دائماً.')
                        ->schema([
                            Select::make('timezone')
                                ->label('منطقة المنصّة')
                                ->options(array_combine(
                                    timezone_identifiers_list(),
                                    timezone_identifiers_list(),
                                ))
                                ->helperText('تُضبَط من متغيّر البيئة SESSIONS_TIMEZONE ثم إعادة تشغيل العمّال والمجدوِل — لا من هنا.')
                                ->disabled()
                                ->dehydrated(false),
                        ]),

                    /*
                    | سلّمُ الحضور (FR-021أ · FR-056).
                    |
                    | ⚠️ النِّسَبُ تُحَلُّ في مقابلِ **طولِ كلِّ حصّةٍ على حدة**
                    | داخلَ `SessionSettings::ratioOfDuration()` — «نصفُ الحصّة»
                    | قاعدةٌ واحدةٌ لا أربعُ نسخٍ تُقرِّبُ كلٌّ منها على هواها.
                    | ولذلك حدُّها الأدنى ‏٠٫٠١ لا صفر: صفرٌ في «الغياب» يُعلِنُ كلَّ
                    | مقعدٍ غائباً لحظةَ البدء، وصفرٌ في «البقاء» يجعلُ الجميعَ
                    | حاضرينَ بلا أن يبقى أحد.
                    */
                    Section::make('الحضور والغياب')
                        ->description('نِسَبٌ من طولِ الحصّة نفسِها، تُحسَب لكلّ حصّة على حدة — لا دقائقَ ثابتة.')
                        ->columns(2)
                        ->schema([
                            TextInput::make('grace_minutes')
                                ->label('مهلة التأخير (دقائق)')
                                ->helperText('الدخولُ خلالها يُسجَّل «حاضر» لا «متأخّر».')
                                ->integer()->minValue(0)->maxValue(120)->required(),
                            PercentInput::make('absence_threshold_ratio', minPercent: 1)
                                ->label('نسبة إعلان الغياب')
                                ->helperText('مقعدٌ بلا نبضةٍ حتى هذه النسبة من طول الحصّة يُعلَن غائباً — في حينه لا في آخرها. ‏50 تعني النصف.')
                                ->step(5)->required(),
                            PercentInput::make('required_stay_ratio', minPercent: 1)
                                ->label('نسبة البقاء المطلوبة من الطالب')
                                ->helperText('أقلُّ منها يُسجَّل «متأخّر» بدل «حاضر».')
                                ->step(5)->required(),
                            /*
                            | ⚠️ هذه وحدَها تُقرِّرُ **أجرَ المدرّس**: بقاؤه دونَها
                            | يعني أنّ الحصّةَ لم تُسلَّم، فلا `SessionDelivered` ولا
                            | وحدةَ تدريسٍ ولا قيدَ دفتر.
                            */
                            PercentInput::make('teacher_required_stay_ratio', minPercent: 1)
                                ->label('نسبة البقاء المطلوبة من المدرّس')
                                ->helperText('دونها لا تُحتسَب الحصّة مُسلَّمة — ولا يُستحَقّ أجرُها.')
                                ->step(5)->required(),
                            TextInput::make('attendance_edit_window_hours')
                                ->label('مهلة تعديل الحضور يدويّاً (ساعات)')
                                ->helperText('بعدها يحتاج التعديلُ صلاحيّةً إداريّةً أعلى من صلاحيّة المدرّس نفسه.')
                                ->integer()->minValue(0)->maxValue(720)->required(),
                            TextInput::make('make_up_days')
                                ->label('مهلة تعويض الحصة بالتسجيل أو الملف (أيام)')
                                ->helperText('تُحسَب من أول نزول للتسجيل، أو من نهاية الحصة إن لم يكن لها تسجيل.')
                                ->integer()->minValue(1)->maxValue(90)->required(),
                        ]),

                    Section::make('الغرفة والدخول')
                        ->description('من يدخل، ومتى، وكم يبقى المفتاحُ صالحاً.')
                        ->columns(2)
                        ->schema([
                            /*
                            | ⚠️ **يسري على الحصصِ التي تُفتَحُ بعدَ الحفظِ لا على
                            | الجارية.** `OpenBroadcastRoom` يجدولُ إغلاقَ الغرفةِ
                            | بتأخيرٍ يُحسَبُ لحظةَ الفتح، فالقيمةُ الجديدةُ لا
                            | تُحرِّكُ موعدَ إغلاقِ غرفةٍ مفتوحةٍ الآن.
                            */
                            TextInput::make('join_window_minutes')
                                ->label('نافذة الدخول قبل البدء وبعد الانتهاء (دقائق)')
                                ->helperText('تسري على الحصص التي تُفتَح بعد الحفظ؛ الغرفةُ المفتوحة الآن تُغلَق بالقيمة القديمة.')
                                ->integer()->minValue(0)->maxValue(240)->required(),
                            /*
                            | ⚠️ التذكرةُ هي البابُ كلُّه، و**المزوّدُ لا يملكُ
                            | إبطالَها**: تذكرةٌ ما تزالُ داخلَ عمرِها تُعيدُ بناءَ
                            | غرفةٍ أُغلِقَت للتوّ. ما يُبقي البابَ موصداً حارسانِ
                            | لنا — رفضُ الإصدارِ بعدَ الإغلاق، وإعادةُ السؤالِ في
                            | كلِّ نبضةِ حضور — والعمرُ القصيرُ هو ما يُقلِّصُ
                            | الفجوةَ بينَهما. والافتراضُ في مكتبةِ المزوّدِ نفسِها
                            | **أربعُ ساعات**.
                            */
                            TextInput::make('ticket_ttl_minutes')
                                ->label('عمر تذكرة الدخول (دقائق)')
                                ->helperText('المزوّد لا يستطيع إبطالَ تذكرةٍ صدرت — فالعمرُ القصير هو الحارس. الافتراض في مكتبته أربعُ ساعات.')
                                ->integer()->minValue(1)->maxValue(360)->required(),
                            /*
                            | ⚠️ **يسافرُ على تذكرةِ الدخولِ نفسِها**
                            | (`JoinTicketResource`)، فالمتصفّحُ يلتقطُ القيمةَ
                            | الجديدةَ عندَ الدخولِ التالي بلا نشر. والخادمُ يمنحُ
                            | نبضةً واحدةً **ضعفَ** هذه المدّةِ على الأكثر، فتقصيرُها
                            | يُقلِّلُ أيضاً ما يُتسامَحُ به من انقطاعٍ واحد.
                            */
                            TextInput::make('presence_interval_seconds')
                                ->label('فاصل نبضة الحضور (ثواني)')
                                ->helperText('يصل المتصفّحَ مع تذكرة الدخول. النبضةُ الواحدة تُضيف ضعفَ هذا الرقم على الأكثر — وهو ما يمنع احتسابَ انقطاعٍ طويل حضوراً.')
                                ->integer()->minValue(5)->maxValue(300)->required(),
                            TextInput::make('max_participants')
                                ->label('أقصى عدد داخل الغرفة')
                                ->helperText('يُمرَّر إلى المزوّد عند إنشاء الغرفة، ويشمل المدرّسَ ومُسجِّلَ الحصّة.')
                                ->integer()->minValue(2)->maxValue(500)->required(),
                        ]),

                    Section::make('الحجز والطلبات الخاصّة')
                        ->description('متى يُفلِت المقعدُ من صاحبه، وكم طلباً خاصّاً يحتمل بريدُ المدرّس.')
                        ->columns(2)
                        ->schema([
                            /*
                            | ⚠️ هذه اللحظةُ هي التي **يُجمَّدُ عندَها عددُ المقاعدِ
                            | المحاسَبيّ**: الإلغاءُ قبلَها يُطلِقُ المقعد، وبعدَها
                            | يُحاسَبُ عليه ويُثبَّتُ العددُ الذي تُبنى عليه التسوية.
                            */
                            TextInput::make('cancellation_window_minutes')
                                ->label('نافذة الإلغاء قبل البدء (دقائق)')
                                ->helperText('قبلها يُطلَق المقعد؛ بعدها يُحاسَب عليه ويُجمَّد عددُ المقاعد الذي تُبنى عليه التسوية.')
                                ->integer()->minValue(0)->maxValue(20160)->required(),
                            TextInput::make('private_request_ttl_hours')
                                ->label('مهلة انتظار الطلب الخاصّ (ساعات)')
                                ->helperText('بعدها ينتهي الطلبُ من نفسه بدل أن يبقى معلّقاً بلا جواب.')
                                ->integer()->minValue(1)->maxValue(720)->required(),
                            /*
                            | ⚠️ السقفُ هو ما يجعلُ الطلبَ قابلاً للرفض: لا يحجزُ
                            | مقعداً ولا يُحرِّكُ رصيداً — وهو نفسُه ما يجعلُه
                            | رخيصاً بما يكفي لإغراقِ أسبوعِ مدرّسٍ كاملٍ في دقيقة.
                            */
                            TextInput::make('private_request_max_pending')
                                ->label('أقصى طلبات معلّقة لطالب واحد عند مدرّس واحد')
                                ->helperText('الطلبُ لا يحجز مقعداً ولا يُحرّك رصيداً — وهذا ما يجعله رخيصاً بما يكفي لإغراق جدولٍ كامل.')
                                ->integer()->minValue(1)->maxValue(50)->required(),
                            TextInput::make('min_lead_minutes')
                                ->label('أقلّ مهلة قبل موعد الحصة المطلوبة (دقائق)')
                                ->helperText('لا يُطلَب موعدٌ خاصّ ولا يُقترَح تأجيلٌ إلى وقتٍ أقربَ من هذا، ولا تعرضه صفحة الكورس.')
                                ->integer()->minValue(0)->maxValue(10080)->required(),
                        ]),

                    Section::make('فترات التجميد')
                        ->description('حدودُ ما يُجمِّدُه المدرّس. تُطبَّقُ على كلِّ فترةٍ جديدة، ولا تمسُّ الفتراتِ القائمة.')
                        ->columns(2)
                        ->schema([
                            TextInput::make('freeze_max_days')
                                ->label('أقصى مدة لفترة تجميد واحدة (أيام)')
                                ->helperText('تُعدّ الأيامُ شاملةً يومَ البداية ويومَ النهاية.')
                                ->integer()->minValue(1)->maxValue(365)->required(),
                            TextInput::make('freeze_max_per_month')
                                ->label('أقصى عدد فترات تبدأ في الشهر نفسه')
                                ->helperText('لكلِّ نطاقٍ على حدة: تجميدُ كلِّ الطلاب، أو تجميدُ طالبٍ بعينه.')
                                ->integer()->minValue(1)->maxValue(31)->required(),
                        ]),

                    Section::make('التقارير والتسجيل')
                        ->description('متى يصل تقريرُ الحصّة إلى وليّ الأمر، ومتى تسمع المنصّةُ أنّ التسجيل يفشل.')
                        ->columns(2)
                        ->schema([
                            TextInput::make('report_delay_minutes')
                                ->label('تأخير تقرير الحصّة (دقائق)')
                                ->helperText('يُحسَب من إغلاق الغرفة، ويُمهِل المدرّسَ لتصحيح علامةِ حضورٍ قبل أن يقرأها وليُّ الأمر.')
                                ->integer()->minValue(0)->maxValue(1440)->required(),
                            /*
                            | ⚠️ **إشارةٌ للمنصّةِ لا للمدرّس، وهذا سببُ وجودِها.**
                            | أربعونَ إشعاراً لأربعينَ مدرّساً لا تُري أحدَهم أنّ
                            | السببَ واحد؛ كلٌّ يقرؤها سوءَ حظِّه، ويبقى عطلُ
                            | المزوّدِ خلفَها لمن يجمعُ الأرقامَ صدفة. هذا هو الرقمُ
                            | الذي يقول: كُفَّ عن النظرِ في الحصصِ وانظرْ في المزوّد.
                            */
                            TextInput::make('recording_failure_alert_threshold')
                                ->label('عدد التسجيلات الفاشلة قبل تنبيه المنصّة')
                                ->helperText('تنبيهٌ واحدٌ للمنصّة بدل أربعين إشعاراً متفرّقاً يقرأ كلٌّ منها سوءَ حظٍّ فرديّ.')
                                ->integer()->minValue(1)->maxValue(100)->required(),
                            TextInput::make('recording_failure_alert_window_hours')
                                ->label('نافذة عدّ الفشل (ساعات)')
                                ->integer()->minValue(1)->maxValue(168)->required(),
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

        foreach (self::fields() as $field => $spec) {
            $value = match ($spec['cast']) {
                'int' => (int) $data[$field],
                // ⚠️ `trim`، فقيمةٌ بفراغٍ في طرفِها لا تُرى في الحقلِ وتُبطِلُ
                // `new DateTimeZone()` عندَ أوّلِ عدٍّ لليوم.
                'string' => trim((string) $data[$field]),
                'float' => (float) $data[$field],
            };

            PlatformSettings::set($spec['key'], $value, $userId);
        }

        Notification::make()->success()->title('حُفظت إعدادات الحصص')->send();
    }
}
