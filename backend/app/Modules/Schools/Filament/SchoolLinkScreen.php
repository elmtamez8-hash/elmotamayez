<?php

declare(strict_types=1);

namespace App\Modules\Schools\Filament;

use App\Models\User;
use App\Modules\Marketplace\Models\GradeLevel;
use App\Modules\Marketplace\Models\SchoolYear;
use App\Modules\Marketplace\Models\SchoolYearTrack;
use App\Modules\Schools\Actions\ResolveLinkReports;
use App\Modules\Schools\Actions\SaveSchoolLink;
use App\Modules\Schools\Enums\LinkShows;
use App\Modules\Schools\Models\School;
use App\Modules\Schools\Models\SchoolLink;
use App\Modules\Schools\Models\SchoolLinkReport;
use DomainException;
use Filament\Actions\Action;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\Column;
use Filament\Tables\Columns\SelectColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\TextInputColumn;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;

/**
 * The columns, form and buttons a school's links and the general links share
 * (spec 041 · FR-014ب, FR-016, FR-018 · research A3).
 *
 * ⚠️ EVERY EDITABLE COLUMN HAS `->authorize('update')` AND `->updateStateUsing()`.
 * Filament's `updateTableColumnState()` writes `$record->{column} = $state` with
 * no policy at all (`HasColumns.php:124-160`) unless the column says otherwise;
 * here the column is disabled for a reader the policy refuses, and the write is
 * `SaveSchoolLink`, which asks the permission again and validates the WHOLE row.
 *
 * ⚠️ A REFUSAL IS RETURNED AS `['error' => …]`, NEVER THROWN. Only the column's
 * own `validate()` is caught by Filament around an inline write; a
 * `DomainException` out of the Action would be a 500 under the admin's cursor.
 * The shape is the one Filament returns for its own validation failure.
 */
final class SchoolLinkScreen
{
    /** The url rules, said once for the form and the inline columns. */
    public const URL_RULES = ['string', 'max:2048', 'starts_with:https://', 'url:https'];

    /**
     * @return list<Column>
     */
    public static function columns(bool $withPlace): array
    {
        $columns = [];

        if ($withPlace) {
            $columns[] = TextColumn::make('place')->label('لمن')
                ->state(fn (SchoolLink $record): string => self::placeLabel($record));
        } else {
            $columns[] = TextColumn::make('country')->label('الدولة')->sortable();
        }

        return [
            ...$columns,
            self::inline(TextInputColumn::make('title')->label('العنوان')
                ->rules(['nullable', 'string', 'max:'.SaveSchoolLink::MAX_TITLE])),
            self::inline(TextInputColumn::make('original_url')->label('الرابط الأصلي')
                ->rules(['required', ...self::URL_RULES])),
            self::inline(TextInputColumn::make('resolved_url')->label('الرابط النهائي')
                ->rules(['nullable', ...self::URL_RULES])),
            self::inline(SelectColumn::make('shows')->label('يظهر للطالب')
                ->options(self::showsOptions())
                ->selectablePlaceholder(false)
                ->rules(['required'])),
            self::inline(TextInputColumn::make('sort_order')->label('الترتيب')->sortable()
                ->rules(['nullable', 'integer', 'min:0', 'max:65535'])),
            TextColumn::make('open_reports_count')->label('بلاغات مفتوحة')
                ->badge()
                ->color(fn (int|string|null $state): string => (int) $state > 0 ? 'danger' : 'gray'),
        ];
    }

    /**
     * The open «اللينك مش شغال» count, for the column above.
     *
     * @param  Builder<SchoolLink>  $query
     * @return Builder<SchoolLink>
     */
    public static function withOpenReports(Builder $query): Builder
    {
        return $query->withCount([
            'reports as open_reports_count' => fn (Builder $reports) => $reports->where('open_key', SchoolLinkReport::OPEN),
        ]);
    }

