<?php

declare(strict_types=1);

namespace App\Modules\Schools\Filament\Resources;

use App\Filament\Concerns\AuthorizesPagesWithCanMethods;
use App\Filament\Contracts\AwaitsDecision;
use App\Filament\NavigationGroups;
use App\Models\User;
use App\Modules\Marketplace\Models\GradeLevel;
use App\Modules\Schools\Actions\ApproveSchoolSuggestion;
use App\Modules\Schools\Actions\MergeSchoolSuggestion;
use App\Modules\Schools\Actions\RejectSchoolSuggestion;
use App\Modules\Schools\Filament\Resources\SchoolSuggestionResource\Pages;
use App\Modules\Schools\Models\School;
use App\Modules\Schools\Models\SchoolSuggestion;
use App\Modules\Schools\Support\SuggestionGroups;
use App\Modules\Tenancy\Support\Permissions;
use BackedEnum;
use Closure;
use DomainException;
use Filament\Actions\Action;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\PageRegistration;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use UnitEnum;

/**
 * «مدارس مقترحة» — schools students typed because theirs was not listed, one
 * row per group (spec 041 · US3, FR-009…FR-013, research A3/A7).
 *
 * ⚠️ THE DOOR IS `schools.manage`, A PLATFORM PERMISSION NO ROLE HOLDS — the
 * super admin, in practice. The panel also admits finance and compliance
 * officers, and in Filament v5 a missing `can*()` or policy method is an ALLOW:
 * so `canViewAny()` is written here, the badge and the dashboard card ask it
 * (`decisionQueueVisible()`), every button says `->authorize()`, and each
 * Action asks the permission again — the Action is the door every caller
 * shares.
 *
 * ⚠️ A LIST OF GROUPS, NOT OF ROWS. The query is `SuggestionGroups::query()`
 * (MIN/COUNT over `normalized_name, stage_slug, country`), and a button never
 * trusts the row Filament resolves for it: that row is `find($key)` on the
 * grouped query, a group of ONE. The button re-reads the group's pending ids
 * by its key and hands them to the Action, whose claim refuses a group that
 * changed or was already decided.
 *
 * Read-only otherwise: no create, no edit, no delete. A suggestion is the
 * student's own record; the reviewer decides it and nothing more.
 */
class SchoolSuggestionResource extends Resource implements AwaitsDecision
{
    use AuthorizesPagesWithCanMethods;

    protected static ?string $model = SchoolSuggestion::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedLightBulb;

    protected static string|UnitEnum|null $navigationGroup = NavigationGroups::DECISIONS;

    protected static ?int $navigationSort = 70;

    public static function getNavigationLabel(): string
    {
        return 'مدارس مقترحة';
    }

    public static function getModelLabel(): string
    {
        return 'مدرسة مقترحة';
    }

    public static function getPluralModelLabel(): string
    {
        return 'مدارس مقترحة';
    }

