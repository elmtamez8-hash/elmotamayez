<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Marketplace\Filament\Resources\TeacherProfileResource\Pages\ListTeacherProfiles;
use App\Modules\Marketplace\Models\TeacherProfile;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Livewire\Livewire;

// Approving said nothing, and a teacher whose workspace is out of the marketplace stayed hidden.
it('says whether an approved teacher is listed', function (bool $participates, string $status, string $body): void {
    [$workspace, $owner] = $this->createWorkspaceWithOwner();
    $workspace->forceFill(['participates_in_marketplace' => $participates])->save();
    $profile = TeacherProfile::factory()->create([
        'workspace_id' => $workspace->id,
        'user_id' => $owner->id,
        'approval_status' => TeacherProfile::STATUS_PENDING,
        'is_publicly_listed' => false,
    ]);

    $this->actingAs(User::factory()->create(['is_super_admin' => true]));
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    $list = Livewire::test(ListTeacherProfiles::class)->callTableAction('approve', $profile)
        ->assertNotified(Notification::make()->title('اعتُمد المدرّس')->body($body)->status($status));
    expect($profile->refresh()->approval_status)->toBe(TeacherProfile::STATUS_APPROVED)
        ->and($profile->is_publicly_listed)->toBe($participates);

    $list->callTableAction('suspend', $profile)->assertNotified('أُوقف المدرّس');
})->with([
    'in the marketplace' => [true, 'success', 'ملفّه معروض في السوق الآن.'],
    'out of it' => [false, 'warning', 'لن يظهر في السوق بعد: أدرِج مساحة عمله في السوق من شاشة «أماكن العمل».'],
]);
