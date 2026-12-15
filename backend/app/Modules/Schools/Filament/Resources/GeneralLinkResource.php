<?php

declare(strict_types=1);

namespace App\Modules\Schools\Filament\Resources;

use App\Filament\Concerns\AuthorizesPagesWithCanMethods;
use App\Filament\NavigationGroups;
use App\Modules\Schools\Filament\Resources\GeneralLinkResource\Pages;
use App\Modules\Schools\Filament\SchoolLinkScreen;
use App\Modules\Schools\Models\SchoolLink;
use App\Modules\Tenancy\Support\Permissions;
use BackedEnum;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Resources\Pages\PageRegistration;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use UnitEnum;

/**
 * «لينكات عامّة» — links for every student of a country, whatever their school
 * (spec 041 · FR-016): `school_id IS NULL`.
 *
 * ⚠️ A FULL RESOURCE, SO THE CREATE-PAGE TRAP APPLIES: the default
 * `handleRecordCreation()` is `new SchoolLink($data)` and the default update is
 * `$record->update($data)` — neither asks the permission again or checks the url.
 * Both pages override them to call `SaveSchoolLink`, the same Action as the
 * inline columns here and the school links' relation manager.
 *
 * The same door as the schools: `schools.manage`, written on `canViewAny()`
 * because a missing `can*()` is an ALLOW in Filament v5.
 */
class GeneralLinkResource extends Resource
{
    use AuthorizesPagesWithCanMethods;

    protected static ?string $model = SchoolLink::class;

    protected static ?string $slug = 'general-links';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedGlobeAlt;

    protected static string|UnitEnum|null $navigationGroup = NavigationGroups::STUDENTS_AND_ACCOUNTS;

    protected static ?int $navigationSort = 61;

    public static function getNavigationLabel(): string
    {
        return 'لينكات عامّة';
    }

    public static function getModelLabel(): string
    {
        return 'لينك عامّ';
    }

    public static function getPluralModelLabel(): string
    {
        return 'لينكات عامّة';
    }

    public static function canViewAny(): bool
    {
        return Auth::user()?->can(Permissions::SCHOOLS_MANAGE) ?? false;
    }

    /**
     * The general links only — a school's links live on the school's screen.
     *
     * @return Builder<SchoolLink>
     */
    public static function getEloquentQuery(): Builder
    {
        return SchoolLinkScreen::withOpenReports(SchoolLink::query()->whereNull('school_id'));
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components(SchoolLinkScreen::form(null));
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('sort_order')
            ->columns(SchoolLinkScreen::columns(withPlace: false))
            ->recordActions([
                SchoolLinkScreen::resolveAction(),
                EditAction::make(),
                DeleteAction::make(),
            ])
            ->emptyStateHeading('لا لينكات عامّة بعد');
    }

    /** @return array<string, PageRegistration> */
    public static function getPages(): array
    {
        return [
            'index' => Pages\ListGeneralLinks::route('/'),
            'create' => Pages\CreateGeneralLink::route('/create'),
            'edit' => Pages\EditGeneralLink::route('/{record}/edit'),
        ];
    }
}
