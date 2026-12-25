<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Assessments\Models\Accommodation;
use App\Modules\Assessments\Models\Assignment;
use App\Modules\Assessments\Models\Exam;
use App\Modules\Assessments\Models\Question;
use App\Modules\Assessments\Models\QuestionImport;
use App\Modules\Assessments\Models\Submission;
use App\Modules\Certificates\Models\Certificate;
use App\Modules\Community\Models\Announcement;
use App\Modules\Community\Models\Conversation;
use App\Modules\Community\Models\Message;
use App\Modules\Community\Models\PeriodicReview;
use App\Modules\Courses\Models\Course;
use App\Modules\Courses\Models\Lesson;
use App\Modules\Learning\Actions\EnrollStudent;
use App\Modules\Learning\Models\Cohort;
use App\Modules\Learning\Models\CohortTransferRequest;
use App\Modules\LiveSessions\Models\ClassSession;
use App\Modules\LiveSessions\Models\FreezePeriod;
use App\Modules\LiveSessions\Models\PrivateSessionRequest;
use App\Modules\Marketplace\Models\TeacherProfile;
use App\Modules\Payments\Models\CreditBalance;
use App\Modules\Payments\Models\Order;
use App\Modules\Payments\Models\Plan;
use App\Modules\Payments\Models\StudentCreditAccount;
use App\Modules\Store\Models\StoreItem;
use App\Modules\Store\Models\StoreOrder;
use App\Modules\Whiteboard\Models\Board;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Symfony\Component\HttpFoundation\StreamedResponse;

/*
| Spec 043 · guard 3 — every list the API serves, found from the route table so a
| list written tomorrow is walked too. Two teachers of one academy own one row of
| each kind; neither may read the other's anywhere, and the owner reads both.
*/

/** @return list<string> every GET route that takes no parameter */
function parameterlessLists(): array
{
    $uris = [];

    foreach (Route::getRoutes()->getRoutes() as $route) {
        $uri = $route->uri();

        if (in_array('GET', $route->methods(), true) && str_starts_with($uri, 'api/v1/') && ! str_contains($uri, '{')
            // The marketplace shows every teacher's public rows to everybody.
            && ! preg_match('#^api/v1/(marketplace|public|signup|platform$|privacy|store/catalogue)#', $uri)) {
            $uris[] = '/'.$uri;
        }
    }

    return array_values(array_unique($uris));
}

