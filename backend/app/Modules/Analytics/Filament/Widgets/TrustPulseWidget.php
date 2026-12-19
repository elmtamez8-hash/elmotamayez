<?php

declare(strict_types=1);

namespace App\Modules\Analytics\Filament\Widgets;

use App\Modules\Analytics\Filament\Widgets\Concerns\PlatformWideWidget;
use App\Modules\Community\Models\ModerationAction;
use App\Modules\LiveSessions\Models\ClassSessionFeedback;
use App\Modules\Marketplace\Models\Complaint;
use App\Modules\Marketplace\Models\Review;
use App\Shared\Support\CountedNoun;
use Filament\Support\Icons\Heroicon;
use Filament\Widgets\StatsOverviewWidget as BaseWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

/**
 * الرضا والمخالفات.
 *
 * ⛔ **العيّنةُ الفارغةُ ليست صفراً، وهذه هي كلُّ المسألة.** «متوسّطُ الرضا =
 * ٠٫٠» عن منصّةٍ لم يُقيَّمْ فيها أحدٌ بعدُ جملةٌ كاذبةٌ تُقرَأُ حكماً على
 * المدرّسين — وهي عائلةُ `concept_stats.wrong_pct` التي تُخزَّنُ `NULL` ولا
 * تُخزَّنُ صفراً لأنّ «لم يُخطئْ أحد» هو ما يجعلُ مدرّساً يحذفُ سؤالاً جيّداً.
 * فالغيابُ **حالةٌ** تُقالُ بلفظِها: «لا تقييمات بعد».
 *
 * ⚠️ **ورضا وليِّ الأمرِ لا مصدرَ له في الشجرةِ كلِّها**، فلا سطرَ هنا يدّعيه.
 * `reviews` طالبٌ عن مدرّس، و`class_session_feedback` طالبٌ عن حصّة،
 * و`periodic_reviews` مدرّسٌ عن طالب. اشتقاقُه من أيٍّ منها اختراعُ رأيٍ لم
 * يقلْه أحد.
 */
class TrustPulseWidget extends BaseWidget
{
    use PlatformWideWidget;

    protected static ?int $sort = 3;

    protected ?string $pollingInterval = null;

    protected ?string $heading = 'الرضا والمخالفات';

    protected int|string|array $columnSpan = 'full';

    /** @return list<Stat> */
    protected function getStats(): array
    {
        // One read per table: the count and the average, or the two statuses,
        // together. An empty sample stays `null`, never «0.00 / 5».
        $reviews = Review::query()->withoutWorkspaceScope()
            ->selectRaw('COUNT(*) as total, AVG(rating) as average')->toBase()->first();
        $reviewCount = (int) ($reviews->total ?? 0);
        $reviewAverage = $reviewCount === 0 ? null : (float) ($reviews->average ?? 0);

        $feedback = ClassSessionFeedback::query()->withoutWorkspaceScope()
            ->selectRaw('COUNT(*) as total, AVG(rating) as average')->toBase()->first();
        $feedbackCount = (int) ($feedback->total ?? 0);
        $feedbackAverage = $feedbackCount === 0 ? null : (float) ($feedback->average ?? 0);

        $complaints = Complaint::query()->withoutWorkspaceScope()
            ->whereIn('status', ['confirmed', 'pending'])
            ->selectRaw(
                "SUM(CASE WHEN status = 'confirmed' THEN 1 ELSE 0 END) as confirmed, "
                ."SUM(CASE WHEN status = 'pending' THEN 1 ELSE 0 END) as pending",
            )
            ->toBase()->first();
        $confirmed = (int) ($complaints->confirmed ?? 0);
        $open = (int) ($complaints->pending ?? 0);

        $moderation = ModerationAction::query()->withoutWorkspaceScope()->count();

        return [
            Stat::make('تقييم المدرّسين', $this->rating($reviewAverage))
                ->description($reviewCount === 0 ? 'لا تقييمات بعد' : 'من '.CountedNoun::of($reviewCount, ['one' => 'تقييم واحد', 'two' => 'تقييمين', 'few' => 'تقييمات', 'many' => 'تقييماً', 'other' => 'تقييم']))
                ->descriptionIcon(Heroicon::OutlinedStar)
                ->color($reviewAverage === null ? 'gray' : ($reviewAverage >= 4 ? 'success' : 'warning')),
            Stat::make('رضا الحصص', $this->rating($feedbackAverage))
                ->description($feedbackCount === 0 ? 'لا انطباعات بعد' : 'من '.CountedNoun::of($feedbackCount, ['one' => 'انطباع واحد', 'two' => 'انطباعين', 'few' => 'انطباعات', 'many' => 'انطباعاً', 'other' => 'انطباع']))
                ->descriptionIcon(Heroicon::OutlinedFaceSmile)
                ->color($feedbackAverage === null ? 'gray' : ($feedbackAverage >= 4 ? 'success' : 'warning')),
            Stat::make('الشكاوى المؤكَّدة', number_format($confirmed))
                ->description(CountedNoun::of($open, ['one' => 'شكوى واحدة تنتظر', 'two' => 'شكويان تنتظران', 'few' => 'شكاوى تنتظر', 'many' => 'شكوى تنتظر', 'other' => 'شكوى تنتظر']).' البتّ')
                ->descriptionIcon(Heroicon::OutlinedFlag)
                ->color($confirmed > 0 ? 'danger' : 'gray'),
            Stat::make('إجراءات الإشراف', number_format($moderation))
                ->description('حذفُ رسالةٍ أو منعُ كتابةٍ أو حظر')
                ->descriptionIcon(Heroicon::OutlinedShieldExclamation)
                ->color($moderation > 0 ? 'warning' : 'gray'),
        ];
    }

    private function rating(?float $average): string
    {
        // ⚠️ شرطةٌ لا صفر: انظرْ رأسَ الصنف.
        return $average === null ? '—' : number_format($average, 2).' / 5';
    }
}
