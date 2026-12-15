<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Community\Jobs\FanOutAnnouncementJob;
use App\Modules\Community\Models\Announcement;
use App\Modules\Community\Support\AnnouncementAudience;
use App\Modules\Courses\Models\Course;
use App\Modules\Learning\Models\Cohort;
use App\Modules\Learning\Models\CohortMembership;
use App\Modules\Notifications\Actions\DispatchNotification;
use App\Modules\Notifications\Models\Notification;
use App\Modules\Tenancy\Support\Roles;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;

/*
| `FanOutAnnouncementJob` walks the audience fifty at a time and re-dispatches
| itself with the largest id it reached. Every pass used to load the WHOLE
| audience and slice fifty off it in PHP — N/50 passes of N ids each — and the
| cursor was `max()` of a slice that only the enrolment and session lists sorted.
|
| Each pass now asks the directory for its own page (`id > cursor ORDER BY id
| LIMIT 50`). The audience is still re-derived on every pass, so a withdrawal or
| an ended membership still stops the walk (`AnnouncementIdempotencyTest`).
*/

/** @return list<string> the SQL of every audience read on this table */
function fanOutAudienceReads(string $table, callable $work): array
{
    $reads = [];

    DB::listen(function (QueryExecuted $query) use (&$reads, $table): void {
        if (str_starts_with(strtolower($query->sql), 'select')
            && str_contains($query->sql, 'from "'.$table.'"')
            && str_contains($query->sql, '"student_user_id"')) {
            $reads[] = $query->sql;
        }
    });

    $work();

    return $reads;
}

function runFanOut(Announcement $announcement): void
{
    (new FanOutAnnouncementJob((int) $announcement->getKey()))->handle(
        app(AnnouncementAudience::class),
        app(DispatchNotification::class),
    );
}

it('reaches every member of a group past the first page, whatever order they joined in', function (): void {
    [$workspace, $teacher] = $this->createWorkspaceWithOwner();
    $this->setCurrentWorkspace($workspace, $teacher);

    $course = Course::factory()->create(['workspace_id' => $workspace->getKey()]);
    $cohort = Cohort::factory()->create([
        'workspace_id' => $workspace->getKey(),
        'course_id' => $course->getKey(),
        'created_by' => $teacher->getKey(),
    ]);

    // Joined newest account first, so the membership rows run AGAINST the id
    // order the walk's cursor assumes.
    $members = User::factory()->count(55)->create()->sortByDesc(fn (User $u): int => (int) $u->getKey());

    foreach ($members as $member) {
        CohortMembership::query()->create([
            'workspace_id' => $workspace->getKey(),
            'cohort_id' => $cohort->getKey(),
            'course_id' => $course->getKey(),
            'student_user_id' => $member->getKey(),
        ]);
    }

    $announcement = Announcement::factory()->published()->create([
        'workspace_id' => $workspace->getKey(),
        'author_user_id' => $teacher->getKey(),
        'scope' => Announcement::SCOPE_COHORT,
        'scope_id' => $cohort->getKey(),
    ]);

    $reads = fanOutAudienceReads('cohort_memberships', fn () => runFanOut($announcement));

    $told = Notification::query()
        ->where('source_type', Announcement::SOURCE_TYPE)
        ->where('source_id', $announcement->getKey())
        ->pluck('recipient_user_id')
        ->map(fn (mixed $id): int => (int) $id)
        ->sort()
        ->values()
        ->all();

    expect($told)->toBe($members->map(fn (User $u): int => (int) $u->getKey())->sort()->values()->all());

    // Two pages and the empty one that ends the walk — each a page, none the list.
    expect($reads)->toHaveCount(3);

    foreach ($reads as $sql) {
        expect(strtolower($sql))->toContain('limit 50')->toContain('order by');
    }
});

it('reads one page of the workspace\'s students per pass, never the whole list', function (): void {
    [$workspace, $teacher] = $this->createWorkspaceWithOwner();
    $this->setCurrentWorkspace($workspace, $teacher);

    $course = Course::factory()->create(['workspace_id' => $workspace->getKey()]);

    foreach (range(1, 3) as $ignored) {
        $this->createEnrollment($workspace, $course, $this->addWorkspaceMember($workspace, Roles::STUDENT));
    }

    $announcement = Announcement::factory()->published()->create([
        'workspace_id' => $workspace->getKey(),
        'author_user_id' => $teacher->getKey(),
        'scope' => Announcement::SCOPE_ALL,
    ]);

    $reads = fanOutAudienceReads('enrollments', fn () => runFanOut($announcement));

    // The first page and the empty one after it; the second resumes at the cursor.
    expect($reads)->toHaveCount(2)
        ->and(strtolower($reads[1]))->toContain('"student_user_id" >');

    foreach ($reads as $sql) {
        expect(strtolower($sql))->toContain('limit 50');
    }
});
