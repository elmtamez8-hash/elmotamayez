<?php

namespace App\Providers\Filament;

use App\Filament\Auth\PanelLogin;
use App\Filament\NavigationGroups;
use App\Filament\Widgets\DecisionQueueWidget;
use App\Modules\Analytics\Filament\Widgets\EnrollmentStatsWidget;
use App\Modules\Analytics\Filament\Widgets\ExamStatsWidget;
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
use App\Modules\Identity\Http\Middleware\TouchPanelSession;
use App\Modules\Identity\Support\ConfirmedAppAuthentication;
use App\Modules\Identity\Support\TwoFactorCodes;
use App\Modules\Tenancy\Support\PlatformSettings;
use App\Shared\Middleware\EnsureCurrentWorkspace;
use App\Shared\Middleware\EnsureFilamentAccess;
use App\Shared\Support\UserClock;
use Closure;
use Filament\Actions\Contracts\HasActions;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Navigation\NavigationItem;
use Filament\Pages\Dashboard;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Facades\FilamentTimezone;
use Filament\Tables\Columns\IconColumn;
use Filament\View\PanelsRenderHook;
use Filament\Widgets\AccountWidget;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\HtmlString;
use Illuminate\View\Middleware\ShareErrorsFromSession;
use Livewire\Component;

use function Livewire\on;

class AdminPanelProvider extends PanelProvider
{
    /*
    | ⚠️ «لا» ليست خطأً، والافتراضُ كان يقولُ إنّها كذلك.
    |
    | `IconColumn::boolean()` يرسمُ ✗ **حمراءَ** للقيمةِ الكاذبة، وأكثرُ أعمدةِ
    | هذه اللوحةِ منطقيّةٌ لا تشخيصيّة: «مدير منصّة: لا» هي حالُ كلِّ حسابٍ تقريباً،
    | و«موثَّق: لا» مدرّسٌ لم تُراجَعْ أوراقُه بعد، و«مفعَّل: لا» صفٌّ أُوقفَ عن قصد.
    | فكانت شاشةُ الحساباتِ صفّاً بعدَ صفٍّ من علاماتِ الخطرِ الحمراءِ على وضعٍ
    | سليمٍ تماماً — وهو الوجهُ المقلوبُ للعيبِ الذي يسجّلُه `CLAUDE.md` تحتَ
    | «الأخضرُ للشرطِ الخطأ».
    |
    | الرماديُّ هو المعنى الصحيح: «هذه الخانةُ ليست مُعلَّمة». وعمودٌ يريدُ الحمرةَ
    | حقّاً يكتبُ `->falseColor('danger')` عندَه فيغلبُ هذا الافتراض.
    */
    public function boot(): void
    {
        IconColumn::configureUsing(
            fn (IconColumn $column): IconColumn => $column->falseColor('gray'),
        );

        // Stored in UTC, shown and typed on the reader's own clock. Converted here
        // and never in the models: a job or a comparison must read one instant.
        FilamentTimezone::set(fn (): string => UserClock::zoneFor(auth()->user()));

        // The menu's waiting counts are drawn by another component, so a decided
        // row left its number standing until the next page. Every finished button
        // asks the menu to count again; an opened dialog does not.
        on('call', fn (Component $component, string $method): Closure => function () use ($component, $method): void {
            if ($component instanceof HasActions
                && in_array($method, ['callMountedAction', 'mountAction'], true)
                && blank($component->mountedActions ?? [])) {
                $component->dispatch('refresh-sidebar');
            }
        });
    }

