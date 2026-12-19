<?php

declare(strict_types=1);

namespace App\Modules\Analytics\Filament\Widgets;

use App\Models\User;
use App\Modules\Analytics\Filament\Widgets\Concerns\PlatformWideWidget;
use App\Modules\Courses\Models\Course;
use App\Modules\Learning\Models\Enrollment;
use App\Modules\LiveSessions\Models\ClassSession;
use App\Modules\Marketplace\Models\TeacherProfile;
use App\Shared\Support\CountedNoun;
use Filament\Support\Icons\Heroicon;
use Filament\Widgets\StatsOverviewWidget as BaseWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

/**
 * الأعداد — الطلابُ والمدرّسونَ والكورساتُ والحصص.
 *
 * ⚠️ كلُّ قراءةٍ هنا تُعلِنُ `withoutWorkspaceScope()`. `WorkspaceContext::id()`
 * يرتدُّ إلى `users.last_workspace_id` **حتّى لمديرِ المنصّة**، فتقريرٌ منطاقٌ
 * يعرضُ أرقامَ مدرّسٍ واحدٍ على أنّها أرقامُ المنصّة — ويمرُّ خضراءَ في تجهيزةٍ
 * بمساحةٍ واحدة. هذا بعينُه ما شُحِنَ في سلسلةِ التدقيقِ وأجابَ «لم يُشترَ شيء»
 * برمزِ ٢٠٠.
 *
 * ⚠️ و«الطلاب» عددُ الحساباتِ بدورِ طالب، لا عددُ من يدرسُ الآن — والثاني
 * مكتوبٌ في صفِّه. `platform_role` فارغٌ في الحساباتِ التي سبقَت العمود، فالوصفُ
 * يقولُ ما يعدُّه الرقمُ بدلَ أن يتركَ القارئَ يفترض.
 */
class PlatformPulseWidget extends BaseWidget
{
    use PlatformWideWidget;

    protected static ?int $sort = 1;

    protected int|string|array $columnSpan = 'full';

    protected ?string $pollingInterval = null;

    protected ?string $heading = 'نبض المنصّة';

    /** @return list<Stat> */
    protected function getStats(): array
    {
        $students = User::query()->where('platform_role', 'student')->count();
        $learning = Enrollment::query()->withoutWorkspaceScope()->where('status', 'active')
            ->distinct()->count('student_user_id');

        /*
        | ⚠️ One conditional aggregate per table, never `SUM(status = ?)` — a
        | boolean is not a number on every engine. `SUM` over no rows is NULL and
        | MySQL answers in strings, so every figure is cast; the builder stays
        | Eloquent so soft deletes and the scope bypass are what they were.
        */
        $profiles = TeacherProfile::query()->withoutWorkspaceScope()
            ->selectRaw('COUNT(*) as total, SUM(CASE WHEN approval_status = ? THEN 1 ELSE 0 END) as part', [TeacherProfile::STATUS_APPROVED])
            ->toBase()->first();
        $teachers = (int) ($profiles->total ?? 0);
        $approved = (int) ($profiles->part ?? 0);

        $catalogue = Course::query()->withoutWorkspaceScope()
            ->selectRaw("COUNT(*) as total, SUM(CASE WHEN status = 'published' THEN 1 ELSE 0 END) as part")
            ->toBase()->first();
        $courses = (int) ($catalogue->total ?? 0);
        $published = (int) ($catalogue->part ?? 0);

        $sessions = ClassSession::query()->withoutWorkspaceScope()
            ->whereIn('status', ['completed', 'scheduled'])
            ->selectRaw(
                "SUM(CASE WHEN status = 'completed' THEN 1 ELSE 0 END) as delivered, "
                ."SUM(CASE WHEN status = 'scheduled' AND starts_at >= ? THEN 1 ELSE 0 END) as upcoming",
                [now()],
            )
            ->toBase()->first();
        $delivered = (int) ($sessions->delivered ?? 0);
        $upcoming = (int) ($sessions->upcoming ?? 0);

        return [
            Stat::make('الطلاب', number_format($students))
                ->description($learning.' منهم يدرسون الآن')
                ->descriptionIcon(Heroicon::OutlinedUserGroup)
                ->color('primary'),
            Stat::make('المدرّسون', number_format($teachers))
                ->description($approved.' معتمَدون')
                ->descriptionIcon(Heroicon::OutlinedAcademicCap)
                ->color('success'),
            Stat::make('الكورسات', number_format($courses))
                ->description($published.' منشورة')
                ->descriptionIcon(Heroicon::OutlinedBookOpen)
                ->color('info'),
            Stat::make('الحصص المُسلَّمة', number_format($delivered))
                ->description(CountedNoun::of($upcoming, [
                    'one' => 'حصّة واحدة قادمة', 'two' => 'حصّتان قادمتان', 'few' => 'حصص قادمة', 'many' => 'حصّة قادمة', 'other' => 'حصّة قادمة',
                ]))
                ->descriptionIcon(Heroicon::OutlinedVideoCamera)
                ->color('warning'),
        ];
    }
}
