<?php

declare(strict_types=1);

use App\Filament\Resources\UserResource;
use App\Filament\Resources\UserResource\Pages\EditUser;
use App\Filament\Resources\UserResource\RelationManagers\GuardiansRelationManager;
use App\Filament\Resources\UserResource\RelationManagers\WardsRelationManager;
use App\Models\User;
use App\Modules\Identity\Models\ParentStudentRelation;
use App\Modules\Identity\Models\StudentProfile;
use App\Modules\Identity\Support\PlatformRole;
use Filament\Facades\Filament;
use Livewire\Livewire;

/* The super admin reads who is linked to whom; nobody settles a link from here. */
beforeEach(function (): void {
    $this->student = User::factory()->create(['platform_role' => PlatformRole::Student]);
    $this->guardian = User::factory()->create(['platform_role' => PlatformRole::Parent]);
    $this->actingAs(User::factory()->create(['is_super_admin' => true]));
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    $this->tab = fn (string $manager, User $owner) => Livewire::test($manager, ['ownerRecord' => $owner, 'pageClass' => EditUser::class]);
});

it('shows a student their guardians, each with who must still answer', function (): void {
    $asked = ParentStudentRelation::factory()->pending()->create(['student_user_id' => $this->student->getKey(), 'guardian_user_id' => $this->guardian->getKey()]);
    $invited = ParentStudentRelation::factory()->pending()->create(['student_user_id' => $this->student->getKey(), 'requested_by_user_id' => $this->student->getKey()]);
    $ended = ParentStudentRelation::factory()->revoked()->create(['student_user_id' => $this->student->getKey()]);
    $foreign = ParentStudentRelation::factory()->create();

    ($this->tab)(GuardiansRelationManager::class, $this->student)
        ->assertCanSeeTableRecords([$asked, $invited, $ended])
        ->assertCanNotSeeTableRecords([$foreign])
        ->assertTableColumnHasDescription('status', 'بانتظار الطالب', $asked)
        ->assertTableColumnHasDescription('status', 'بانتظار وليّ الأمر', $invited)
        ->assertTableColumnHasDescription('status', null, $ended)
        ->assertSee(UserResource::getUrl('edit', ['record' => $this->guardian]));
});

it('shows a guardian their children, one without an account included', function (): void {
    $linked = ParentStudentRelation::factory()->create(['guardian_user_id' => $this->guardian->getKey(), 'student_user_id' => $this->student->getKey()]);
    $named = ParentStudentRelation::factory()->create(['guardian_user_id' => $this->guardian->getKey(), 'student_user_id' => null, 'student_name' => 'طفل بلا حساب']);

    ($this->tab)(WardsRelationManager::class, $this->guardian)
        ->assertCanSeeTableRecords([$linked, $named])
        ->assertSee([$this->student->name, 'طفل بلا حساب', 'بلا حساب']);
});

it('says which address an unlinked minor typed for their guardian', function (): void {
    StudentProfile::query()->updateOrCreate(['user_id' => $this->student->getKey()], ['guardian_contact' => 'mother@example.test']);

    ($this->tab)(GuardiansRelationManager::class, $this->student->fresh())->assertSee('mother@example.test');
});

it('draws each tab on its own side, and for the super admin alone', function (): void {
    expect(GuardiansRelationManager::canViewForRecord($this->student, EditUser::class))->toBeTrue()
        ->and(WardsRelationManager::canViewForRecord($this->student, EditUser::class))->toBeFalse()
        ->and(WardsRelationManager::canViewForRecord($this->guardian, EditUser::class))->toBeTrue()
        ->and(GuardiansRelationManager::canViewForRecord($this->guardian, EditUser::class))->toBeFalse();

    $this->actingAs(User::factory()->create());
    expect(GuardiansRelationManager::canViewForRecord($this->student, EditUser::class))->toBeFalse()
        ->and(WardsRelationManager::canViewForRecord($this->guardian, EditUser::class))->toBeFalse();
});
