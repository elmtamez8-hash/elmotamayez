<?php

declare(strict_types=1);

namespace App\Modules\Analytics\Filament\Widgets;

use App\Models\User;
use App\Modules\Analytics\Filament\Widgets\Concerns\PlatformWideWidget;
use App\Modules\Assessments\Models\Attempt;
use App\Modules\Courses\Models\Course;
use App\Modules\Learning\Models\Enrollment;
use App\Modules\LiveSessions\Models\Attendance;
use App\Modules\Marketplace\Models\Subject;
use App\Modules\Marketplace\Models\TeacherProfile;
use App\Shared\Support\Countries;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Indicator;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget as BaseWidget;
use Illuminate\Contracts\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\Eloquent\Builder;

/**
 * ترتيبُ الطلاب — الأعلى تحصيلاً والأدنى، بمرشِّحاتِ المادّةِ والكورسِ والمدرّسِ
 * والبلد.
 *
 * ⛔ **«التقييم» هنا معرَّفٌ لا مخترَع**: متوسّطُ درجاتِ الاختباراتِ المصحَّحةِ
 * غيرِ التدريبيّة، ورأسُ العمودِ يقولُ ذلك بلفظِه. رقمٌ مركَّبٌ من عدّةِ إشاراتٍ
 * لا يحملُه جدولٌ هو رقمٌ لا يستطيعُ أحدٌ تدقيقَه — ولا الردَّ عليه حينَ يعترضُ
 * وليُّ أمر.
 *
 * ⚠️ **واستعلاماتٌ فرعيّةٌ لا `GROUP BY`.** مُرقِّمُ صفحاتِ Filament ينادي
 * `count()` على الاستعلامِ نفسِه، ومع تجميعٍ يعودُ عددَ صفوفِ المجموعاتِ لا
 * عددَها — فيُعلِنُ الجدولُ عدداً خاطئاً ويُرقِّمُ صفحاتٍ لا وجودَ لها.
 *
 * ⚠️ **و`is_practice = false`**: التدريبُ يُصحَّحُ فوراً ويُعرَضُ شرحُه، فإدخالُه
 * في المتوسّطِ يقيسُ من تمرَّنَ أكثرَ لا من تعلَّمَ أكثر.
 *
 * ⚠️ **و`NULLIF(max_score, 0)`**: لقطةُ الأسئلةِ تُكتَبُ عندَ البدء، وامتحانٌ
 * بلا عناصرَ يتركُ صفراً في المقام — والقسمةُ عليه تُسقِطُ الاستعلامَ على MySQL
 * بدلَ أن تتخطّى صفّاً واحداً.
 *
 * ⚠️ **والبلدُ حقلٌ حرٌّ فارغٌ في أغلبِ الحسابات** (‏١٧ من ١٩ على الإنتاج
 * 2026-09-04)، فله خانةُ «غير محدَّد» ولا يُحذَفُ حاملوه: جدولٌ يُسقِطُ من لم
 * يُسألْ عن بلدِه يعرضُ منصّةً بطالبَين.
 */
class StudentPerformanceWidget extends BaseWidget
{
    use PlatformWideWidget;

    protected static ?int $sort = 6;

    protected static ?string $heading = 'ترتيب الطلاب';

    protected int|string|array $columnSpan = 'full';