/** @return array<string, string> kind => uuid of one row of every kind that hangs off this teacher */
function rowsOfTeacher(int $workspaceId, User $teacher, Course $course): array
{
    $at = ['workspace_id' => $workspaceId];
    $of = [...$at, 'course_id' => $course->getKey()];
    $student = User::factory()->create();
    $profile = TeacherProfile::factory()->create([...$at, 'user_id' => $teacher->getKey()]);
    $enrolment = app(EnrollStudent::class)->handle($course, $student, 'manual');

    $lesson = Lesson::factory()->create($of);
    $assignment = Assignment::factory()->create([...$of, 'status' => 'published', 'published_at' => now(), 'created_by' => $teacher->getKey()]);
    $session = ClassSession::factory()->create([...$of, 'teacher_profile_id' => $profile->getKey(), 'starts_at' => now()->addDay(), 'ends_at' => now()->addDay()->addHour()]);
    $cohort = Cohort::factory()->create([...$of, 'created_by' => $teacher->getKey()]);
    $order = fn (string $kind): Order => Order::query()->create([...$of, 'user_id' => $student->getKey(), 'amount_minor' => 100, 'currency' => 'QAR', 'provider' => 'manual', 'status' => 'under_review', 'kind' => $kind]);
    $item = StoreItem::factory()->create($of);
    $thread = Conversation::factory()->create([...$at, 'student_user_id' => $student->getKey()]);
    $thread->forceFill(['teacher_user_id' => $teacher->getKey()])->save();
    $thread->forceFill(['last_message_id' => Message::factory()->create([...$at, 'conversation_id' => $thread->getKey()])->getKey()])->save();

    return array_map(fn (mixed $row): string => (string) $row->uuid, [
        'course' => $course,
        'lesson' => $lesson,
        'exam' => Exam::factory()->create([...$of, 'status' => 'published']),
        'question' => Question::factory()->create([...$at, 'lesson_id' => $lesson->getKey()]),
        'import' => QuestionImport::factory()->create([...$at, 'uploaded_by' => $teacher->getKey()]),
        'assignment' => $assignment,
        'submission' => Submission::factory()->create([...$at, 'assignment_id' => $assignment->getKey(), 'student_user_id' => $student->getKey(), 'state' => 'submitted', 'submitted_at' => now()]),
        'session' => $session,
        'cohort' => $cohort,
        'transfer' => CohortTransferRequest::factory()->create([...$of, 'student_user_id' => $student->getKey(), 'to_cohort_id' => $cohort->getKey()]),
        'private request' => PrivateSessionRequest::query()->forceCreate([...$of, 'uuid' => (string) Str::uuid(), 'student_user_id' => $student->getKey(), 'teacher_profile_id' => $profile->getKey(), 'starts_at' => now()->addDays(2), 'duration_minutes' => 60, 'status' => 'pending', 'expires_at' => now()->addDay()]),
        'order' => $order('course'),
        'plan' => Plan::factory()->create([...$at, 'coverage_type' => 'course', 'coverage_uuid' => (string) $course->uuid]),
        'store item' => $item,
        'store order' => StoreOrder::factory()->create([...$at, 'store_item_id' => $item->getKey(), 'buyer_user_id' => $student->getKey()]),
        'announcement' => Announcement::factory()->create([...$at, 'scope' => 'course', 'scope_id' => $course->getKey(), 'author_user_id' => $teacher->getKey()]),
        'accommodation' => Accommodation::factory()->create([...$at, 'student_user_id' => $student->getKey()]),
        'review' => PeriodicReview::factory()->create([...$at, 'student_user_id' => $student->getKey(), 'teacher_user_id' => $teacher->getKey()]),
        'freeze' => FreezePeriod::factory()->create([...$at, 'student_user_id' => $student->getKey()]),
        'certificate' => Certificate::query()->create([...$of, 'enrollment_id' => $enrolment->getKey(), 'certificate_number' => 'C-'.Str::random(8), 'verification_code' => Str::random(20), 'student_user_id' => $student->getKey(), 'student_display_name' => 'x', 'issue_reason' => 'course_completed', 'issued_at' => now()]),
        'board' => Board::factory()->create([...$of, 'owner_user_id' => $teacher->getKey()]),
        'conversation' => $thread,
        'student' => $student,
    ]);
}

it('serves no teacher a colleague\'s row on any list, and the owner both', function (): void {
    $this->withoutMiddleware(ThrottleRequests::class);
    [$workspace, $owner] = $this->createWorkspaceWithOwner();
    $this->setCurrentWorkspace($workspace, $owner);
    [$a, $courseA] = $this->addTeacher($workspace, ['status' => 'published']);
    [$b, $courseB] = $this->addTeacher($workspace, ['status' => 'published']);
    $rowsA = rowsOfTeacher((int) $workspace->getKey(), $a, $courseA);
    $rowsB = rowsOfTeacher((int) $workspace->getKey(), $b, $courseB);

    $read = function (User $reader) use ($workspace): array {
        app()->forgetScopedInstances();
        Sanctum::actingAs($reader);
        $this->setCurrentWorkspace($workspace, $reader);
        $bodies = [];

        foreach (parameterlessLists() as $uri) {
            $reply = $this->getJson($uri);
            expect($reply->getStatusCode())->toBeLessThan(429, $uri);
            $bodies[$uri] = $reply->isSuccessful() ? ($reply->baseResponse instanceof StreamedResponse ? $reply->streamedContent() : (string) $reply->getContent()) : '';
        }

        return $bodies;
    };
    $found = function (array $bodies, array $rows): array {
        $seen = [];
        foreach ($bodies as $uri => $body) {
            foreach ($rows as $kind => $uuid) {
                if (str_contains($body, $uuid)) {
                    $seen[$kind][] = $uri;
                }
            }
        }

        return $seen;
    };

    $toA = $read($a);
    $toB = $read($b);
    $toOwner = $read($owner);

    expect($found($toB, $rowsA))->toBe([])->and($found($toA, $rowsB))->toBe([]);

    // The control: the same walk DOES meet these rows for whoever may read them.
    // What is left is served under its course, its homework or its student only.
    $nested = ['submission', 'transfer', 'store order', 'review'];
    expect(array_keys(array_diff_key($rowsB, $found($toB, $rowsB))))->toBe($nested)
        ->and(array_keys(array_diff_key($rowsA + $rowsB, $found($toOwner, $rowsA))))->toBe($nested);
});

