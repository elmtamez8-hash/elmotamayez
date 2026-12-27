<?php

declare(strict_types=1);

namespace App\Filament\Support;

use App\Models\User;
use App\Modules\Courses\Actions\TransferCourse;
use App\Modules\Courses\Exceptions\CourseHasLiveWork;
use App\Modules\Courses\Models\Course;
use App\Modules\Tenancy\Support\TeachingMembers;
use App\Shared\Support\UserClock;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\HtmlString;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * «نقل الكورس» in the panel: the site's `/courses/{course}/transfer`, for the
 * super admin. Every rule and refusal is {@see TransferCourse}'s own.
 */
final class TransferCourseAction
{
    public static function make(): Action
    {
        return Action::make('transferCourse')
            ->label('نقل لمدرّس آخر')
            ->icon(Heroicon::OutlinedArrowsRightLeft)
            ->color('gray')
            ->authorize(fn (): bool => Auth::user()?->isSuperAdmin() ?? false)
            // An academy of one teacher has nobody to hand a course to.
            ->visible(fn (Course $record): bool => self::others($record) !== [])
            ->requiresConfirmation()
            ->modalHeading('نقل الكورس لمدرّس آخر')
            ->modalDescription(fn (Course $record): HtmlString => new HtmlString(implode('<br><br>', [
                'مدرّس الكورس الآن: '.e($record->teacherUser()->name ?? '—').'. ينتقل الكورس بكل ما فيه، ولا يعود المدرّس السابق يصل إليه.',
                'الحصص القادمة وطلبات الحصص الخاصة تنتقل معه. أجر الحصص المنقولة بالسعر الأقل بين المدرّسَين، وأجر الحصص التي قُدّمت لا يتغيّر.',
                'إن لم يكن ملفّ المدرّس الجديد معتمداً ومنشوراً، تختفي صفحة الكورس عن الزوّار حتى يُعتمد. الطلاب المسجّلون لا يتأثّرون.',
                'محادثات الطلاب مع المدرّس السابق تبقى عنده.',
            ])))
            ->modalSubmitActionLabel('انقل الكورس')
            ->schema([
                Select::make('teacher')
                    ->label('المدرّس الجديد')
                    ->options(fn (Course $record): array => self::others($record))
                    ->required(),
            ])
            ->action(function (Action $action, Course $record, array $data): void {
                /** @var User $officer */
                $officer = Auth::user();

                try {
                    $course = app(TransferCourse::class)->handle($officer, $record, (string) $data['teacher']);

                    Notification::make()->success()->title('انتقل الكورس إلى '.$course->teacherUser()?->name)->send();
                } catch (CourseHasLiveWork|ValidationException|HttpException $refused) {
                    Notification::make()->danger()->persistent()
                        ->title($refused->getMessage())
                        ->body($refused instanceof CourseHasLiveWork ? self::lessons($refused, $officer) : null)
                        ->send();
                    $action->halt();
                }
            });
    }

    /** @return array<string, string> the academy's teachers but the course's own */
    private static function others(Course $course): array
    {
        $options = array_column(TeachingMembers::options((int) $course->workspace_id), 'name', 'uuid');

        if ($course->teacher_user_id !== null) {
            unset($options[(string) $course->teacher?->uuid]);
        }

        return $options;
    }

    private static function lessons(CourseHasLiveWork $refused, User $reader): string
    {
        $lines = array_map(
            fn (array $lesson): string => e($lesson['title'].' — '.UserClock::format($reader, CarbonImmutable::parse($lesson['starts_at']))),
            $refused->sessions,
        );
        $more = $refused->sessionsCount - count($lines);

        return implode('<br>', $more > 0 ? [...$lines, 'وحصص أخرى: '.$more] : $lines);
    }
}