    public function table(Table $table): Table
    {
        return $table
            ->query($this->students())
            ->defaultPaginationPageOption(10)
            ->paginationPageOptions([10, 25, 50])
            ->columns([
                TextColumn::make('name')->label('الطالب')->searchable(['first_name', 'last_name']),
                TextColumn::make('country')->label('البلد')->placeholder('غير محدَّد')->toggleable()
                    ->formatStateUsing(fn (mixed $state): ?string => Countries::name($state)),
                TextColumn::make('exam_average')
                    ->label('متوسّط الاختبارات المصحَّحة')
                    ->badge()
                    ->formatStateUsing(fn (mixed $state): string => $state === null ? '—' : number_format((float) $state, 1).'%')
                    ->color(fn (mixed $state): string => match (true) {
                        $state === null => 'gray',
                        (float) $state >= 75 => 'success',
                        (float) $state >= 50 => 'warning',
                        default => 'danger',
                    })
                    ->sortable(),
                TextColumn::make('graded_attempts')->label('أوراق مصحَّحة')->sortable(),
                TextColumn::make('progress')
                    ->label('التقدّم')
                    ->formatStateUsing(fn (mixed $state): string => $state === null ? '—' : number_format((float) $state, 0).'%')
                    ->sortable(),
                TextColumn::make('absences')
                    ->label('الغياب')
                    ->color(fn (mixed $state): string => (int) $state > 0 ? 'danger' : 'gray')
                    ->sortable(),
            ])
            ->filters([
                SelectFilter::make('rank')
                    ->label('الترتيب')
                    ->options(['top' => 'الأعلى تحصيلاً', 'bottom' => 'الأدنى تحصيلاً'])
                    ->default('top')
                    ->selectablePlaceholder(false)
                    /*
                    | ⚠️ الأدنى يشترطُ ورقةً مصحَّحةً واحدةً على الأقلّ. بدونِها
                    | يتصدَّرُ «المتأخّرين» كلُّ من لم يجلسْ لامتحانٍ قطّ — طالبٌ
                    | سجَّلَ أمسِ يُقدَّمُ على من رسبَ فعلاً، وهو عكسُ ما تُبحَثُ
                    | عنه هذه القائمة.
                    */
                    ->query(fn (Builder $query, array $data): Builder => match ($data['value'] ?? 'top') {
                        // ⚠️ NOT `whereNotNull('exam_average')`: a select alias in WHERE runs on
                        // SQLite and is a 1054 on MySQL — this list was a 500 in production.
                        'bottom' => $query->whereExists($this->gradedAttempts()->where('max_score', '>', 0))->orderBy('exam_average'),
                        default => $query->orderByDesc('exam_average'),
                    }),
                SelectFilter::make('subject')
                    ->label('المادّة')
                    ->options(fn (): array => Subject::query()->where('is_active', true)->pluck('name', 'id')->all())
                    ->query(fn (Builder $query, array $data): Builder => $this->enrolledIn($query, 'subject_id', $data['value'] ?? null)),
                /*
                | ⚠️ Searched, never listed: a native select renders every option
                | inline, so these read every course, every teacher with their
                | account and a DISTINCT over users on each render — every sort,
                | page and search included. `withoutWorkspaceScope()` stays in the
                | search, the label and the chip alike: the reader's context falls
                | back to `last_workspace_id`, and a scoped lookup finds one
                | academy's courses and names nobody else's.
                */
                SelectFilter::make('course')
                    ->label('الكورس')
                    ->searchable()
                    ->getSearchResultsUsing(fn (string $search): array => Course::query()->withoutWorkspaceScope()
                        ->where('title', 'like', '%'.$search.'%')
                        ->limit(20)
                        ->pluck('title', 'id')
                        ->all())
                    ->getOptionLabelUsing(fn (mixed $value): ?string => $this->courseTitle($value))
                    ->indicateUsing(fn (array $state): array => $this->chip('الكورس', $this->courseTitle($state['value'] ?? null)))
                    ->query(fn (Builder $query, array $data): Builder => $this->enrolledIn($query, 'id', $data['value'] ?? null)),
                SelectFilter::make('teacher')
                    ->label('المدرّس')
                    ->searchable()
                    ->getSearchResultsUsing(fn (string $search): array => TeacherProfile::query()->withoutWorkspaceScope()
                        ->whereHas('user', function (Builder $user) use ($search): void {
                            foreach (preg_split('/\s+/u', trim($search), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $word) {
                                $user->where(fn (Builder $name): Builder => $name
                                    ->where('first_name', 'like', '%'.$word.'%')
                                    ->orWhere('last_name', 'like', '%'.$word.'%'));
                            }
                        })
                        ->with('user:id,first_name,last_name')
                        ->limit(20)
                        ->get()
                        ->mapWithKeys(fn (TeacherProfile $profile): array => [
                            $profile->getKey() => trim((string) $profile->user?->name),
                        ])
                        ->all())
                    ->getOptionLabelUsing(fn (mixed $value): ?string => $this->teacherName($value))
                    ->indicateUsing(fn (array $state): array => $this->chip('المدرّس', $this->teacherName($state['value'] ?? null)))
                    ->query(fn (Builder $query, array $data): Builder => $this->enrolledIn($query, 'teacher_profile_id', $data['value'] ?? null)),
                // The fixed country list, not a DISTINCT over users: stored codes
                // are the two-letter ones signup and the panel write.
                SelectFilter::make('country')
                    ->label('البلد')
                    ->searchable()
                    ->getSearchResultsUsing(fn (string $search): array => Countries::search($search))
                    ->getOptionLabelUsing(fn (mixed $value): ?string => Countries::name($value))
                    ->indicateUsing(fn (array $state): array => ($name = Countries::name($state['value'] ?? null)) === null
                        ? [] : [Indicator::make('البلد: '.$name)]),
            ]);
    }

    /** @return Builder<Attempt> */
    private function gradedAttempts(): Builder
    {
        return Attempt::query()->withoutWorkspaceScope()
            ->whereColumn('exam_attempts.student_user_id', 'users.id')
            ->where('is_practice', false)
            ->whereNotNull('score');
    }

    /** @return Builder<User> */
    private function students(): Builder
    {
        $graded = $this->gradedAttempts();

        return User::query()
            ->where('platform_role', 'student')
            ->addSelect(['exam_average' => (clone $graded)
                ->selectRaw('AVG(score / NULLIF(max_score, 0) * 100)')->limit(1)])
            ->addSelect(['graded_attempts' => (clone $graded)->selectRaw('COUNT(*)')->limit(1)])
            ->addSelect(['progress' => Enrollment::query()->withoutWorkspaceScope()
                ->whereColumn('enrollments.student_user_id', 'users.id')
                ->selectRaw('AVG(progress_pct)')->limit(1)])
            ->addSelect(['absences' => Attendance::query()->withoutWorkspaceScope()
                ->whereColumn('attendances.student_user_id', 'users.id')
                ->where('status', 'absent')
                ->selectRaw('COUNT(*)')->limit(1)]);
    }

    private function courseTitle(mixed $id): ?string
    {
        if ($id === null || $id === '') {
            return null;
        }

        $title = Course::query()->withoutWorkspaceScope()->whereKey($id)->value('title');

        return is_string($title) ? $title : null;
    }

    private function teacherName(mixed $id): ?string
    {
        if ($id === null || $id === '') {
            return null;
        }

        $profile = TeacherProfile::query()->withoutWorkspaceScope()
            ->with('user:id,first_name,last_name')->find($id);

        return $profile instanceof TeacherProfile ? trim((string) $profile->user?->name) : null;
    }

    /**
     * The active filter's chip. A searched filter has no option list for
     * Filament to read the label from, so without this the chip disappears.
     *
     * @return list<Indicator>
     */
    private function chip(string $filter, ?string $label): array
    {
        return $label === null || $label === '' ? [] : [Indicator::make($filter.': '.$label)];
    }

    /**
     * «مسجَّلٌ في كورسٍ يحملُ هذه القيمة» — بلا ضمِّ صفوفٍ إلى الجدول.
     *
     * ⚠️ `whereExists` لا `join`: الضمُّ يُكرِّرُ الطالبَ مرّةً لكلِّ تسجيلٍ له،
     * فيظهرُ في القائمةِ مرّتَينِ بالرقمِ نفسِه ويُفسِدُ عدَّ الصفحات.
     *
     * @param  Builder<User>  $query
     * @return Builder<User>
     */
    private function enrolledIn(Builder $query, string $column, mixed $value): Builder
    {
        if ($value === null || $value === '') {
            return $query;
        }

        return $query->whereExists(function (QueryBuilder $sub) use ($column, $value): void {
            $sub->from('enrollments')
                ->join('courses', 'courses.id', '=', 'enrollments.course_id')
                ->whereColumn('enrollments.student_user_id', 'users.id')
                ->where('courses.'.$column, $value);
        });
    }
}
