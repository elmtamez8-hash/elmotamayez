<?php

declare(strict_types=1);

namespace App\Filament\Support;

use App\Filament\Resources\WorkspaceResource;
use App\Filament\Resources\WorkspaceResource\Pages\ViewWorkspace;
use App\Models\User;
use App\Modules\Community\Actions\MoveAssistantToTeacher;
use App\Modules\Community\Models\AssistantAssignment;
use App\Modules\Community\Support\AssistantAppointments;
use App\Modules\Identity\Support\TwoFactorMandate;
use App\Modules\Tenancy\Actions\InviteMember;
use App\Modules\Tenancy\Actions\UpdateWorkspaceMemberRole;
use App\Modules\Tenancy\Mail\TeamInvitationMail;
use App\Modules\Tenancy\Models\Invitation;
use App\Modules\Tenancy\Models\Workspace;
use App\Modules\Tenancy\Support\Roles;
use App\Modules\Tenancy\Support\TeachingMembers;
use Closure;
use DomainException;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Exceptions\Halt;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * An academy's team from the panel, for the super admin: the site's own invite and
 * role change. Nobody is added without accepting (owner decision 2026-12-27), and
 * every rule is {@see InviteMember}'s and {@see UpdateWorkspaceMemberRole}'s.
 */
final class AcademyTeamActions
{
    public static function invite(): Action
    {
        return Action::make('inviteMember')
            ->label('دعوة للفريق')
            ->icon(Heroicon::OutlinedUserPlus)
            ->authorize(fn (): bool => self::allowed())
            ->modalHeading('دعوة إلى فريق الأكاديمية')
            ->modalDescription('تصل الدعوة إلى هذا البريد، وتظهر لك وصلتها أيضًا. ينضمّ الشخص حين يقبلها بالبريد نفسه، وتنتهي بعد 7 أيام.')
            ->modalSubmitActionLabel('أرسل الدعوة')
            ->schema(fn (Workspace $record): array => [
                TextInput::make('email')->label('البريد الإلكتروني')->email()->required()->maxLength(255),
                self::roleField([])->default(Roles::TEACHER),
                self::teacherField($record, null),
            ])
            ->action(function (Workspace $record, array $data, ViewWorkspace $livewire): void {
                $invitation = self::attempt(fn (User $actor) => app(InviteMember::class)
                    ->handle($record, (string) $data['email'], (string) $data['role'], $actor, $data['teacher'] ?? null));

                $link = config('cms.site_url').'/invitations/'.$invitation->plainToken;

                $livewire->replaceMountedAction('invitationLink', [
                    'link' => $link,
                    'sent' => self::mail($record, $invitation, $link),
                ]);
            });
    }

    /** A refused mail loses nothing: the link is on the screen either way. */
    private static function mail(Workspace $workspace, Invitation $invitation, string $link): bool
    {
        try {
            Mail::to($invitation->email)->send(new TeamInvitationMail($workspace->name, Roles::label($invitation->role), $link));

            return true;
        } catch (Throwable $failed) {
            // The class alone: an SMTP refusal quotes the address it refused.
            Log::error('tenancy.invitation_mail.failed', ['exception' => $failed::class]);

            return false;
        }
    }

    /** The one time the link exists: only its hash is stored. */
    public static function invitationLink(): Action
    {
        return Action::make('invitationLink')
            ->authorize(fn (): bool => self::allowed())
            ->modalHeading(fn (array $arguments): string => ($arguments['sent'] ?? false) ? 'أُرسلت الدعوة' : 'الدعوة جاهزة، لكن البريد لم يُرسل')
            ->modalDescription(fn (array $arguments): string => (($arguments['sent'] ?? false)
                ? 'أُرسلت إلى بريده. إن لم تصله فانسخ الوصلة وأرسلها بنفسك.'
                : 'تعذّر إرسال البريد. انسخ الوصلة وأرسلها إلى صاحبها بنفسك.')
                .' لن تظهر الوصلة مرّة أخرى بعد إغلاق هذه النافذة.')
            ->schema(fn (array $arguments): array => [
                TextInput::make('link')->label('وصلة الدعوة')
                    ->default((string) ($arguments['link'] ?? ''))
                    ->readOnly()
                    ->copyable(copyMessage: 'نُسخت الوصلة')
                    ->extraInputAttributes(['dir' => 'ltr']),
            ])
            ->modalSubmitAction(false)
            ->modalCancelActionLabel('تم');
    }

