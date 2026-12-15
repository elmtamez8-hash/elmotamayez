<?php

declare(strict_types=1);

namespace App\Modules\Marketplace\Filament\Resources\SchoolYearResource\RelationManagers;

use App\Modules\Marketplace\Models\SchoolYearTrack;
use App\Modules\Marketplace\Policies\SchoolYearTrackPolicy;
use Filament\Actions\CreateAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Auth\Access\Response;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\Rules\Unique;

/**
 * «المسارات» of one school year — «علمي» / «أدبي» (spec 041 · FR-023ب · US5).
 *
 * The door is {@see SchoolYearTrackPolicy} (`schools.manage`), asked by
 * `canViewForRecord()` before this mounts and by every action.
 *
 * ⚠️ NO DELETE, NOT EVEN FOR THE SUPER ADMIN. `student_profiles`, `school_links`
 * and `school_books` name a track with no foreign key; `is_active` retires it.
 * `Gate::before` waves the super admin past the policy's refusal, and a relation
 * manager authorises `DeleteAction`/`DeleteBulkAction` through THESE two methods,
 * so they deny here too — and neither action is on the table.
 *
 * ⚠️ THE NAME IS TRANSLATABLE, AND `EditsTranslatableRecord` IS A PAGE TRAIT THAT
 * DOES NOTHING IN A RELATION MANAGER. `EditAction` fills from
 * `attributesToArray()` — the whole JSON document — so the field would read
 * `[object Object]` and a save would rename the track to it. The edit flattens
 * `name` to the locale's own string through `mutateRecordDataUsing()`.
 *
 * The year is the owner record and the slug is written once: students hold the
 * track by id, and the signup form names it by slug. A saved track flushes the
 * signup cache from the model (`MarketplaceServiceProvider`).
 */
class TracksRelationManager extends RelationManager
{
    protected static string $relationship = 'tracks';

    protected static ?string $title = 'المسارات';

    protected static ?string $modelLabel = 'مسار';

    protected static ?string $pluralModelLabel = 'المسارات';

    public function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('name')->label('الاسم')->required()->maxLength(80),
            TextInput::make('slug')->label('المُعرِّف')->required()->maxLength(40)->alphaDash()
                ->unique(
                    table: 'school_year_tracks',
                    column: 'slug',
                    ignoreRecord: true,
                    modifyRuleUsing: fn (Unique $rule): Unique => $rule->where('school_year_id', $this->getOwnerRecord()->getKey()),
                )
                ->disabledOn('edit')
                ->helperText('يُكتب مرّةً ولا يُعدَّل: نموذج التسجيل يرسله نصّاً.'),
            Toggle::make('is_active')->label('مفعَّل')->default(true)
                ->helperText('إيقافه يُخفيه من التسجيل ولا يمسّ طالباً اختاره.'),
            TextInput::make('sort_order')->label('الترتيب')->integer()->minValue(0)->maxValue(65535)->default(0),
        ]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->defaultSort('sort_order')
            ->columns([
                TextColumn::make('name')->label('الاسم'),
                TextColumn::make('slug')->label('المُعرِّف'),
                IconColumn::make('is_active')->label('مفعَّل')->boolean(),
                TextColumn::make('sort_order')->label('الترتيب'),
            ])
            ->headerActions([
                CreateAction::make()->label('مسار جديد'),
            ])
            ->recordActions([
                EditAction::make()
                    ->mutateRecordDataUsing(fn (array $data, SchoolYearTrack $record): array => [
                        ...$data,
                        'name' => $record->getTranslation('name', app()->getLocale(), false) ?: null,
                    ]),
            ]);
    }

    protected function getDeleteAuthorizationResponse(Model $record): Response
    {
        return self::neverDeleted();
    }

    protected function getDeleteAnyAuthorizationResponse(): Response
    {
        return self::neverDeleted();
    }

    protected function getForceDeleteAuthorizationResponse(Model $record): Response
    {
        return self::neverDeleted();
    }

    protected function getForceDeleteAnyAuthorizationResponse(): Response
    {
        return self::neverDeleted();
    }

    private static function neverDeleted(): Response
    {
        return Response::deny('المسار يُعطَّل ولا يُحذف: ملفّات الطلاب ولينكات المدارس تشير إليه.');
    }
}
