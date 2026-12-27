<?php

declare(strict_types=1);

use App\Filament\RelationManagers\TeacherAssistantsRelationManager;
use App\Filament\RelationManagers\TeacherCohortsRelationManager;
use App\Filament\RelationManagers\TeacherCoursesRelationManager;
use App\Filament\Resources\CourseResource\Pages\EditCourse;
use App\Filament\Resources\CourseResource\RelationManagers\ClassSessionsRelationManager;
use App\Filament\Resources\CourseResource\RelationManagers\CohortsRelationManager;
use App\Filament\Resources\WorkspaceResource\Pages\ViewWorkspace;
use App\Filament\Resources\WorkspaceResource\RelationManagers\CoursesRelationManager;
use App\Filament\Resources\WorkspaceResource\RelationManagers\MembersRelationManager;
use App\Filament\Resources\WorkspaceResource\RelationManagers\TeachersRelationManager;
use App\Models\User;
use App\Modules\Courses\Models\Course;
use App\Modules\Learning\Models\Cohort;
use App\Modules\LiveSessions\Models\ClassSession;
use App\Modules\Marketplace\Filament\Resources\TeacherProfileResource;
use App\Modules\Marketplace\Filament\Resources\TeacherProfileResource\Pages\ViewTeacherProfile;
use App\Modules\Marketplace\Models\TeacherProfile;
use App\Modules\Tenancy\Support\Roles;
use App\Shared\Support\WorkspaceContext;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

/*
| Academy → teacher → courses → groups and sessions, as the super admin walks it.
| The reader's own context is ANOTHER academy, so a scope left on empties a list.
*/
beforeEach(function (): void {
    [$this->home, $homeOwner] = $this->createWorkspaceWithOwner(['name' => 'Home']);
    [$this->academy, $this->owner] = $this->createWorkspaceWithOwner(['name' => 'Academy']);

    app(WorkspaceContext::class)->forWorkspace($this->academy, function (): void {
        [$this->a, $this->courseA] = $this->addTeacher($this->academy);
        [$this->b, $this->courseB] = $this->addTeacher($this->academy);
        $this->unplaced = Course::factory()->create(['workspace_id' => $this->academy->getKey(), 'teacher_user_id' => null]);

        foreach (['owner', 'a', 'b'] as $who) {
            $this->{$who.'Profile'} = TeacherProfile::factory()->create([
                'workspace_id' => $this->academy->getKey(), 'user_id' => $this->{$who}->getKey(),
            ]);
        }

        $this->assistant = $this->addWorkspaceMember($this->academy, Roles::ASSISTANT_TEACHER);
        $this->assignment = $this->appointAssistant($this->assistant, $this->a);

        foreach (['A', 'B'] as $x) {
            $this->{'group'.$x} = Cohort::factory()->create([
                'workspace_id' => $this->academy->getKey(), 'course_id' => $this->{'course'.$x}->getKey(),
            ]);
        }

        $this->lesson = ClassSession::factory()->create([
            'workspace_id' => $this->academy->getKey(), 'course_id' => $this->courseA->getKey(),
            'teacher_profile_id' => $this->aProfile->getKey(),
            'starts_at' => now()->addDay(), 'ends_at' => now()->addDay()->addHour(),
        ]);
    });

    $admin = User::factory()->create(['is_super_admin' => true]);
    $this->actingAs($admin);
    app()->forgetInstance(WorkspaceContext::class);
    $this->setCurrentWorkspace($this->home, $admin);
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    $this->tab = fn (string $manager, $record, string $page) => Livewire::test($manager, ['ownerRecord' => $record, 'pageClass' => $page]);
});

it('lists the academy\'s teachers with their courses and assistants, each opening their page', function (): void {
    ($this->tab)(TeachersRelationManager::class, $this->academy, ViewWorkspace::class)
        ->assertCanSeeTableRecords([$this->owner, $this->a, $this->b])
        ->assertCanNotSeeTableRecords([$this->assistant])
        ->assertTableColumnStateSet('taught_courses_count', 1, $this->a)
        // The course nobody is placed on is the owner's.
        ->assertTableColumnStateSet('taught_courses_count', 1, $this->owner)
        ->assertTableColumnStateSet('assistants', $this->assistant->name, $this->a)
        ->assertSeeHtml(TeacherProfileResource::getUrl('view', ['record' => $this->aProfile]));

    ($this->tab)(CoursesRelationManager::class, $this->academy, ViewWorkspace::class)
        ->assertTableColumnStateSet('course_teacher', $this->a->name, $this->courseA)
        ->assertTableColumnStateSet('course_teacher', $this->owner->name, $this->unplaced);
});

