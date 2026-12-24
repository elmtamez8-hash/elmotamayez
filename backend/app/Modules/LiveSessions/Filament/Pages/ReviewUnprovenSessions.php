<?php

declare(strict_types=1);

namespace App\Modules\LiveSessions\Filament\Pages;

use App\Filament\Contracts\AwaitsDecision;
use App\Filament\NavigationGroups;
use App\Models\User;
use App\Modules\Identity\Support\TwoFactorMandate;
use App\Modules\LiveSessions\Actions\DecideDeliveryReview;
use App\Modules\LiveSessions\Models\Attendance;
use App\Modules\LiveSessions\Models\ClassSession;
use App\Modules\Tenancy\Support\Permissions;
use BackedEnum;
use DomainException;
use Filament\Actions\Action;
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
 * Lessons whose teacher the broadcast service never saw in the room.
 *
 * Nobody is charged and nobody is paid until one of the two buttons is pressed.
 * The permission is the one that pays teachers, because that is what accepting
 * does; it is a platform permission, held by no workspace role.
 */
class ReviewUnprovenSessions extends Page implements AwaitsDecision, HasTable
{
    use InteractsWithTable;

    protected string $view = 'filament.pages.review-unproven-sessions';

    protected static ?string $slug = 'review-unproven-sessions';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedSignal;

    protected static string|UnitEnum|null $navigationGroup = NavigationGroups::DECISIONS;

    protected static ?int $navigationSort = 45;

    public static function canAccess(): bool
    {
        return Auth::user()?->can(Permissions::SETTLEMENT_PAYOUT_EXECUTE) ?? false;
    }

    public static function getNavigationLabel(): string
    {
        return 'حصص تنتظر المراجعة';
    }

    public function getTitle(): string
    {
        return self::getNavigationLabel();
    }

    public static function pendingCount(): int
    {
        return ClassSession::query()->withoutWorkspaceScope()->awaitingDeliveryReview()->count();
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
        $unscoped = static fn ($query) => $query->withoutWorkspaceScope();

        return $table
            // Platform-wide: an officer who owns a workspace has a resolved
            // context, and a scoped queue would show them theirs alone.
            ->query(fn (): Builder => ClassSession::query()
                ->withoutWorkspaceScope()
                ->awaitingDeliveryReview()
                ->with([
                    'workspace',
                    'teacherProfile' => $unscoped,
                    'teacherProfile.user',
                    'attendances' => $unscoped,
                    'bookings' => $unscoped,
                ])
                ->oldest('delivery_review_requested_at'))
            ->emptyStateHeading('لا حصص تنتظر المراجعة')
            ->columns([
                TextColumn::make('title')->label('الحصة')->placeholder('—')
                    ->description(fn (ClassSession $record): ?string => $record->workspace?->name),
                TextColumn::make('teacher')->label('المدرّس')->placeholder('—')
                    ->state(fn (ClassSession $record): ?string => $record->teacherProfile?->user?->name),
                TextColumn::make('starts_at')->label('الموعد')->dateTime('Y-m-d H:i')->sortable()
                    ->description(fn (ClassSession $record): string => 'مدتها '.$record->duration_minutes.' دقيقة'),
                TextColumn::make('teacher_stay')->label('حضور المدرّس في الصفحة')
                    ->state(fn (ClassSession $record): string => self::minutes($record->attendances
                        ->whereNotIn('student_user_id', $record->bookings->pluck('student_user_id'))
                        ->max('stay_seconds'))),
                // What the officer judges on: students who stayed the hour
                // rarely sat in an empty room.
                TextColumn::make('students')->label('حضور الطلاب في الصفحة')
                    ->state(function (ClassSession $record): string {
                        $stays = $record->attendances
                            ->whereIn('student_user_id', $record->bookings->pluck('student_user_id'))
                            ->filter(fn (Attendance $row): bool => $row->stay_seconds > 0);

                        return $stays->isEmpty()
                            ? 'لم يحضر أحد'
                            : 'حضر '.$stays->count().' — أطولهم '.self::minutes($stays->max('stay_seconds'));
                    }),
            ])
            ->recordActions([
                Action::make('accept')
                    ->label('الحصة تمّت')
                    ->icon(Heroicon::OutlinedCheckCircle)
                    ->color('success')
                    ->requiresConfirmation()
                    ->modalDescription('ستُخصم الحصة من أرصدة الطلاب وتُحتسب للمدرّس، ولا يمكن التراجع من هذه الشاشة.')
                    ->authorize(fn (): bool => static::canAccess())
                    ->action(fn (ClassSession $record) => $this->decide($record, true, null)),
                Action::make('refuse')
                    ->label('الحصة لم تتمّ')
                    ->icon(Heroicon::OutlinedXCircle)
                    ->color('danger')
                    ->modalDescription('لن يُخصم من الطلاب شيء ولن تُحتسب الحصة للمدرّس.')
                    ->authorize(fn (): bool => static::canAccess())
                    ->schema([
                        Textarea::make('note')->label('السبب')->required()->maxLength(500)->rows(3),
                    ])
                    ->action(fn (ClassSession $record, array $data) => $this->decide(
                        $record,
                        false,
                        (string) ($data['note'] ?? ''),
                    )),
            ]);
    }

    private function decide(ClassSession $record, bool $accepted, ?string $note): void
    {
        $officer = Auth::user();

        abort_unless($officer instanceof User && static::canAccess(), 403);

        // The panel signs in by session and never meets the `2fa.required`
        // middleware, so the mandate is asked by hand.
        if (($refusal = TwoFactorMandate::refusalFor($officer)) !== null) {
            Notification::make()->danger()->title('التحقّق بخطوتين مطلوب')->body($refusal)->persistent()->send();

            return;
        }

        try {
            app(DecideDeliveryReview::class)->handle($record, $officer, $accepted, $note);
        } catch (DomainException $refused) {
            Notification::make()->danger()->title('تعذّر التنفيذ')->body($refused->getMessage())->send();

            return;
        }

        Notification::make()->success()->title($accepted ? 'احتُسبت الحصة' : 'لم تُحتسب الحصة')->send();
    }

    private static function minutes(mixed $seconds): string
    {
        return intdiv(is_numeric($seconds) ? (int) $seconds : 0, 60).' دقيقة';
    }
}