    public static function canViewAny(): bool
    {
        return Auth::user()?->can(Permissions::SCHOOLS_MANAGE) ?? false;
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canEdit(Model $record): bool
    {
        return false;
    }

    public static function canDelete(Model $record): bool
    {
        return false;
    }

    public static function canDeleteAny(): bool
    {
        return false;
    }

    /** Groups, the unit a reviewer decides — the same number as the rows. */
    public static function pendingCount(): int
    {
        return SuggestionGroups::pendingGroupCount();
    }

    public static function decisionQueueVisible(): bool
    {
        return static::canViewAny();
    }

    public static function getNavigationBadge(): ?string
    {
        // ⚠️ من لا يصلُ الطابورَ لا يرى عدّادَه.
        if (! static::decisionQueueVisible()) {
            return null;
        }

        $pending = static::pendingCount();

        return $pending > 0 ? (string) $pending : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'warning';
    }

    /**
     * Platform-owned (kind أ): no `BelongsToWorkspace`, so no scope to bypass.
     *
     * @return Builder<SchoolSuggestion>
     */
    public static function getEloquentQuery(): Builder
    {
        return SuggestionGroups::query();
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')->label('الاسم كما كتبه طالب'),
                TextColumn::make('stage_slug')->label('المرحلة')->badge()->color('gray')
                    ->formatStateUsing(fn (?string $state): string => self::stageOptions()[(string) $state] ?? (string) $state),
                TextColumn::make('country')->label('الدولة'),
                TextColumn::make('students_count')->label('عدد الطلاب')->badge()->color('info'),
                // FR-010 «يشوف كل اقتراح مستني بقاله قد إيه».
                TextColumn::make('oldest_at')->label('ينتظر منذ')->since(),
            ])
            /*
            | ⚠️ BY THE ALIAS, AND NO KEY SORT. Filament appends
            | `ORDER BY school_suggestions.id` unless told not to — a column
            | neither grouped nor aggregated, which MySQL's ONLY_FULL_GROUP_BY
            | refuses and SQLite runs. No column is `sortable()` for the same
            | reason: a column sort is qualified with the table name.
            */
            ->defaultKeySort(false)
            ->defaultSort('oldest_at', 'asc')
            ->recordActions([
                self::approveAction(),
                self::mergeAction(),
                self::rejectAction(),
            ])
            ->emptyStateHeading('لا مدارس مقترحة تنتظر');
    }

    private static function approveAction(): Action
    {
        return Action::make('approve')
            ->label('موافقة')
            ->color('success')
            ->icon(Heroicon::OutlinedCheck)
            ->authorize('update')
            ->fillForm(fn (SchoolSuggestion $record): array => [
                'name' => $record->name,
                'stages' => [$record->stage_slug],
            ])
            ->schema([
                TextInput::make('name')->label('اسم المدرسة')->required()->maxLength(120)
                    ->helperText('عدّل الاسم إن احتاج تصحيحاً، كما سيظهر للطلاب في القائمة.'),
                CheckboxList::make('stages')->label('مراحل المدرسة')->required()
                    ->options(fn (): array => self::stageOptions())
                    ->helperText('يجب أن تشمل مرحلة الطلاب الذين اقترحوها.'),
            ])
            ->action(fn (SchoolSuggestion $record, array $data) => self::decide(
                $record,
                fn (User $reviewer, array $ids) => app(ApproveSchoolSuggestion::class)->handle(
                    $reviewer,
                    $ids,
                    (string) $data['name'],
                    array_values(array_map('strval', (array) $data['stages'])),
                ),
                'أُضيفت المدرسة وربُط طلّابها بها',
            ));
    }

    private static function mergeAction(): Action
    {
        return Action::make('merge')
            ->label('دمج')
            ->color('info')
            ->icon(Heroicon::OutlinedArrowsPointingIn)
            ->authorize('update')
            ->schema([
                Select::make('school')->label('المدرسة الموجودة')->required()->searchable()
                    // The Action's own predicate, so the list offers nothing it refuses.
                    // Any stage: a school that lacks the group's stage gains it.
                    ->helperText('لو المدرسة لا تقدّم مرحلة هؤلاء الطلاب، تُضاف المرحلة إليها.')
                    ->options(fn (SchoolSuggestion $record): array => School::query()
                        ->where('is_active', true)
                        ->where('country', strtoupper($record->country))
                        ->orderBy('sort_order')
                        ->orderBy('id')
                        ->get(['id', 'uuid', 'name'])
                        ->mapWithKeys(fn (School $school): array => [$school->uuid => $school->name])
                        ->all()),
            ])
            ->action(fn (SchoolSuggestion $record, array $data) => self::decide(
                $record,
                fn (User $reviewer, array $ids) => app(MergeSchoolSuggestion::class)->handle(
                    $reviewer,
                    $ids,
                    (string) $data['school'],
                ),
                'رُبط الطلّاب بالمدرسة الموجودة',
            ));
    }

    private static function rejectAction(): Action
    {
        return Action::make('reject')
            ->label('رفض')
            ->color('danger')
            ->icon(Heroicon::OutlinedXMark)
            ->authorize('update')
            ->schema([
                // Optional (FR-010) and never sent to the student.
                Textarea::make('reason')->label('سبب الرفض (للسجلّ)')->maxLength(500),
            ])
            ->action(fn (SchoolSuggestion $record, array $data) => self::decide(
                $record,
                fn (User $reviewer, array $ids) => app(RejectSchoolSuggestion::class)->handle(
                    $reviewer,
                    $ids,
                    is_string($data['reason'] ?? null) ? $data['reason'] : null,
                ),
                'رُفض الاقتراح وأُبلغ أصحابه',
            ));
    }

    /**
     * Re-read the group by its key, run the decision, and say how it went.
     *
     * ⚠️ THE CATCH IS HOW THE REVIEWER LEARNS WHY: a duplicate name, a stage
     * list without the group's stage, a group decided by somebody else a
     * second ago — each is a `DomainException` written for a reader, and
     * uncaught it is a stack trace over the panel.
     *
     * @param  Closure(User, list<int>): mixed  $decision
     */
    private static function decide(SchoolSuggestion $record, Closure $decision, string $done): void
    {
        /** @var User $reviewer */
        $reviewer = Auth::user();

        try {
            $decision($reviewer, SuggestionGroups::pendingIdsOf($record));
        } catch (DomainException $e) {
            Notification::make()->danger()->title($e->getMessage())->persistent()->send();

            return;
        }

        Notification::make()->success()->title($done)->send();
    }

    /**
     * Active stages, slug ⇒ name — memoised, because the stage column asks it
     * once per row.
     *
     * @return array<string, string>
     */
    private static function stageOptions(): array
    {
        return once(fn (): array => GradeLevel::query()
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->get(['id', 'slug', 'name'])
            ->mapWithKeys(fn (GradeLevel $stage): array => [$stage->slug => $stage->name])
            ->all());
    }

    /** @return array<string, PageRegistration> */
    public static function getPages(): array
    {
        return [
            'index' => Pages\ListSchoolSuggestions::route('/'),
        ];
    }
}