    /**
     * The form of one link. `$school` null is a general link: a country, and no
     * stage, year or track.
     *
     * @return list<Component|Field>
     */
    public static function form(?School $school): array
    {
        $place = $school === null
            ? [
                TextInput::make('country')->label('الدولة')
                    ->required()->length(2)->regex('/^[A-Za-z]{2}$/')
                    ->default('QA')
                    ->helperText('رمز الدولة من حرفين. اللينك العامّ يظهر لكل طلّاب هذه الدولة.'),
            ]
            : [
                Select::make('grade_level_id')->label('المرحلة')->required()->live()
                    ->options(fn (): array => self::stageOptions($school))
                    ->afterStateUpdated(function (Set $set): void {
                        $set('school_year_id', null);
                        $set('school_year_track_id', null);
                    }),
                Select::make('school_year_id')->label('الصف (اختياري)')->live()
                    ->helperText('بلا صفّ: اللينك لكل صفوف المرحلة.')
                    ->options(fn (Get $get): array => self::yearOptions($get('grade_level_id')))
                    ->afterStateUpdated(fn (Set $set) => $set('school_year_track_id', null)),
                Select::make('school_year_track_id')->label('المسار (اختياري)')
                    ->options(fn (Get $get): array => self::trackOptions($get('school_year_id')))
                    ->visible(fn (Get $get): bool => self::trackOptions($get('school_year_id')) !== []),
            ];

        return [
            ...$place,
            TextInput::make('title')->label('العنوان (اختياري)')->maxLength(SaveSchoolLink::MAX_TITLE),
            TextInput::make('original_url')->label('الرابط الأصلي')->required()
                ->rules(self::URL_RULES)
                ->helperText('كما أرسله صاحبه، حتى لو مختصراً. يبدأ بـ https://'),
            TextInput::make('resolved_url')->label('الرابط النهائي (اختياري)')
                ->rules(['nullable', ...self::URL_RULES])
                ->helperText('العنوان الذي فُتح عليه الرابط المختصر — نسخة احتياطية.'),
            Select::make('shows')->label('يظهر للطالب')->required()
                ->options(self::showsOptions())
                ->default(LinkShows::Original->value)
                ->selectablePlaceholder(false),
            TextInput::make('sort_order')->label('الترتيب')->integer()->minValue(0)->maxValue(65535)->default(0),
        ];
    }

    /**
     * Run `SaveSchoolLink` for a form, and turn a refusal into a message that
     * keeps the modal open.
     *
     * @param  array<string, mixed>  $data
     */
    public static function save(Action $action, array $data, ?SchoolLink $link, ?School $school): SchoolLink
    {
        /*
        | ⚠️ A FORM SAVE IS THE WHOLE ROW. The track select is hidden while the
        | chosen year has no tracks, and a hidden field is not in `$data` — so
        | without this the Action would merge the link's OLD track back over a
        | new year and refuse with a message about a field nobody can see. The
        | inline path keeps the merge: there, one column really is all that
        | changed.
        */
        $data += ['school_year_id' => null, 'school_year_track_id' => null];

        try {
            return app(SaveSchoolLink::class)->handle(self::actor(), $data, $link, $school);
        } catch (DomainException $e) {
            Notification::make()->danger()->title($e->getMessage())->send();
            $action->halt();

            throw $e; // unreachable: `halt()` throws
        }
    }

    /** «تم الحل» — close the open reports of one link. */
    public static function resolveAction(): Action
    {
        return Action::make('resolveReports')
            ->label('تم الحل')
            ->icon(Heroicon::OutlinedCheckCircle)
            ->color('success')
            ->authorize('update')
            ->visible(fn (SchoolLink $record): bool => (int) ($record->getAttribute('open_reports_count') ?? 0) > 0)
            ->requiresConfirmation()
            ->modalDescription('تُغلَق بلاغات «اللينك مش شغال» المفتوحة على هذا اللينك.')
            ->action(function (SchoolLink $record): void {
                $closed = app(ResolveLinkReports::class)->handle(self::actor(), $record);

                Notification::make()->success()->title('أُغلق '.$closed.' بلاغ')->send();
            });
    }