    public function panel(Panel $panel): Panel
    {
        return $panel
            ->default()
            ->id('admin')
            ->path('admin')
            ->login(PanelLogin::class)
            // One enrolment, both surfaces: this reads the same
            // user_security_settings row the API writes, so a teacher who set up
            // their authenticator app in the product signs in with it here too.
            ->multiFactorAuthentication([
                // The API's window (`TwoFactorCodes::WINDOW`), so one code means
                // the same thing at both doors — security scan 2026-10-10, F5.
                ConfirmedAppAuthentication::make()->recoverable()->codeWindow(TwoFactorCodes::WINDOW),
            ])
            /*
            | The product is «المتميز», and the panel said «EduPlatform» — the
            | Laravel skeleton's `APP_NAME`, which nobody had ever set. The
            | frontend has carried the real name since 002 through
            | NEXT_PUBLIC_PLATFORM_NAME; the backend was simply never told, so
            | the login page, every notification mail and the browser tab all
            | quoted a placeholder. `.env` now carries it, and this makes the
            | panel independent of whether a deployment remembers to.
            */
            /*
            | ⚠️ A CLOSURE, AND THE CLOSURE IS THE WHOLE OF IT. `panel()` runs
            | during application BOOT — for every artisan command, including
            | `migrate` on a database that has no `platform_settings` table yet —
            | so a settings read evaluated here would throw in the middle of a
            | deploy. Filament resolves the closure per request instead.
            |
            | And it reads the same row the public site does: two spellings of the
            | product's name is a panel headed one thing above a site called
            | another.
            */
            ->brandName(fn (): string => (string) PlatformSettings::get('platform.name'))
            /*
            | ⚠️ THE SAME ONE-ASSET TECHNIQUE THE PUBLIC SITE USES, not a second
            | export. `wordmark-mask.png` is a silhouette: the MASK carries the
            | shape and `background-color` carries the brand, so one file serves
            | light and dark. Shipping a coloured PNG here instead would be a
            | second file to re-export the day the maroon changes, and the two
            | would disagree for exactly as long as nobody noticed.
            |
            | Inline rather than a compiled theme, because a Filament theme means
            | a Vite build step in the backend for eleven lines of CSS.
            */
            /*
            | ⚠️ A CLOSURE, AND IT USED TO READ `config('app.name')` — A SECOND
            | SPELLING OF THE PRODUCT'S NAME. It matched by coincidence, because
            | `APP_NAME` happened to hold the same string; the moment an operator
            | renamed the platform from `/admin/platform-settings` the panel's own
            | logo would have kept announcing the old name to a screen reader,
            | with nothing on any screen to see. Found by MEASUREMENT: the row was
            | changed and this label did not move.
            |
            | `HtmlString` is built INSIDE the closure for the `brandName` reason —
            | eager construction reads the settings table at application boot,
            | which happens for every artisan command including `migrate`.
            */
            ->brandLogo(fn (): HtmlString => new HtmlString(
                '<span class="mt-wordmark" role="img" aria-label="'
                .e((string) PlatformSettings::get('platform.name'))
                .'"></span>'
            ))
            ->brandLogoHeight('2.75rem')
            /*
            | ⚠️ أيقونةُ التبويب. بدونها يطلبُ المتصفّحُ `/favicon.ico` افتراضيّاً،
            | وذلك المسارُ يذهبُ إلى Next.js التي لا تملكُ ملفّاً بذلك الاسم ⇒ ٤٠٤
            | في كلِّ فتحةٍ للوحة. و`public/favicon.ico` عندنا **صفرُ بايت**، فحتّى
            | توجيهُه إلى الواجهةِ الخلفيّةِ كان سيُرجِعُ ملفّاً فارغاً — إجابةٌ
            | تبدو إجابةً ولا تحملُ شيئاً.
            |
            | و`/icon.svg` هو مصدرُ الحقيقةِ الوحيدُ لعلامةِ المنتَج: تخدمُه Next
            | من `src/app/icon.svg` وتُعلِنُه صفحاتُها العامّةُ بالفعل. نسخةٌ ثانيةٌ
            | في `backend/public` هي صورةٌ تتباعدُ عن الأولى عندَ أوّلِ تعديل.
            */
            ->favicon('/icon.svg')
            ->renderHook(
                PanelsRenderHook::HEAD_END,
                fn (): HtmlString => new HtmlString(
                    '<style>'
                    .'.mt-wordmark{display:block;height:2.75rem;aspect-ratio:941/789;'
                    // ⚠️ A LITERAL, NOT `var(--primary-600)`. Filament defines its
                    // palette in `oklch()`, so the `rgb(var(--…))` form every
                    // Tailwind habit reaches for produces an INVALID colour and
                    // paints the mark transparent — a logo that is present, sized
                    // and invisible, which is the hardest kind to notice. And the
                    // maroon is the product's, not the panel's: the wordmark is
                    // the same mark the public site paints.
                    .'background-color:#8a1538;'
                    ."mask-image:url('".asset('brand/wordmark-mask.png')."');"
                    .'mask-size:contain;mask-repeat:no-repeat;mask-position:center;}'
                    // Warm white in the dark, the same swap globals.css makes.
                    .'.dark .mt-wordmark{background-color:#f5efe9;}'
                    .'</style>'
                ),
            )
            /*
            | ⚠️ THE BRAND'S MAROON, AND IT USED TO BE `Color::Indigo` — the
            | Laravel skeleton's default, beside a maroon wordmark. Two palettes
            | in one frame is the tell of a screen nobody looked at: the login
            | page would have shown the product's logo above a button from a
            | different product. `#8a1538` is `--color-primary` in the frontend's
            | `@theme`, which is where the decision lives.
            */
            ->colors([
                /*
                | ⚠️ ELEVEN SHADES, NOT `Color::hex('#8a1538')` — AND THE
                | DIFFERENCE IS A PINK BUTTON. Filament anchors a generated ramp
                | at shade 500 and builds lightness around it, so handing it a
                | DARK maroon (L≈0.43 in oklch) makes 500 the mid-tone and 600 —
                | the shade every primary button uses — comes out at L≈0.60: a
                | salmon pink under a maroon logo, on the login page.
                |
                | The ramp below is the brand mixed toward white above 600 and
                | toward black below it, so `600` IS `#8a1538` and the button is
                | the colour the product actually uses. `50` lands within a shade
                | of `--color-primary-soft` in the frontend's `@theme`, which is
                | where these decisions live.
                */
                'primary' => [
                    50 => '#f8f1f3',
                    100 => '#f1e3e7',
                    200 => '#e2c5cd',
                    300 => '#d0a1af',
                    400 => '#b3677e',
                    500 => '#9c3856',
                    600 => '#8a1538',
                    700 => '#751230',
                    800 => '#610f27',
                    900 => '#4c0c1f',
                    950 => '#300714',
                ],
            ])
            /*
            | ⚠️ ترتيبُ المجموعاتِ يُعلَنُ هنا مرّةً واحدة، والأسماءُ **حرفٌ بحرف**
            | كما هي في خاصّيّةِ `$navigationGroup` في كلِّ مورِد — بما فيها
            | التشكيل. اختلافُ محرفٍ واحدٍ لا يُخطئُ: Filament يُنشئُ مجموعةً
            | ثانيةً بنفسِ الاسمِ تقريباً ويضعُ فيها المورِدَ وحدَه، بلا أيِّ خطأ.
            |
            | وكانت القائمةُ قبلَ هذا سبعةَ عشرَ بنداً مسطَّحاً بلا أيقونةٍ واحدة.
            */
            /*
            | ⚠️ الطريقُ إلى الموقعِ العامّ، ولم يكن له طريقٌ من هنا. كلُّ رابطٍ في
            | هذه اللوحةِ يقودُ إلى داخلِها والشعارُ في أعلاها يعودُ إلى `/admin`،
            | فالصفحةُ الرئيسيّةُ للمنصّةِ لم تكن تُبلَغ إلا بتحريرِ شريطِ العنوان.
            |
            | ⚠️ وهي `cms.site_url` لا `url('/')`. الواجهةُ الأماميّةُ تطبيقُ Next
            | على أصلٍ آخرَ في الإنتاج، و`APP_URL` هي الواجهةُ الخلفيّة — فمسارٌ
            | نسبيٌّ هنا يشيرُ إلى Laravel نفسِها ويردُّ 404. القاعدةُ مكتوبةٌ في
            | `config/cms.php` بنصِّها للسببِ نفسِه، ومتغيّرٌ ثانٍ لمضيفٍ واحدٍ
            | قيمتانِ تختلفانِ عندَ أوّلِ نقل.
            |
            | و`sort(-1)` تضعُها قبلَ كلِّ مجموعة، لأنّها ليست شاشةً من شاشاتِ
            | اللوحةِ بل مخرجاً منها؛ و`isActiveWhen` تُرجِعُ `false` دائماً حتى لا
            | تُضيءَ كأنّها الصفحةُ المعروضة.
            */
            ->navigationItems([
                NavigationItem::make('الصفحة الرئيسية')
                    ->url((string) config('cms.site_url'), shouldOpenInNewTab: false)
                    ->icon('heroicon-o-globe-alt')
                    ->isActiveWhen(fn (): bool => false)
                    ->sort(-1),
            ])
            /*
            | ⚠️ والأسماءُ الآنَ ثوابتُ في {@see NavigationGroups} لا نصوصٌ تُنسَخ —
            | كلُّ موردٍ يُسمّي مجموعتَه من هناك، و`AdminNavigationTest` يُسقِطُ
            | البناءَ إن ظهرَ في القائمةِ اسمٌ لم يُعلَنْ هنا.
            */
            ->navigationGroups(NavigationGroups::ordered())
            ->discoverResources(in: app_path('Filament/Resources'), for: 'App\Filament\Resources')
            // Modules keep their own admin screens next to the code they administer.
            // Add a line per module; generalise to a scan when there are enough of
            // them to make the list a chore.
            ->discoverResources(
                in: app_path('Modules/Marketplace/Filament/Resources'),
                for: 'App\Modules\Marketplace\Filament\Resources',
            )
            ->discoverResources(
                in: app_path('Modules/Payments/Filament/Resources'),
                for: 'App\Modules\Payments\Filament\Resources',
            )
            ->discoverResources(
                in: app_path('Modules/Tenancy/Filament/Resources'),
                for: 'App\Modules\Tenancy\Filament\Resources',
            )
            ->discoverResources(
                in: app_path('Modules/Gamification/Filament/Resources'),
                for: 'App\Modules\Gamification\Filament\Resources',
            )
            // Spec 041 — «مدارس مقترحة» (US3), and the school catalogue (US5).
            ->discoverResources(
                in: app_path('Modules/Schools/Filament/Resources'),
                for: 'App\Modules\Schools\Filament\Resources',
            )
            /*
            | ⚠️ SIX ROUTES AND FIVE PERMISSIONS SINCE JULY, AND NO SCREEN. The
            | blog had an API and nothing that reached it — `cms.publish` guarded a
            | button nobody could press — which is the shape this file already
            | names twice below. Spec 011 gives it a public reader, so the day it
            | ships is the day the absence stops being invisible.
            */
            ->discoverResources(
                in: app_path('Modules/CMS/Filament/Resources'),
                for: 'App\Modules\CMS\Filament\Resources',
            )
            /*
            | ⚠️ سبعةُ نماذجَ في وحدةِ الامتثالِ ولم تكنْ لها شاشةٌ واحدة، وصلاحيتان
            | (`compliance.requests.execute` و`compliance.registry.manage`) تحرسان
            | لا شيء. صلاحيةٌ لا يقرؤها ملفٌّ واحدٌ تمرُّ في كلِّ اختبارٍ لها وهي
            | تحرسُ العدم — وهذا المستودعُ سجَّلَ العيبَ نفسَه في `taxonomy.manage`.
            |
            | ⚠️ **والثانيةُ ما زالت كذلك** (قِيسَ ٢٠٢٦-٠٩-٢٧): الموارِدُ هنا تقرأُ
            | `compliance.requests.execute` و`holds` و`offboarding` و`breaches`،
            | ولا شاشةَ لسجلِّ فئاتِ البيانات (`data_categories`) — فـ
            | `compliance.registry.manage` لا يقرؤها ملفٌّ في الشجرة، وسجلُّ
            | الفئاتِ يُكتَبُ من الشيفرةِ والبذورِ وحدَها. شاشتُه عملٌ لم يُبنَ بعد،
            | لا سطرٌ ناقصٌ هنا.
            */
            ->discoverResources(
                in: app_path('Modules/Compliance/Filament/Resources'),
                for: 'App\Modules\Compliance\Filament\Resources',
            )
            /*
            | ⚠️ ANALYTICS HAS NO `Pages/` DIRECTORY, AND THAT IS THE DESIGN. The
            | comment that stood here promised a `PlatformAnalytics` screen and
            | warned that removing the line would leave
            | `analytics.cross_teacher.view` guarding nothing — about a page
            | deleted on 2026-09-04 when its widgets moved onto the main
            | dashboard. `discoverPages()` on a missing directory is a silent
            | no-op, so the call survived along with two `use` statements
            | importing the deleted class: three references to a screen that does
            | not exist, and a stated guard that was not where it said.
            |
            | The permission IS enforced — by `PlatformWideWidget::canView()`, on
            | each of the twelve widgets, which `Page::filterVisibleWidgets()`
            | consults before rendering.
            */
            ->discoverPages(
                in: app_path('Modules/Tenancy/Filament/Pages'),
                for: 'App\Modules\Tenancy\Filament\Pages',
            )
            // ⚠️ A PAGE IN A DIRECTORY NOBODY DISCOVERS IS A SCREEN THAT DOES NOT
            // EXIST — no route, no navigation entry, and no error anywhere. Its
            // permission then guards nothing while passing every test written
            // about it, which is `taxonomy.manage` reached from a new direction.
            ->discoverPages(
                in: app_path('Modules/Payments/Filament/Pages'),
                for: 'App\Modules\Payments\Filament\Pages',
            )
            // ⚠️ بلا هذا السطرِ صفحةُ إنشاءِ الحسابِ ملفٌّ لا شاشة — والتحذيرُ
            // نفسُه مكتوبٌ فوقَ السطرِ السابقِ لأنّه وقعَ من قبل.
            ->discoverPages(
                in: app_path('Modules/Identity/Filament/Pages'),
                for: 'App\Modules\Identity\Filament\Pages',
            )
            // ⚠️ والثالثةُ بالسببِ نفسِه المكتوبِ فوقَها مرّتَين (٠٣٤): شاشةُ
            // إسنادِ الطالبِ إلى مجموعةٍ وشاشةُ الدَّورِ تسكنانِ هذا المجلَّد،
            // و`discoverPages()` على مجلَّدٍ غيرِ مذكورٍ لا يُنتِجُ خطأً ولا
            // مساراً — فتمرُّ `cohorts.assign` في كلِّ اختبارٍ لها وهي تحرسُ
            // العدم.
            ->discoverPages(
                in: app_path('Modules/Learning/Filament/Pages'),
                for: 'App\Modules\Learning\Filament\Pages',
            )
            // ⚠️ والرابعةُ بالسببِ عينِه المكتوبِ فوقَها ثلاثَ مرّات (٠٠٦ · T097):
            // شاشةُ اعتمادِ أسعارِ المدرّسينَ تسكنُ هذا المجلَّد، ومجلَّدٌ لا
            // يُذكَرُ هنا لا يُنتِجُ خطأً ولا مساراً — فتمرُّ
            // `settlement.rate.approve` في كلِّ اختبارٍ لها وهي تحرسُ العدم،
            // ويبقى المدرّسُ يطلبُ سعرَه ولا أحدَ يستطيعُ أن يُقرِّر.
            ->discoverPages(
                in: app_path('Modules/Settlement/Filament/Pages'),
                for: 'App\Modules\Settlement\Filament\Pages',
            )
            // ⚠️ والخامسةُ بالسببِ عينِه: «فيديوهات تنتظر المراجعة» تسكنُ هذا
            // المجلَّد، وبلا السطرِ تمرُّ `marketplace.promo.review` في كلِّ
            // اختبارٍ لها ولا يصلُ مسؤولُ الامتثالِ فيديو واحداً.
            ->discoverPages(
                in: app_path('Modules/LiveSessions/Filament/Pages'),
                for: 'App\Modules\LiveSessions\Filament\Pages',
            )
            ->discoverPages(
                in: app_path('Modules/Courses/Filament/Pages'),
                for: 'App\Modules\Courses\Filament\Pages',
            )
            /*
            | ⚠️ لا `discoverPages()`/`discoverWidgets()` على `app/Filament/Pages`
            | ولا `app/Filament/Widgets`: الأوّلُ غيرُ موجود، والاكتشافُ على مجلَّدٍ
            | غائبٍ لا يُنتِجُ خطأً — سطرانِ يَعِدانِ بشاشاتٍ لا وجودَ لها. حُذِفا
            | ٢٠٢٦-٠٩-٢٧. والثاني يحملُ ويدجتَ «ينتظر قرارك» وحدَه، مُسجَّلاً باسمِه
            | في `->widgets([])` أدناه كبقيّةِ الويدجتات.
            */
            ->pages([
                Dashboard::class,
            ])
            /*
            | ⚠️ **القائمةُ مُرشَّحةٌ بـ`canView()` قبلَ التصيير**، وهذا ما يجعلُ
            | ويدجتَ إيراداتٍ آمناً على لوحةٍ يصلُها كلُّ مدرّس:
            | `Page::filterVisibleWidgets()` سطرٌ واحدٌ ينادي `canView()` على كلِّ
            | صنف. فالبابُ على الويدجتِ هو الحارسُ، لا مكانُ تسجيلِه.
            |
            | عشرةُ ويدجتاتِ المنصّةِ تحملُ
            | {@see \App\Modules\Analytics\Filament\Widgets\Concerns\PlatformWideWidget}
            | فيراها حاملُ `analytics.cross_teacher.view` وحدَه — والاثنانِ الأخيرانِ
            | (`EnrollmentStatsWidget` و`ExamStatsWidget`) كذلك منذ ٢٠٢٦-٠٩-٢٧.
            | كانا بلا بابٍ «لأنّهما أرقامُ مساحةِ القارئِ، ما يبقى للمدرّس» — ولا
            | مدرّسَ يدخلُ هذه اللوحةَ منذ ضُيِّقَ بابُها على المنصّة، فصارا رقمَينِ
            | عن مساحةِ موظّفٍ ماليٍّ مصادفةً على لوحةِ المنصّة.
            |
            | ⚠️ والترتيبُ من `$sort` على كلِّ صنفٍ لا من ترتيبِ هذه القائمة:
            | Filament يفرزُ بالسِمةِ لا بالمصفوفة، فقائمةٌ مرتَّبةٌ بصريّاً هنا
            | تُصيَّرُ بترتيبٍ آخرَ ويظنُّ القارئُ أنّ شيئاً تعطّل.
            */
            ->widgets([
                // أوّلاً بـ`$sort = -10`، وبابُه طوابيرُه لا صلاحيّةُ التحليلات.
                DecisionQueueWidget::class,
                AccountWidget::class,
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
                EnrollmentStatsWidget::class,
                ExamStatsWidget::class,
            ])
            ->middleware([
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                AuthenticateSession::class,
                ShareErrorsFromSession::class,
                PreventRequestForgery::class,
                SubstituteBindings::class,
                DisableBladeIconComponents::class,
                DispatchServingFilamentEvent::class,
            ])
            ->authMiddleware([
                Authenticate::class,
                // Must run after Authenticate (needs the user) and before any
                // role check: spatie is in team mode, so permission lookups are
                // meaningless until the team id matches the current workspace.
                EnsureCurrentWorkspace::class,
                EnsureFilamentAccess::class,
            ])
            // Persistent, so Livewire's update requests keep the device row alive
            // too — see the middleware for why page loads alone would not.
            ->authMiddleware([
                TouchPanelSession::class,
            ], isPersistent: true);
    }
}
