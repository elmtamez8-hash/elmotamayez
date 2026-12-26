<?php

declare(strict_types=1);

use App\Filament\Resources\CourseResource\Pages\ListCourses;
use App\Filament\Resources\EnrollmentResource\Pages\ListEnrollments;
use App\Filament\Resources\ExamResource\Pages\ListExams;
use App\Models\User;
use App\Modules\Assessments\Models\Exam;
use App\Modules\Courses\Models\Course;
use App\Modules\Learning\Models\Enrollment;
use App\Modules\Tenancy\Support\Roles;
use Filament\Facades\Filament;
use Livewire\Livewire;

// «المدرّس» printed the academy's name, so two teachers' courses read the same.
it('names the course teacher in the panel, and the owner where none is stored', function (): void {
    [$workspace, $owner] = $this->createWorkspaceWithOwner();
    $teacher = $this->addWorkspaceMember($workspace, Roles::TEACHER);

    foreach ([$teacher->id, null] as $id) {
        $course = Course::factory()->create(['workspace_id' => $workspace->id, 'teacher_user_id' => $id]);
        Enrollment::factory()->create(['workspace_id' => $workspace->id, 'course_id' => $course->id]);
        Exam::factory()->create(['workspace_id' => $workspace->id, 'course_id' => $course->id]);
    }

    $this->actingAs(User::factory()->create(['is_super_admin' => true]));
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    foreach ([ListCourses::class, ListEnrollments::class, ListExams::class] as $page) {
        Livewire::test($page)->assertSee($teacher->name)->assertSee($owner->name)->assertSee($workspace->name);
    }
});
