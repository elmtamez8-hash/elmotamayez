<?php

declare(strict_types=1);

namespace App\Modules\Schools\Filament\Resources;

use App\Filament\Concerns\AuthorizesPagesWithCanMethods;
use App\Filament\NavigationGroups;
use App\Modules\Marketplace\Models\GradeLevel;
use App\Modules\Schools\Filament\Resources\SchoolResource\Pages;
use App\Modules\Schools\Filament\Resources\SchoolResource\RelationManagers\BooksRelationManager;
use App\Modules\Schools\Filament\Resources\SchoolResource\RelationManagers\LinksRelationManager;
use App\Modules\Schools\Models\School;
use App\Modules\Schools\Policies\SchoolPolicy;
use App\Modules\Tenancy\Support\Permissions;
use App\Shared\Support\Countries;
use BackedEnum;
use Filament\Actions\EditAction;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Pages\PageRegistration;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Auth\Access\Response;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use UnitEnum;

/**
 * «المدارس» — the schools, their stages, links and books (spec 041 · US5,
 * FR-014…FR-016, FR-020 · research A3).
 *
 * ⚠️ THE DOOR IS `schools.manage`, A PLATFORM PERMISSION NO ROLE HOLDS. The panel
 * also admits finance and compliance officers, and in Filament v5 a missing
 * `can*()` or policy method is an ALLOW — so `canViewAny()` is written here, every
 * model is bound to a policy that spells every method out (`SchoolsCataloguePolicy`),
 * and every write goes through an Action that asks again.
 *
 * ⚠️ NO DELETE, NOT EVEN FOR THE SUPER ADMIN. `student_profiles.school_id` names a
 * school with no foreign key; hiding it (`is_active`) is the only retirement.
 * `Gate::before` waves the super admin past {@see SchoolPolicy::delete()}, and a
 * `DeleteAction` is authorised by `getDeleteAuthorizationResponse()` — not by
 * `canDelete()` — so the refusal is written on THOSE two methods, the edit page has
 * no header actions, and the table has no delete or bulk action at all.
 *
 * The stages are the form's checkbox list: `School::stages()` goes through the
 * `SchoolStage` pivot class, whose own events flush the signup cache on every
 * attach and detach; the pages flush once more after create and save (A8).
 */
class SchoolResource extends Resource
{
    use AuthorizesPagesWithCanMethods;

    protected static ?string $model = School::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBuildingOffice2;

    protected static string|UnitEnum|null $navigationGroup = NavigationGroups::STUDENTS_AND_ACCOUNTS;

    protected static ?int $navigationSort = 60;

    public static function getNavigationLabel(): string
    {
        return 'المدارس';
    }

    public static function getModelLabel(): string
    {
        return 'مدرسة';
    }

    public static function getPluralModelLabel(): string
    {
        return 'المدارس';
    }

    public static function canViewAny(): bool
    {
        return Auth::user()?->can(Permissions::SCHOOLS_MANAGE) ?? false;
    }

    public static function getDeleteAuthorizationResponse(Model $record): Response
    {
        return SchoolPolicy::neverDeleted();
    }

    public static function getDeleteAnyAuthorizationResponse(): Response
    {
        return SchoolPolicy::neverDeleted();
    }

    public static function getForceDeleteAuthorizationResponse(Model $record): Response
    {
        return SchoolPolicy::neverDeleted();
    }

    public static function getForceDeleteAnyAuthorizationResponse(): Response
    {
        return SchoolPolicy::neverDeleted();
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('المدرسة')
                ->columns(2)
                ->schema([
                    // Translatable (`name` json): the edit page fills it through
                    // `EditsTranslatableRecord`, or it reads `[object Object]`.
                    TextInput::make('name')->label('الاسم')->required()->minLength(2)->maxLength(120),

                    // Upper case, as `scopeOfferedFor()` and the required-countries
                    // setting compare it.
                    Select::make('country')->label('الدولة')->required()
                        ->options(fn (?School $record): array => Countries::options($record?->country))
                        ->searchable()
                        ->default('QA')
                        ->rule('regex:/^[A-Z]{2}$/'),

                    CheckboxList::make('stages')->label('المراحل')->required()
                        ->relationship('stages', 'name')
                        ->getOptionLabelFromRecordUsing(fn (GradeLevel $record): string => (string) $record->name)
                        ->helperText('تظهر المدرسة في التسجيل لطلّاب هذه المراحل وحدها.')
                        ->columnSpanFull(),

                    Toggle::make('is_active')->label('ظاهرة في القائمة')->default(true)
                        ->helperText('إخفاؤها يُخرجها من قائمة التسجيل، ويُبقي طلّابها المرتبطين بها وكتبَهم.'),

                    TextInput::make('sort_order')->label('الترتيب')
                        ->integer()->minValue(0)->maxValue(65535)->default(0)->required(),

                    // The seed key: shown, never written from here (A8). An
                    // admin-made school has none.
                    TextInput::make('slug')->label('مفتاح البذرة')
                        ->disabled()->dehydrated(false)
                        ->visibleOn('edit'),
                ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('sort_order')
            ->columns([
                TextColumn::make('name')->label('الاسم')
                    ->searchable(query: fn (Builder $query, string $search): Builder => $query
                        ->where('name->'.app()->getLocale(), 'like', '%'.$search.'%'))
                    ->sortable(['name->'.app()->getLocale()]),
                TextColumn::make('country')->label('الدولة')->sortable()
                    ->formatStateUsing(fn (mixed $state): ?string => Countries::name($state)),
                TextColumn::make('stages.name')->label('المراحل')->badge()->color('gray'),
                TextColumn::make('links_count')->label('لينكات')->counts('links'),
                TextColumn::make('books_count')->label('كتب')->counts('books'),
                IconColumn::make('is_active')->label('ظاهرة')->boolean(),
                TextColumn::make('sort_order')->label('الترتيب')->sortable(),
            ])
            ->filters([
                TernaryFilter::make('is_active')->label('ظاهرة'),
            ])
            ->recordActions([
                EditAction::make(),
            ]);
    }

    public static function getRelations(): array
    {
        return [
            LinksRelationManager::class,
            BooksRelationManager::class,
        ];
    }

    /** @return array<string, PageRegistration> */
    public static function getPages(): array
    {
        return [
            'index' => Pages\ListSchools::route('/'),
            'create' => Pages\CreateSchool::route('/create'),
            'edit' => Pages\EditSchool::route('/{record}/edit'),
        ];
    }
}
