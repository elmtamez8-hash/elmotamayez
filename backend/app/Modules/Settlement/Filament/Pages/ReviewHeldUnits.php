<?php

declare(strict_types=1);

namespace App\Modules\Settlement\Filament\Pages;

use App\Filament\Contracts\AwaitsDecision;
use App\Filament\NavigationGroups;
use App\Models\User;
use App\Modules\Identity\Support\TwoFactorMandate;
use App\Modules\Settlement\Actions\DecideHeldUnit;
use App\Modules\Settlement\Enums\TeachingUnitStatus;
use App\Modules\Settlement\Models\TeachingUnit;
use App\Modules\Settlement\Support\Money;
use App\Modules\Tenancy\Support\Permissions;
use App\Shared\Scopes\WorkspaceScope;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use UnitEnum;

/**
 * Subscribers' seats whose pay waits for an officer: the lesson was short, or
 * the student passed the month's count. Platform-wide, like its sibling queues.
 */
class ReviewHeldUnits extends Page implements AwaitsDecision, HasTable
{
    use InteractsWithTable;

    protected string $view = 'filament.pages.review-held-units';

    protected static ?string $slug = 'review-held-units';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedPauseCircle;

    protected static string|UnitEnum|null $navigationGroup = NavigationGroups::DECISIONS;

    protected static ?int $navigationSort = 46;

    public static function canAccess(): bool
    {
        return Auth::user()?->can(Permissions::SETTLEMENT_PAYOUT_EXECUTE) ?? false;
    }

    public static function getNavigationLabel(): string
    {
        return 'أجور تنتظر المراجعة';
    }

    public function getTitle(): string
    {
        return self::getNavigationLabel();
    }

    public function getSubheading(): string
    {
        return 'مقاعد مشتركين في حصص قصيرة، أو تجاوز فيها الطالب العدد المعتاد خلال 30 يوماً. حضر الطالب الحصة ولا يتأثر بقرارك؛ المنتظر هو أجر المدرّس وحده.';
    }

    /** @return Builder<TeachingUnit> */
    private static function held(): Builder
    {
        return TeachingUnit::query()
            ->withoutWorkspaceScope()
            ->where('status', TeachingUnitStatus::Disputed->value);
    }

    public static function pendingCount(): int
    {
        return self::held()->count();
    }

    public static function decisionQueueVisible(): bool
    {
        return static::canAccess();
    }

    public static function getNavigationBadge(): ?string
    {
        if (! static::decisionQueueVisible()) {
            return null;
        }

        $pending = static::pendingCount();

        return $pending === 0 ? null : (string) $pending;
    }

    public static function getNavigationBadgeColor(): string
    {
        return 'warning';
    }

    public function table(Table $table): Table
    {
        $unscoped = static fn ($relation) => $relation->withoutGlobalScope(WorkspaceScope::class);

        return $table
            ->query(fn (): Builder => self::held()->with([
                'teacherProfile' => fn ($relation) => $relation
                    ->withoutGlobalScope(WorkspaceScope::class)
                    ->withTrashed(),
                'teacherProfile.user',
                'student',
                'workspace',
                'classSession' => $unscoped,
            ]))
            ->defaultSort('delivered_at')
            ->emptyStateHeading('لا أجور تنتظر المراجعة')
            ->columns([
                TextColumn::make('teacher')->label('المدرّس')->placeholder('—')
                    ->state(fn (TeachingUnit $record): ?string => $record->teacherProfile?->user?->name)
                    ->description(fn (TeachingUnit $record): ?string => $record->workspace?->name),
                TextColumn::make('student_name')->label('الطالب')->placeholder('—')
                    ->state(fn (TeachingUnit $record): ?string => $record->student?->name),
                TextColumn::make('delivered_at')->label('الحصة')->dateTime('Y-m-d H:i')->sortable()
                    ->description(fn (TeachingUnit $record): string => 'مدتها '.($record->classSession->duration_minutes ?? 0).' دقيقة'),
                TextColumn::make('amount_minor')->label('الأجر')
                    ->state(fn (TeachingUnit $record): string => Money::format($record->amount_minor, (string) $record->currency)),
                TextColumn::make('pending_reason')->label('سبب المراجعة')->wrap(),
            ])
            ->recordActions([
                $this->accepting(Action::make('accept'))
                    ->action(fn (TeachingUnit $record) => $this->decide([$record], true)),
                $this->refusing(Action::make('refuse'))
                    ->action(fn (TeachingUnit $record, array $data) => $this->decide([$record], false, (string) ($data['note'] ?? ''))),
            ])
            ->toolbarActions([
                $this->accepting(BulkAction::make('acceptSelected'))
                    ->action(fn (iterable $records) => $this->decide($records, true)),
                $this->refusing(BulkAction::make('refuseSelected'))
                    ->action(fn (iterable $records, array $data) => $this->decide($records, false, (string) ($data['note'] ?? ''))),
            ]);
    }

    private function accepting(Action $action): Action
    {
        return $action
            ->label('اعتمد الأجر')
            ->icon(Heroicon::OutlinedCheckCircle)
            ->color('success')
            ->requiresConfirmation()
            ->modalDescription('يُضاف الأجر إلى مستحقّات المدرّس خلال ربع ساعة.')
            ->authorize(fn (): bool => static::canAccess());
    }

    private function refusing(Action $action): Action
    {
        return $action
            ->label('لا يُحتسب')
            ->icon(Heroicon::OutlinedXCircle)
            ->color('danger')
            ->modalDescription('لن يُحتسب هذا المقعد للمدرّس، وسيرى السبب في كشفه.')
            ->authorize(fn (): bool => static::canAccess())
            ->schema([
                Textarea::make('note')->label('السبب')->required()->minLength(3)->maxLength(150)->rows(3),
            ]);
    }

    /** @param  iterable<TeachingUnit>  $units */
    private function decide(iterable $units, bool $accepted, ?string $note = null): void
    {
        $officer = Auth::user();

        abort_unless($officer instanceof User && static::canAccess(), 403);

        // The panel signs in by session and never meets the `2fa.required`
        // middleware, so the mandate is asked by hand.
        if (($refusal = TwoFactorMandate::refusalFor($officer)) !== null) {
            Notification::make()->danger()->title('التحقّق بخطوتين مطلوب')->body($refusal)->persistent()->send();

            return;
        }

        $decided = 0;

        foreach ($units as $unit) {
            $decided += (int) app(DecideHeldUnit::class)->handle($unit, $officer, $accepted, $note);
        }

        if ($decided === 0) {
            Notification::make()->warning()->title('سبق البتّ في هذا الأجر')->send();

            return;
        }

        // The menu's number is drawn by another component.
        $this->dispatch('refresh-sidebar');

        Notification::make()->success()->title($accepted ? 'اعتُمد الأجر' : 'لم يُحتسب الأجر')->send();
    }
}
