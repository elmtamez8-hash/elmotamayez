<?php

// Spec 043 pre-flight audit (task T001) — READ ONLY: counts per workspace, writes nothing.
// Run on the server:
//   docker cp scripts/audit-043-preflight.php <backend>:/tmp/ && docker exec <backend> php artisan tinker --execute="require '/tmp/audit-043-preflight.php';"
// Any count other than `session_calendar_mismatch` being non-zero means batch A
// changes something a person can see on production: report it before merging.

use Illuminate\Support\Facades\DB;

$granting = ['active', 'completed'];

foreach (DB::table('workspaces')->orderBy('id')->get(['id', 'owner_user_id']) as $ws) {
    $w = (int) $ws->id;
    $owner = (int) $ws->owner_user_id;

    $roles = DB::table('workspace_members')->where('workspace_id', $w)->pluck('role', 'user_id');
    $liveAssistants = DB::table('assistant_assignments')->where('workspace_id', $w)->whereNull('revoked_at')->pluck('assistant_user_id')->map(fn ($id) => (int) $id)->all();

    $teaches = function (?int $userId) use ($roles, $liveAssistants): bool {
        return $userId !== null
            && in_array($roles[$userId] ?? null, ['teacher', 'tenant-owner'], true)
            && ! in_array($userId, $liveAssistants, true);
    };

    $nonOwnerTeachers = $roles->filter(fn ($r, $uid) => $r === 'teacher' && (int) $uid !== $owner)->count();
    $coOwners = $roles->filter(fn ($r, $uid) => $r === 'tenant-owner' && (int) $uid !== $owner)->count();
    // Members on any other role lose every course on deploy (scope []) — list them.
    $otherRoles = $roles->reject(fn ($r) => in_array($r, ['tenant-owner', 'teacher', 'assistant-teacher', 'student'], true))
        ->countBy()->all();

    // Would-be course teacher (data-model rule 1 → 2 → NULL).
    $profileUser = DB::table('teacher_profiles')->where('workspace_id', $w)->pluck('user_id', 'id');
    $courses = DB::table('courses')->where('workspace_id', $w)->get(['id', 'created_by', 'teacher_profile_id', 'deleted_at']);
    $wouldBe = [];
    $byRule = ['creator' => 0, 'profile' => 0, 'none' => 0];
    $creatorGone = 0;
    foreach ($courses as $c) {
        $creator = $c->created_by === null ? null : (int) $c->created_by;
        $pUser = $c->teacher_profile_id === null ? null : (int) ($profileUser[$c->teacher_profile_id] ?? 0);
        if ($c->deleted_at === null && ! $teaches($creator)) {
            $creatorGone++;
        }
        if ($teaches($creator)) {
            $wouldBe[$c->id] = $creator; $byRule['creator']++;
        } elseif ($pUser && $pUser !== $owner && ($roles[$pUser] ?? null) === 'teacher' && ! in_array($pUser, $liveAssistants, true)) {
            $wouldBe[$c->id] = $pUser; $byRule['profile']++;
        } else {
            $wouldBe[$c->id] = null; $byRule['none']++;
        }
    }
    $distinctTeachers = count(array_unique(array_filter($wouldBe, fn ($v) => $v !== null)));

    $courseless = [
        'exams' => DB::table('exams')->where('workspace_id', $w)->whereNull('course_id')->count(),
        'assignments_by_non_owner' => DB::table('assignments')->where('workspace_id', $w)->whereNull('course_id')->where('created_by', '<>', $owner)->count(),
        'questions_orphan' => DB::table('questions')->where('workspace_id', $w)->whereNull('lesson_id')
            ->whereNotExists(fn ($q) => $q->from('exam_items')->whereColumn('exam_items.question_id', 'questions.id'))->count(),
    ];

    $mismatch = 0;
    foreach (DB::table('class_sessions')->where('workspace_id', $w)->whereNotNull('course_id')->get(['course_id', 'teacher_profile_id']) as $s) {
        $calendarUser = (int) ($profileUser[$s->teacher_profile_id] ?? 0);
        $courseTeacher = $wouldBe[$s->course_id] ?? null;
        if ($courseTeacher !== null && $calendarUser !== $courseTeacher) {
            $mismatch++;
        }
    }

    // Students enrolled with two or more would-be teachers.
    $shared = DB::table('enrollments')->where('workspace_id', $w)->whereIn('status', $granting)->get(['student_user_id', 'course_id'])
        ->groupBy('student_user_id')
        ->filter(fn ($rows) => collect($rows)->map(fn ($r) => $wouldBe[$r->course_id] ?? 'owner')->unique()->count() > 1)
        ->count();

    $privateThreads = DB::table('conversations')->where('workspace_id', $w)->where('kind', 'private')->count();

    echo json_encode([
        'workspace' => $w,
        'non_owner_teachers' => $nonOwnerTeachers,
        'co_owners' => $coOwners,
        'other_roles' => $otherRoles,
        'live_assistants' => count($liveAssistants),
        'courses' => $courses->count(),
        'course_teacher_by_rule' => $byRule,
        'distinct_course_teachers' => $distinctTeachers,
        'courses_creator_not_teaching' => $creatorGone,
        'courseless' => $courseless,
        'session_calendar_mismatch' => $mismatch,
        'shared_students' => $shared,
        'private_threads' => $privateThreads,
    ], JSON_UNESCAPED_UNICODE).PHP_EOL;
}

echo "audit: done (read only)".PHP_EOL;
