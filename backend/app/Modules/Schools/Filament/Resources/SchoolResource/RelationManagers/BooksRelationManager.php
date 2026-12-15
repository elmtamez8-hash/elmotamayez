<?php

declare(strict_types=1);

namespace App\Modules\Schools\Filament\Resources\SchoolResource\RelationManagers;

use App\Models\User;
use App\Modules\Marketplace\Models\SchoolYear;
use App\Modules\Marketplace\Models\Subject;
use App\Modules\Schools\Actions\DeleteSchoolBook;
use App\Modules\Schools\Actions\StoreSchoolBook;
use App\Modules\Schools\Actions\UpdateSchoolBook;
use App\Modules\Schools\Filament\SchoolLinkScreen;
use App\Modules\Schools\Models\School;
use App\Modules\Schools\Models\SchoolBook;
use App\Modules\Schools\Support\SchoolBookFiles;
use Closure;
use DomainException;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Number;

/**
 * A school's PDF books (spec 041 · FR-015, FR-015أ · SC-007 · research A2).
 *
 * ⚠️ FILAMENT WRITES NO FILE HERE. `FileUpload` stores the upload itself inside
 * `getState()` unless told not to, onto a disk of its choosing that nothing
 * cleans; with `storeFiles(false)` the form hands the temporary file to the
 * Action, which checks the bytes and writes a fresh copy on the private disk.
 * The field is `pdf`, not a column.
 *
 * ⚠️ CREATE, EDIT AND DELETE EACH `->using()` AN ACTION, AND THERE IS NO BULK
 * DELETE: a bulk delete is a query, and a query deletes the row and leaves its
 * file for ever (SC-007). And no inline toggle either — an inline column writes
 * with no Action behind it.
 */
class BooksRelationManager extends RelationManager
{
    protected static string $relationship = 'books';

    protected static ?string $title = 'الكتب';

    protected static ?string $modelLabel = 'كتاب';

    protected static ?string $pluralModelLabel = 'الكتب';

    public function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('title')->label('العنوان')->required()->maxLength(160),
            Select::make('school_year_id')->label('الصف')->required()->live()
                ->options(fn (): array => $this->yearOptions())
                ->afterStateUpdated(fn (Set $set) => $set('school_year_track_id', null)),
            Select::make('school_year_track_id')->label('المسار (اختياري)')
                ->options(fn (Get $get): array => SchoolLinkScreen::trackOptions($get('school_year_id')))
                ->visible(fn (Get $get): bool => SchoolLinkScreen::trackOptions($get('school_year_id')) !== []),
            Select::make('subject_id')->label('المادة')->required()->searchable()
                ->options(fn (): array => Subject::query()->where('is_active', true)->orderBy('sort_order')
                    ->get(['id', 'name'])
                    ->mapWithKeys(fn (Subject $row): array => [(int) $row->id => (string) $row->name])
                    ->all()),
            FileUpload::make('pdf')->label('ملف الكتاب (PDF)')
                ->required(fn (string $operation): bool => $operation === 'create')
                ->acceptedFileTypes(['application/pdf'])
                ->maxSize(SchoolBookFiles::MAX_BYTES / 1024)
                ->disk(SchoolBookFiles::DISK)
                ->storeFiles(false)
                ->helperText(fn (string $operation): string => $operation === 'create'
                    ? 'حتى 50 ميجابايت. تُرفع مراجعات عامّة فقط.'
                    : 'اتركه فارغاً لإبقاء الملف الحالي، أو ارفع ملفاً جديداً مكانه.'),
            Toggle::make('is_active')->label('ظاهر للطلاب')->default(true),
            TextInput::make('sort_order')->label('الترتيب')->integer()->minValue(0)->maxValue(65535)->default(0),
        ]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->defaultSort('sort_order')
            ->columns([
                TextColumn::make('title')->label('العنوان')->searchable(),
                TextColumn::make('school_year_id')->label('الصف')
                    ->formatStateUsing(fn (mixed $state): string => SchoolLinkScreen::yearName($state)),
                TextColumn::make('school_year_track_id')->label('المسار')
                    ->formatStateUsing(fn (mixed $state): string => SchoolLinkScreen::trackName($state)),
                TextColumn::make('size_bytes')->label('الحجم')
                    ->formatStateUsing(fn (mixed $state): string => (string) Number::fileSize((int) $state, precision: 1)),
                IconColumn::make('is_active')->label('ظاهر')->boolean(),
                TextColumn::make('sort_order')->label('الترتيب')->sortable(),
            ])
            ->headerActions([
                CreateAction::make()->label('رفع كتاب')
                    ->using(fn (array $data, Action $action): SchoolBook => $this->attempt($action, fn (User $actor): SchoolBook => app(StoreSchoolBook::class)
                        ->handle($actor, $this->school(), $data, $data['pdf'] ?? null))),
            ])
            ->recordActions([
                EditAction::make()
                    ->using(fn (array $data, SchoolBook $record, Action $action): SchoolBook => $this->attempt($action, fn (User $actor): SchoolBook => app(UpdateSchoolBook::class)
                        ->handle($actor, $record, $data, $data['pdf'] ?? null))),
                DeleteAction::make()
                    ->using(fn (SchoolBook $record, Action $action): bool => $this->attempt($action, function (User $actor) use ($record): bool {
                        app(DeleteSchoolBook::class)->handle($actor, $record);

                        return true;
                    })),
            ])
            ->emptyStateHeading('لا كتب لهذه المدرسة بعد');
    }

    /**
     * Run an Action and turn a refusal into a message that keeps the modal open.
     *
     * @template T
     *
     * @param  Closure(User): T  $run
     * @return T
     */
    private function attempt(Action $action, Closure $run): mixed
    {
        $actor = Auth::user();
        abort_unless($actor instanceof User, 403);

        try {
            return $run($actor);
        } catch (DomainException $e) {
            Notification::make()->danger()->title($e->getMessage())->send();
            $action->halt();

            throw $e; // unreachable: `halt()` throws
        }
    }

    /**
     * The years of the school's stages — the only years a book can be seen in.
     *
     * @return array<int, string>
     */
    private function yearOptions(): array
    {
        return SchoolYear::query()
            ->whereIn('grade_level_id', $this->school()->stages()->pluck('grade_levels.id')->all())
            ->orderBy('sort_order')
            ->get(['id', 'name'])
            ->mapWithKeys(fn (SchoolYear $row): array => [(int) $row->id => (string) $row->name])
            ->all();
    }

    private function school(): School
    {
        /** @var School $school */
        $school = $this->getOwnerRecord();

        return $school;
    }
}
