<?php

declare(strict_types=1);

namespace App\Modules\Schools\Filament\Resources\SchoolResource\RelationManagers;

use App\Modules\Schools\Filament\SchoolLinkScreen;
use App\Modules\Schools\Models\School;
use App\Modules\Schools\Models\SchoolLink;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Schema;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * A school's links — one table, edited in the row (spec 041 · FR-014ب).
 *
 * ⚠️ EVERY WRITE IS `SaveSchoolLink`: the inline columns through
 * {@see SchoolLinkScreen::columns()}, and create and edit through `->using()`.
 * `->using()` replaces Filament's whole default process — including the
 * `$relationship->save()` that would set `school_id` — so the school is passed
 * from the owner record, never read from the form.
 *
 * The door is the policy: `canViewForRecord()` asks `viewAny` on
 * `SchoolLinkPolicy` before the component even mounts.
 */
class LinksRelationManager extends RelationManager
{
    protected static string $relationship = 'links';

    protected static ?string $title = 'اللينكات';

    protected static ?string $modelLabel = 'لينك';

    protected static ?string $pluralModelLabel = 'اللينكات';

    public function form(Schema $schema): Schema
    {
        return $schema->components(SchoolLinkScreen::form($this->school()));
    }

    public function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => SchoolLinkScreen::withOpenReports($query))
            ->defaultSort('sort_order')
            ->columns(SchoolLinkScreen::columns(withPlace: true))
            ->headerActions([
                CreateAction::make()->label('لينك جديد')
                    ->using(fn (array $data, Action $action): SchoolLink => SchoolLinkScreen::save($action, $data, null, $this->school())),
            ])
            ->recordActions([
                SchoolLinkScreen::resolveAction(),
                EditAction::make()
                    ->using(fn (array $data, SchoolLink $record, Action $action): SchoolLink => SchoolLinkScreen::save($action, $data, $record, null)),
                DeleteAction::make(),
            ])
            ->emptyStateHeading('لا لينكات لهذه المدرسة بعد');
    }

    private function school(): School
    {
        /** @var School $school */
        $school = $this->getOwnerRecord();

        return $school;
    }
}