it('says who an assistant works for, and that one without a teacher is paused', function (): void {
    $tab = fn () => ($this->tab)(MembersRelationManager::class, $this->academy, ViewWorkspace::class);

    $tab()->assertTableColumnStateSet('works_for', $this->a->name, $this->assistant);

    DB::table('assistant_assignments')->where('id', $this->assignment->getKey())->update(['teacher_user_id' => null]);
    $tab()->assertTableColumnStateSet('works_for', 'متوقّف: بلا مدرّس', $this->assistant);
});

it('shows on a teacher\'s page their own courses, groups and assistants, never a colleague\'s', function (): void {
    $page = ViewTeacherProfile::class;

    ($this->tab)(TeacherCoursesRelationManager::class, $this->aProfile, $page)
        ->assertCanSeeTableRecords([$this->courseA])
        ->assertCanNotSeeTableRecords([$this->courseB, $this->unplaced]);
    ($this->tab)(TeacherCoursesRelationManager::class, $this->ownerProfile, $page)
        ->assertCanSeeTableRecords([$this->unplaced])
        ->assertCanNotSeeTableRecords([$this->courseA]);
    ($this->tab)(TeacherCohortsRelationManager::class, $this->aProfile, $page)
        ->assertCanSeeTableRecords([$this->groupA])
        ->assertCanNotSeeTableRecords([$this->groupB])
        ->assertSee($this->courseA->title);
    ($this->tab)(TeacherAssistantsRelationManager::class, $this->aProfile, $page)
        ->assertCanSeeTableRecords([$this->assignment])
        ->assertTableColumnStateSet('reach', 'كل كورسات المدرّس', $this->assignment);
    ($this->tab)(TeacherAssistantsRelationManager::class, $this->bProfile, $page)
        ->assertCanNotSeeTableRecords([$this->assignment]);
});

it('shows a course\'s groups and sessions, and runs their filters', function (): void {
    ($this->tab)(CohortsRelationManager::class, $this->courseA, EditCourse::class)
        ->assertCanSeeTableRecords([$this->groupA])
        ->assertCanNotSeeTableRecords([$this->groupB])
        ->filterTable('individual_for_user_id', true)
        ->assertCanNotSeeTableRecords([$this->groupA]);
    ($this->tab)(ClassSessionsRelationManager::class, $this->courseA, EditCourse::class)
        ->filterTable('upcoming')
        ->assertCanSeeTableRecords([$this->lesson])
        ->assertTableColumnStateSet('teacher', $this->a->name, $this->lesson)
        ->filterTable('status', 'cancelled')
        ->assertCanNotSeeTableRecords([$this->lesson]);
});

it('moves a course to a colleague from the panel, with the lesson ahead', function (): void {
    Livewire::test(EditCourse::class, ['record' => $this->courseA->getRouteKey()])
        ->callAction('transferCourse', ['teacher' => (string) $this->b->uuid])
        ->assertHasNoActionErrors()
        ->assertNotified('انتقل الكورس إلى '.$this->b->name);

    expect($this->courseA->refresh()->teacher_user_id)->toBe((int) $this->b->getKey())
        ->and((int) DB::table('class_sessions')->where('id', $this->lesson->getKey())->value('teacher_profile_id'))
        ->toBe((int) $this->bProfile->getKey());
});

it('refuses a move while a lesson runs, and says why', function (): void {
    DB::table('class_sessions')->where('id', $this->lesson->getKey())->update(['starts_at' => now()->subMinutes(5), 'status' => 'live']);

    Livewire::test(EditCourse::class, ['record' => $this->courseA->getRouteKey()])
        ->callAction('transferCourse', ['teacher' => (string) $this->b->uuid])
        ->assertNotified('توجد حصة تعمل الآن في هذا الكورس. انقله بعد انتهائها.');

    expect($this->courseA->refresh()->teacher_user_id)->toBe((int) $this->a->getKey());
});

it('draws none of these lists for anyone but the super admin', function (): void {
    $this->actingAs($this->owner);

    foreach ([
        [TeachersRelationManager::class, $this->academy], [TeacherCoursesRelationManager::class, $this->aProfile],
        [TeacherCohortsRelationManager::class, $this->aProfile], [TeacherAssistantsRelationManager::class, $this->aProfile],
        [CohortsRelationManager::class, $this->courseA], [ClassSessionsRelationManager::class, $this->courseA],
    ] as [$manager, $record]) {
        expect($manager::canViewForRecord($record, ''))->toBeFalse($manager);
    }
});