    /** One button for both halves: the role, and the teacher an assistant works for. */
    public static function changeRole(Closure $workspace): Action
    {
        return Action::make('changeRole')
            ->label('تغيير الدور')
            ->icon(Heroicon::OutlinedPencilSquare)
            ->authorize(fn (): bool => self::allowed())
            // The Action refuses the owner too: no role change touches `owner_user_id`.
            ->visible(fn (User $record): bool => ! $workspace()->isOwnedBy($record))
            ->modalHeading(fn (User $record): string => 'دور '.$record->name)
            ->modalDescription('المدرّس الذي يصير مساعدًا تنتقل كورساته إلى المالك حتى يضعها عند غيره.')
            ->modalSubmitActionLabel('حفظ')
            ->fillForm(fn (User $record): array => [
                'role' => WorkspaceResource::pivotRole($record),
                'teacher' => self::assignment($workspace(), $record)?->teacher?->uuid,
            ])
            ->schema(fn (User $record): array => [
                self::roleField([WorkspaceResource::pivotRole($record)]),
                self::teacherField($workspace(), $record),
            ])
            ->action(function (User $record, array $data) use ($workspace): void {
                self::attempt(fn (User $actor) => DB::transaction(function () use ($actor, $record, $data, $workspace): void {
                    app(UpdateWorkspaceMemberRole::class)->handle($workspace(), $record, (string) $data['role'], $actor);

                    $assignment = self::assignment($workspace(), $record);

                    if ($assignment !== null && filled($data['teacher'] ?? null)) {
                        app(MoveAssistantToTeacher::class)->handle($assignment, (string) $data['teacher']);
                    }
                }));

                Notification::make()->success()->title('حُفظ دور '.$record->name)->send();
            });
    }

    private static function allowed(): bool
    {
        return Auth::user()?->isSuperAdmin() ?? false;
    }

    /** @param list<string> $also a custom role the member already holds */
    private static function roleField(array $also): Select
    {
        $roles = array_unique([Roles::TEACHER, Roles::ASSISTANT_TEACHER, Roles::TENANT_OWNER, ...array_filter($also)]);

        return Select::make('role')
            ->label('الدور')
            ->options(array_combine($roles, array_map(
                fn (string $role): string => $role === Roles::TENANT_OWNER ? 'شريك في الإدارة (كل صلاحيات المالك)' : Roles::label($role),
                $roles,
            )))
            ->required()
            ->live();
    }

    private static function teacherField(Workspace $workspace, ?User $member): Select
    {
        $teachers = array_column(TeachingMembers::options((int) $workspace->getKey()), 'name', 'uuid');
        unset($teachers[(string) $member?->uuid]);

        return Select::make('teacher')
            ->label('يعمل مع المدرّس')
            ->options($teachers)
            ->default(count($teachers) === 1 ? array_key_first($teachers) : null)
            ->visible(fn (Get $get): bool => filled($get('role')) && AssistantAppointments::isAssistantRole((string) $get('role')))
            ->required()
            ->helperText($member === null ? null : 'عند تغيير المدرّس يُلغى تحديد الكورسات السابق للمساعد.');
    }

    private static function assignment(Workspace $workspace, User $member): ?AssistantAssignment
    {
        return AssistantAssignment::query()
            ->withoutWorkspaceScope()
            ->where('workspace_id', $workspace->getKey())
            ->where('assistant_user_id', $member->getKey())
            ->whereNull('revoked_at')
            ->with('teacher')
            ->first();
    }

    /**
     * The API's two routes carry `2fa.required`; the panel's session never passes it.
     *
     * @template T
     *
     * @param  Closure(User): T  $work
     * @return T
     */
    private static function attempt(Closure $work): mixed
    {
        /** @var User $actor */
        $actor = Auth::user();

        try {
            if (($refusal = TwoFactorMandate::refusalFor($actor)) !== null) {
                throw new DomainException($refusal);
            }

            return $work($actor);
        } catch (DomainException|ValidationException $refused) {
            Notification::make()->danger()->persistent()->title($refused->getMessage())->send();
            throw new Halt;
        }
    }
}