    /**
     * @template TColumn of TextInputColumn|SelectColumn
     *
     * @param  TColumn  $column
     * @return TColumn
     */
    private static function inline(TextInputColumn|SelectColumn $column): TextInputColumn|SelectColumn
    {
        $field = $column->getName();

        return $column
            ->authorize('update')
            ->updateStateUsing(function (SchoolLink $record, mixed $state) use ($field): ?array {
                try {
                    app(SaveSchoolLink::class)->handle(self::actor(), [$field => $state], $record);
                } catch (DomainException $e) {
                    return ['error' => $e->getMessage()];
                }

                return null;
            });
    }

    private static function actor(): User
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 403);

        return $user;
    }

    /** @return array<string, string> */
    private static function showsOptions(): array
    {
        return [
            LinkShows::Original->value => 'الأصلي',
            LinkShows::Resolved->value => 'النهائي',
        ];
    }

    private static function placeLabel(SchoolLink $link): string
    {
        $names = self::names();
        $parts = [$names['stages'][$link->grade_level_id] ?? '—'];

        if ($link->school_year_id !== null) {
            $parts[] = $names['years'][$link->school_year_id] ?? '—';
        }
        if ($link->school_year_track_id !== null) {
            $parts[] = $names['tracks'][$link->school_year_track_id] ?? '—';
        }

        return implode(' · ', $parts);
    }

    public static function yearName(mixed $id): string
    {
        return is_numeric($id) ? (self::names()['years'][(int) $id] ?? '—') : '—';
    }

    public static function trackName(mixed $id): string
    {
        return is_numeric($id) ? (self::names()['tracks'][(int) $id] ?? '—') : '—';
    }

    /**
     * Every stage, year and track name — once per request, because the place
     * column asks per row.
     *
     * @return array{stages: array<int, string>, years: array<int, string>, tracks: array<int, string>}
     */
    private static function names(): array
    {
        return once(fn (): array => [
            'stages' => GradeLevel::query()->get(['id', 'name'])
                ->mapWithKeys(fn (GradeLevel $row): array => [(int) $row->id => (string) $row->name])->all(),
            'years' => SchoolYear::query()->get(['id', 'name'])
                ->mapWithKeys(fn (SchoolYear $row): array => [(int) $row->id => (string) $row->name])->all(),
            'tracks' => SchoolYearTrack::query()->get(['id', 'name'])
                ->mapWithKeys(fn (SchoolYearTrack $row): array => [(int) $row->id => (string) $row->name])->all(),
        ]);
    }

    /**
     * The school's own stages (translatable names read through the model, never
     * `pluck('name')`, which returns the JSON document).
     *
     * @return array<int, string>
     */
    public static function stageOptions(School $school): array
    {
        return $school->stages()->orderBy('sort_order')->get(['grade_levels.id', 'grade_levels.name'])
            ->mapWithKeys(fn (GradeLevel $row): array => [(int) $row->id => (string) $row->name])
            ->all();
    }

    /** @return array<int, string> */
    public static function yearOptions(mixed $stageId): array
    {
        if (! is_numeric($stageId)) {
            return [];
        }

        return SchoolYear::query()->where('grade_level_id', (int) $stageId)->orderBy('sort_order')
            ->get(['id', 'name'])
            ->mapWithKeys(fn (SchoolYear $row): array => [(int) $row->id => (string) $row->name])
            ->all();
    }

    /** @return array<int, string> */
    public static function trackOptions(mixed $yearId): array
    {
        if (! is_numeric($yearId)) {
            return [];
        }

        return SchoolYearTrack::query()->where('school_year_id', (int) $yearId)->orderBy('sort_order')
            ->get(['id', 'name'])
            ->mapWithKeys(fn (SchoolYearTrack $row): array => [(int) $row->id => (string) $row->name])
            ->all();
    }
}