it('finds the owner the exams and homework set for no course, and a teacher none', function (): void {
    [$workspace, $owner] = $this->createWorkspaceWithOwner();
    $this->setCurrentWorkspace($workspace, $owner);
    [$a, $course] = $this->addTeacher($workspace);
    $at = ['workspace_id' => $workspace->getKey()];
    $loose = [Exam::factory()->create($at), Assignment::factory()->create($at)];
    Exam::factory()->create([...$at, 'course_id' => $course->getKey()]);
    Assignment::factory()->create([...$at, 'course_id' => $course->getKey()]);

    foreach ([[$owner, 1], [$a, 0]] as [$reader, $count]) {
        app()->forgetScopedInstances();
        Sanctum::actingAs($reader);
        $this->setCurrentWorkspace($workspace, $reader);

        foreach (['/api/v1/exams', '/api/v1/assignments'] as $index => $uri) {
            $rows = collect($this->getJson($uri.'?course=none')->assertOk()->json('data'))->pluck('uuid')->all();
            expect($rows)->toBe($count === 1 ? [(string) $loose[$index]->uuid] : []);
        }
    }
});

it('shows each teacher of a shared student their own half only', function (): void {
    [$workspace, $owner] = $this->createWorkspaceWithOwner();
    $this->setCurrentWorkspace($workspace, $owner);
    [$a, $courseA] = $this->addTeacher($workspace, ['status' => 'published', 'title' => 'ALPHA-COURSE']);
    [$b, $courseB] = $this->addTeacher($workspace, ['status' => 'published', 'title' => 'BETA-COURSE']);
    $shared = User::factory()->create();
    $account = StudentCreditAccount::factory()->create(['user_id' => $shared->getKey()]);

    foreach ([[$a, $courseA], [$b, $courseB]] as [$teacher, $course]) {
        app(EnrollStudent::class)->handle($course, $shared, 'manual');
        $of = ['workspace_id' => $workspace->getKey(), 'course_id' => $course->getKey()];
        CreditBalance::factory()->create([
            ...$of, 'student_credit_account_id' => $account->getKey(), 'student_user_id' => $shared->getKey(), 'remaining_credits' => 3,
        ]);
        $assignment = Assignment::factory()->create([...$of, 'status' => 'published', 'published_at' => now(), 'title' => $course->title.' homework']);
        Submission::factory()->create(['workspace_id' => $workspace->getKey(), 'assignment_id' => $assignment->getKey(), 'student_user_id' => $shared->getKey(), 'state' => 'submitted', 'submitted_at' => now()]);
    }

    $this->withoutMiddleware(ThrottleRequests::class);
    $uris = parameterlessLists();

    foreach (Route::getRoutes()->getRoutes() as $route) {
        if (in_array('GET', $route->methods(), true) && preg_match('#^api/v1/[^{]*\{(student|user|member|studentUuid)\}[^{]*$#', $route->uri())) {
            $uris[] = '/'.preg_replace('/\{\w+\}/', (string) $shared->uuid, $route->uri());
        }
    }

    $seen = ['ALPHA' => [], 'BETA' => []];

    foreach ([[$a, 'BETA', $courseB], [$b, 'ALPHA', $courseA]] as [$reader, $foreign, $course]) {
        app()->forgetScopedInstances();
        Sanctum::actingAs($reader);
        $this->setCurrentWorkspace($workspace, $reader);

        foreach ($uris as $uri) {
            $reply = $this->getJson($uri);
            expect($reply->getStatusCode())->toBeLessThan(429, $uri);

            if ($reply->isSuccessful() && ! $reply->baseResponse instanceof StreamedResponse
                && (str_contains((string) $reply->getContent(), $foreign.'-COURSE') || str_contains((string) $reply->getContent(), (string) $course->uuid))) {
                $seen[$foreign][] = $uri;
            }
        }
    }

    expect($seen)->toBe(['ALPHA' => [], 'BETA' => []]);
});
