---
description: "Task list for 043 — teacher isolation inside one academy"
---

# Tasks: عزل المدرسين داخل الأكاديمية الواحدة

**Input**: `specs/043-teacher-isolation/` (plan.md rev 2, research.md R1–R12, data-model.md, contracts/api.md, quickstart.md)

**Tests**: REQUIRED. The spec's SC-002/SC-005/SC-006 and research R11 make the guards part of the feature. Every guard row is a positive control as well as a negative one (research R11).

**Batches**: each phase names its delivery batch (plan.md «Delivery»). Every batch is one PR, green on the full GitHub suite. Locally, run only pint, phpstan and the touched modules' pest suites, once at the end of the batch and never two suites at once.

**Open owner decisions**: tasks marked ⚑Q1 / ⚑Q2 follow the RECOMMENDED answer in plan.md. If the owner chooses the other answer, only those tasks change.

## Format: `[ID] [P?] [Story] Description`

---

## Phase 1: Setup — batch 0 (mechanical rename) + pre-flight audit

**Purpose**: rename the contract with no change in behaviour, so batch A's diff contains behaviour only.

- [ ] T001 Rename the contract and its implementation:
  - `App\Shared\Contracts\AssistantScopeDirectory` → `StaffScopeDirectory`, in `backend/app/Shared/Contracts/StaffScopeDirectory.php`;
  - `EloquentAssistantScopeDirectory` → `EloquentStaffScopeDirectory`, in `backend/app/Modules/Community/Support/EloquentStaffScopeDirectory.php`.

  Keep the binding `scoped()` in `backend/app/Modules/Community/CommunityServiceProvider.php:95`.
- [ ] T002 Update every reference to both classes:
  - 78 app files;
  - `tests/Feature/**/AssistantScopeTest.php`, `MemberRoleFollowsAssignmentTest.php`, `WorkspaceIsolationTest.php`.

  Find them with `grep -rl AssistantScopeDirectory backend/`.
- [ ] T003 [P] Rename the class in the docs:
  - `CLAUDE.md` (the Tenancy and Community headlines);
  - `docs/gotchas/*.md`;
  - `docs/README.md`.

  Find them with `grep -rl AssistantScopeDirectory docs CLAUDE.md`.
- [ ] T004 Batch 0 gate:
  1. Run pint and phpstan.
  2. Run pest on Community, Tenancy, Courses, Assessments and LiveSessions, one suite at a time.
  3. Push the PR «refactor(043): rename the scope directory». The diff must contain no logic change.
- [ ] T005 [P] Write a read-only audit tinker script at `scripts/audit-043-session-course-mismatch.php`. It counts:
  - sessions whose `teacher_profile_id` user differs from their course's would-be teacher;
  - course-less sessions.

  It prints counts only. The user runs it on production with `!` (research R5).

---

## Phase 2: Foundational — batch A (the column, the one resolver, the guards)

**Purpose**: the predicate and the column that every story asks. ⚠️ No story phase starts before this one is merged.

### Column and backfill

- [ ] T006 Create `backend/app/Modules/Courses/Database/Migrations/2026_12_22_000100_add_teacher_user_id_to_courses.php`:
  - column `unsignedBigInteger('teacher_user_id')->nullable()`;
  - FK → `users.id` with no delete action;
  - index `(teacher_user_id, workspace_id)`, given a hand-written name of 64 characters or fewer.

  Leave the column OUT of `$fillable` in `backend/app/Modules/Courses/Models/Course.php`.
- [ ] T007 Create the invokable `backend/app/Modules/Courses/Support/BackfillCourseTeachers.php`. It reproduces `Course::teacherUser()` (`Course.php:409-416`):
  - the creator, when the creator teaches;
  - else the user behind `teacher_profile_id`;
  - else the workspace owner (this covers `created_by` NULL too).

  It reads `DB::table('courses')` with deleted rows included, using `chunkById` over `whereNull('teacher_user_id')`. Call it from a second migration, `2026_12_22_000110_backfill_course_teachers.php`.
- [ ] T008 Add `teacherUserId()` / `teacherUser()` to `backend/app/Modules/Courses/Models/Course.php`. They read the column; NULL means the owner. Leave `creatorTeaches()` / `creatorTeachesClause()` and their readers untouched until T067.
- [ ] T009 Change `backend/app/Modules/Courses/Actions/CreateCourse.php`:
  1. The transaction's first statement takes the creator's `workspace_members` row lock (`UPDATE … SET id = id`).
  2. Re-read the role.
  3. `forceFill(['teacher_user_id' => …])` with the creator. Once batch C has landed, an assistant's linked teacher is used instead (T064).
  4. Call `forgetWorkspace`.
- [ ] T010 [P] Give `backend/database/factories/Modules/Courses/CourseFactory.php` a `teacher_user_id` closure placed after `created_by` (default: the course's `created_by`). Give the course created in `backend/database/seeders/ScenarioSeeder.php:958` the column too.
- [ ] T011 [P] Add `addTeacher(Workspace $ws): array{0: User, 1: Course}` to `backend/tests/Support/WithWorkspace.php`. It returns a `teacher`-pivot member and a course they own.
- [ ] T012 [P] Test the backfill with fixtures in `backend/tests/Feature/Courses/BackfillCourseTeachersTest.php`:
  - a co-teacher course stamped with the owner's profile → the co-teacher;
  - a creator now an assistant → the profile user;
  - a departed creator → today's answer;
  - `created_by` NULL → the owner;
  - a soft-deleted course is filled;
  - a re-run changes nothing;
  - zero NULLs remain (SC-004).

### One resolver

- [ ] T013 In `backend/app/Modules/Community/Support/EloquentStaffScopeDirectory.php`, rewrite `primeScopes(list<int>, int $ws)` as THE only scope computation, at four queries (research R2):
  1. pivot roles joined to `workspaces.owner_user_id`;
  2. live assignments, with `teacher_user_id` once C lands;
  3. `courses` with `teacher_user_id IN …`;
  4. `assistant_scopes`.

  `null` goes to the owner pivot and the super admin only. The `[]→null` mapping survives ONLY for an UNLINKED assistant with no rows (research R12, between A and C).
- [ ] T014 In the same file:
  - `scopedCourseIdsFor()` calls `primeScopes([$id], $ws)`;
  - delete the `[]→null` line at `:127`;
  - in `whoMayActOnStudent()` (`:170-176`), a missing memo entry is a refusal, never `?? null` → allow.
- [ ] T015 Add `forgetWorkspace(int $ws)` to `backend/app/Shared/Contracts/StaffScopeDirectory.php` and its implementation.
- [ ] T016 Add `actsForWholeAcademy(User, int $ws): bool` to the contract and its implementation. It is true for the owner pivot or a super admin, and fails closed. It is never derived from `scopedCourseIdsFor() === null`.
- [ ] T017 Make the student methods cheaper (research R3):
  - `mayActOnStudent()` takes the student's id (no `User::find`);
  - memoise per `(ws, student)`;
  - add `primeStudents(list<int>, int $ws)`;
  - add `EnrollmentDirectory::activeStudentIdsForCourses(int $ws, list<int>)` to the contract and its implementation, and use it in `scopedStudentIdsFor()`.
- [ ] T018 Add the batch form `whoMayActOnCourse(list<int> $userIds, int $ws, ?int $courseId): list<int>` on `primeScopes()`. Use it in:
  - `backend/app/Modules/Courses/Actions/ReportBrokenEmbed.php:262`;
  - `backend/app/Modules/LiveSessions/Actions/CloseClassSession.php:488`.
- [ ] T019 In `backend/app/Modules/Identity/Http/Resources/UserResource.php:369-381`:
  - `is_confined_assistant` = `isAssistantIn() && scopedCourseIdsFor() !== null`;
  - add `acts_for_whole_academy`.

### Sessions: one ownership question

- [ ] T020 Add `mayActOnSession(User, ClassSession)` to the directory:
  - a session with a course → `mayActOnCourse`;
  - a course-less session → `actsForCalendar`;
  - fast path, no query: the course is loaded and its `teacher_user_id` is the user.
- [ ] T021 In `backend/app/Modules/LiveSessions/Support/SchedulableTeachers.php`, `actsForCalendar` is true for any of:
  - the profile's own user;
  - `actsForWholeAcademy`;
  - an assistant linked to that user. Before batch C this means any assistant, as today.

  Delete `CALENDAR_STAFF_ROLES` and the raw role read.
- [ ] T022 Make these doors ask `mayActOnSession`:
  - `ClassSessionPolicy` and the `AsksAssistantScope` trait;
  - `AttendancePolicy.php:78-84`;
  - `MediaAssetPolicy.php:106-107`;
  - `IssuePlaybackGrant.php:422`;
  - `CloseClassSession.php:489`;
  - `ConversationPolicy::withinStaffScope` for session rooms.
- [ ] T023 Enforce the invariant «the calendar's teacher is the course's teacher» in `backend/app/Modules/LiveSessions/Actions/ScheduleClassSession.php` and `DecidePrivateSessionRequest.php`. The owner is exempt as the actor, never as the calendar.
- [ ] T024 Update `HostOwnCalendarTest.php` and the last two tests of `PrivateSessionAcceptTest.php` to the new rule: the calendar teacher, the owner, or the linked assistant.

### 403 → 404

- [ ] T025 Add `backend/app/Shared/Support/StaffScope.php` with `refusal(): Response` returning `denyAsNotFound()`. Replace every `Response::deny('…خارج نطاق عملك')` and `AuthorizationException('…خارج نطاق عملك')` with it. Find them with `grep -rn "خارج نطاق عملك" backend/app`; they include:
  - `CoursePolicy:298`;
  - `CohortPolicy:134`;
  - `CohortTransferRequestPolicy:71`;
  - `AsksAssistantScope:27`;
  - `AttendancePolicy:86`;
  - `ConversationPolicy:664`;
  - the Assessments, Certificates and `UnlockRuleController` sites.
- [ ] T026 In a separate commit, flip the scope tests' `assertForbidden()` → `assertNotFound()`, about 107 assertions. Change only the assertions that exercise a scope refusal.

### Guards (written to fail first)

- [ ] T027 [P] Create `backend/tests/Feature/Tenancy/ColleagueTeacherIsolationTest.php` with a dataset helper:
  - **Actors**: the owner, teacher A and teacher B. A and B are non-owner `teacher` pivots, not super admins, and both hold the permission. Each has a mirror row.
  - **Each row asserts**: the owner is allowed; A is allowed; B gets 404; B is allowed on B's own row; `workspace_id` matches.
  - **Seed rows now**: the course abilities (view, update, delete, publish, manageLessons, deleteLessons). Every story phase adds its own rows.
- [ ] T028 [P] Create `backend/tests/Feature/Architecture/PolicyScopeCoverageTest.php`. It strips comments, then checks:
  - a model-taking method calls the directory, `actsForCalendar` or `actsForWholeAcademy`, directly or through one `$this->` / trait hop;
  - a row-less method names its list test;
  - every other method is in an allowlist with a reason, and the allowlist COUNT is pinned.
- [ ] T029 [P] Create `backend/tests/Feature/Community/StaffScopeEmptyTest.php`. For a teacher with zero courses:
  - `scopedCourseIdsFor() === []`;
  - `mayActOnCourse(null)` is false;
  - `scopedStudentIdsFor() === []`;
  - no students in the members list;
  - `whoMayActOnStudent` excludes them.

  Run the same checks for a custom role that holds the permissions. Add one case where `whoMayActOnStudent` runs first and `mayActOnCourse` after it in the same request.
- [ ] T030 [P] Add four budgets to `backend/tests/Feature/QueryBudgetTest.php`, each with a teacher who has 20 courses, warmed until steady:
  - the host heartbeat;
  - a teacher posting in chat;
  - the members list;
  - the Filament subscriptions table.
- [ ] T031 Amend principle I in `.specify/memory/constitution.md`:
  - add the 4th layer, «مملوك لمدرّس داخل مساحة العمل»;
  - a new course- or student-keyed door asks `StaffScopeDirectory`.
- [ ] T032 Fix the tests that act as a non-owner teacher on a factory course (about 59 files). For each one, give the teacher the course, with `addTeacher()` or by setting `teacher_user_id`. **Never** switch the actor to the owner. List every swapped actor in the PR description.
- [ ] T033 Batch A gate:
  1. Run pint and phpstan.
  2. Run pest per module, one at a time: Courses, Community, LiveSessions, Assessments, Tenancy, Whiteboard, Payments, Identity.
  3. Run mutation proofs 1, 5, 7 and 8 (research R11). Each must turn its named test red; then revert it.
  4. Push.

**Checkpoint**: the wall exists for everything that already asked the directory.

---

## Phase 3: User Story 1 — المدرس يرى كورساته وحدها (P1) — batch A/B 🎯 MVP

**Goal**: a teacher's course lists and doors show only their own courses. The owner filters by teacher.

**Independent Test**: two teachers with one course each (spec US1).

- [ ] T034 [P] [US1] Create `backend/tests/Feature/Courses/CourseListIsolationTest.php`:
  - seed more than `per_page` courses for A, plus one each for B, the owner and NULL;
  - assert A's literal uuids, `meta.total` and `last_page`;
  - the owner sees all of them;
  - `?teacher=` filters the owner's list.
- [ ] T035 [US1] Add the owner-only `?teacher=<uuid>` filter to the SQL path in `backend/app/Modules/Courses/Http/Controllers/CourseController.php`.
  - Add `teacher_user_id` to the course's `toSearchableArray()` in `backend/app/Modules/Courses/Models/Course.php` and to Meilisearch's `filterableAttributes`.
  - Note `search:rebuild-indexes` in the PR.
- [ ] T036 [P] [US1] Add `teacher: {uuid, name}` to `backend/app/Modules/Courses/Http/Resources/CourseResource.php`. Load it eagerly, never with a query per row.
- [ ] T037 [P] [US1] In `frontend/src/app/(app)/(shell)/manage/courses/page.tsx`, add a teacher column and a teacher filter that only the owner sees.

**Checkpoint**: verify US1 with quickstart scenario 1.

---

## Phase 4: User Story 2 — ما يتعلّق بالكورس يتبع صاحبه (P1) — batch B

**Goal**: sessions, exams, assignments, grading, questions, plans, announcements, orders, and everything else keyed to a course follow the course.

**Independent Test**: spec US2, from lists and from direct links.

- [ ] T038 [P] [US2] Add dataset rows to `ColleagueTeacherIsolationTest.php` for:
  - sessions, bookings, private requests, reschedule requests;
  - exams, assignments, submissions, grading, questions;
  - cohorts, plans, announcements, unlock rules, certificates;
  - playback grants, whiteboards;
  - orders, credit transactions.
- [ ] T039 [US2] Give `backend/app/Modules/Assessments/Policies/QuestionPolicy.php` `mayActOnCourse`, through the question's lesson course or an exam of a scoped course. A question with neither is owner-only (⚑Q2).
- [ ] T040 [US2] Scope the orders:
  - `backend/app/Modules/Payments/Policies/OrderPolicy.php::view` and `CreditTransactionPolicy::view`:
    - a course or plan order → its course;
    - a store order → its item's course;
    - anything else → owner-only.
  - `OrderController::index` (`:39-74`) filters the list by the same rule.
- [ ] T041 [US2] Add reference checks, in the Action (constitution II), that answer 404 when the referenced row is outside the actor's scope:
  - `backend/app/Modules/Assessments/Actions/SyncExamItems.php:102-104` — questions;
  - `SaveAssignmentRequest.php:45-46` — lesson, session;
  - `StoreExamRequest.php:29`;
  - `SaveQuestionRequest.php:50` — lesson;
  - cohort ids.
- [ ] T042 [US2] Narrow, with `scopedCourseIdsFor()`, every course-keyed list in the research inventory that is not narrowed yet:
  - grading (`GradingController.php:131`);
  - the question bank;
  - plans;
  - store items;
  - announcements;
  - unlock rules.

  Give each list a test shaped like T034.
- [ ] T043 [P] [US2] Create `backend/tests/Feature/Tenancy/ColleagueRouteWalkTest.php`:
  - walk every authenticated `GET` route outside `/student`, `/public` and `/auth`, with a two-teacher fixture;
  - assert that no uuid of A's appears in B's response;
  - fail on any route that is not in the walk's list.

**Checkpoint**: run mutation proofs 2 and 3.

---

## Phase 5: User Story 3 — الطالب يُرى بعين مدرّسه فقط (P1) — batch B (students) + batch D (conversations)

**Goal**: a student's data, contact details, messages and notifications reach only their teacher, that teacher's assistant, and the owner.

**Independent Test**: spec US3, plus quickstart scenarios 3–4.

### Batch B — student-keyed doors

- [ ] T044 [P] [US3] Add dataset rows for:
  - accommodations, periodic reviews, a one-student freeze;
  - credit balances, subscriptions, enrolments;
  - the attendance register, report cards, guardians, workspace bans.
- [ ] T045 [US3] Add `mayActOnStudent` to these policies under `backend/app/Modules/*/Policies/`:
  - `AccommodationPolicy` (the create path);
  - `PeriodicReviewPolicy`;
  - `FreezePeriodPolicy` (the one-student case);
  - `CreditBalancePolicy`;
  - `SubscriptionPolicy`;
  - `EnrollmentPolicy`;
  - `ModerationActionPolicy`.
- [ ] T046 [US3] In `backend/app/Modules/LiveSessions/Http/Controllers/AttendanceController.php:50-61`, widen the register by the staff scope instead of the bare `can(ATTENDANCE_VIEW)`. Add a dataset case: «colleague holding a seat».
- [ ] T047 [US3] For a scoped reader, filter `backend/app/Modules/Tenancy/Http/Controllers/WorkspaceController.php:81-99` with an enrolment SUBQUERY. The reader sees staff names plus their own students.
- [ ] T048 [US3] Add a course filter to the per-course student lists for a shared student: balances, attendance, grades, report cards and subscriptions (research R3). Call `primeStudents()` before the rows render, both in the list controllers and in `backend/app/Filament/**/SubscriptionResource.php`.

### Batch D — per-teacher private conversations (after batch C)

- [ ] T049 [US3] Create `backend/app/Modules/Community/Database/Migrations/2026_12_29_000100_add_teacher_user_id_to_conversations.php`. Guard every step with `hasColumn` / `hasIndex`, and run them in this order:
  1. Add the column: nullable, no FK delete action, not fillable.
  2. Backfill through the invokable `backend/app/Modules/Community/Support/BackfillConversationTeachers.php`: the student's only teacher by active enrolment, otherwise the owner.
  3. ADD `conversations_ws_student_teacher_unique`.
  4. DROP the old unique.
- [ ] T050 [US3] Make the thread teacher part of starting and finding a thread:
  - `backend/app/Modules/Community/Actions/StartConversation.php`: `forceFill` the teacher; add it to `find()` (`:131-139`);
  - `ReadContactOptions.php:97`: add the teacher to the lookup;
  - `POST /conversations`: require `teacher`, which must be one of the contact options.
- [ ] T051 [US3] Add one private-thread staff predicate: the thread's teacher, an assistant linked to that teacher, or `actsForWholeAcademy`. Ask it in:
  - `ConversationPolicy::teacherSide()` (`:662`);
  - the `ListConversations` query;
  - `PostMessage::staffSideOf()`, read directly from `assistant_assignments WHERE teacher_user_id = ?` plus the owner;
  - `routes/channels.php:53,92`.

  None of these asks `mayActOnStudent` any more.
- [ ] T052 [US3] ⚑Q1 In `backend/app/Modules/Community/Support/ProspectAllowance.php`, `isProspect()` and `epoch()` ask about the THREAD TEACHER's courses, not the whole workspace.
- [ ] T053 [P] [US3] Create `backend/tests/Feature/Community/ColleagueNotificationFanOutTest.php`:
  - a student writes to A: A, A's assistant and the owner are notified; B, who holds `chat.reply`, is not;
  - over HTTP, `/api/broadcasting/auth` refuses B on A's thread;
  - the same holds for the broken-link report, a submitted assignment and a reschedule request.
- [ ] T054 [P] [US3] Create `backend/tests/Feature/Community/BackfillConversationTeachersTest.php`:
  - two threads for one student with two teachers are accepted;
  - a duplicate for the same teacher is refused;
  - a re-run is idempotent;
  - a guard asserts that no private row has a NULL teacher.
- [ ] T055 [US3] Frontend:
  - add a teacher picker in `frontend/src/components/**/ContactTeacherButton.tsx`, `frontend/src/lib/conversations.ts` and `frontend/src/app/(app)/(shell)/enrollments/page.tsx`;
  - show `teacher.name` on the thread list;
  - update `frontend/e2e/messages.spec.ts`.
- [ ] T056 [US3] **The release after D**: add `2027_01_05_000100_rebackfill_conversation_teachers.php`. It re-runs the same invokable, to catch rows written during the deploy window.

**Checkpoint**: run mutation proof 4.

---

## Phase 6: User Story 4 — المساعد يعمل مع مدرس واحد (P1) — batch C

**Goal**: an assistant works for one teacher, and moving them flips their access immediately.

**Independent Test**: spec US4, plus quickstart scenario 5.

- [ ] T057 [US4] Create `backend/app/Modules/Community/Database/Migrations/2026_12_26_000100_add_teacher_user_id_to_assistant_assignments.php`:
  - a nullable column, no FK;
  - index `(teacher_user_id, workspace_id)`;
  - named so it runs AFTER the courses migration.
- [ ] T058 [US4] Create the invokable `backend/app/Modules/Community/Support/BackfillAssistantTeachers.php` (decision 2-ب), covering live and revoked rows, and call it from a migration. It picks the teacher in this order:
  1. the workspace has exactly one distinct `courses.teacher_user_id` → that user;
  2. otherwise, every scope course has the same teacher → that teacher;
  3. otherwise NULL.
- [ ] T059 [P] [US4] Create `backend/tests/Feature/Community/BackfillAssistantTeachersTest.php`:
  - one teaching user;
  - an owner who teaches nothing does not count;
  - all scope courses under one teacher;
  - mixed teachers → NULL;
  - a revoked row;
  - a re-run.
- [ ] T060 [US4] Change `primeScopes()` from the between-A-and-C rule to the linked-teacher rule (research R2 table):
  - linked → the teacher's courses ∩ the scope rows;
  - NULL → `[]`.

  `actsForCalendar` uses the linked teacher.
- [ ] T061 [US4] In `backend/app/Modules/Tenancy/Actions/InviteMember.php` and its request, inviting `assistant-teacher` requires `teacher`, which is stored on acceptance.
- [ ] T062 [US4] Add `backend/app/Modules/Community/Actions/MoveAssistantToTeacher.php` and the route `PUT /manage/assistants/{assignment}/teacher` (owner only; 404 to everyone else). It sets the teacher, deletes the scope rows and calls `forgetWorkspace`.
- [ ] T063 [US4] In `backend/app/Modules/Community/Support/AssistantAppointments.php`, a revived assignment re-checks that its kept teacher still teaches here. If not, the assignment is paused.
- [ ] T064 [US4] `CreateCourse` sets `teacher_user_id` to an assistant's linked teacher (FR-016).
- [ ] T065 [P] [US4] Add dataset rows and a move test, using non-financial abilities only:
  - an assistant linked to A is refused on B's rows;
  - after the move and `app()->forgetScopedInstances()`, they are allowed on B's rows and refused on A's.
- [ ] T066 [US4] Frontend, under `frontend/src/app/(app)/(shell)/manage/assistants/`: a teacher picker on the invite form and a «نقل لمدرس آخر» action.

---

## Phase 7: User Story 5 — كل كورس له صاحب، والمالك ينقله (P2) — batch E

**Goal**: the owner can transfer a course, a departing teacher's courses are handed over, and every reader gives the same answer to «whose course».

**Independent Test**: spec US5, plus quickstart scenario 6.

- [ ] T067 [US5] Switch every reader of `creatorTeaches()` / `primeCreatorTeaches()` / `creatorTeachesClause()` to `teacher_user_id` (`grep -rln "creatorTeaches" backend/app`). The readers include:
  - Marketplace: `ListPublicCourses`, `ShowPublicTeacher`, `RelatedTeachers`;
  - Certificates;
  - Whiteboard `BoardOwnership`;
  - the 4 Notifications listeners.

  Add the index the public teacher page needs, then delete the derivation.
- [ ] T068 [US5] Add the owner-only `backend/app/Modules/Courses/Actions/TransferCourse.php`. Inside one transaction, in order:
  1. Claim the course with `UPDATE … WHERE teacher_user_id <=> ?`; zero rows answers 409.
  2. Bump `schedule_version` on the from-profile.
  3. Refuse with 422 `course_has_live_work` while there are sessions with `ends_at > now` (not cancelled or completed) or pending private/reschedule requests.
  4. Realign `teacher_profile_id`.
  5. Delete the course's scope rows held by other teachers' assistants.
  6. Call `forgetWorkspace`.
  7. Emit `CourseTeacherChanged`.
- [ ] T069 [US5] Add the route `POST /manage/courses/{course}/transfer`, with its controller and request, in `backend/app/Modules/Courses/routes/api.php`.
- [ ] T070 [P] [US5] Create `backend/tests/Feature/Courses/TransferCourseTest.php`:
  - refuses on a future session, on a lesson in progress, and on a pending request;
  - accepts once the session is cancelled;
  - the old teacher loses access immediately;
  - pay for delivered sessions is unchanged;
  - B is answered 404;
  - of two concurrent transfers, one wins and the other gets 409.

  This is mutation proof 6.
- [ ] T071 [US5] Add `backend/app/Modules/Courses/Listeners/HandOverLeaversCourses.php`, listening to `WorkspaceMemberRemoved` and `WorkspaceMemberRoleChanged`, wired in `CoursesServiceProvider::boot()`. Inside the transaction it:
  - takes the member row lock;
  - sets the leaver's courses to NULL with `DB::table`, deleted rows included;
  - pauses the leaver's assistants;
  - leaves the leaver's conversations as they are;
  - calls `forgetWorkspace`.
- [ ] T072 [P] [US5] Create `backend/tests/Feature/Courses/HandOverLeaversCoursesTest.php`:
  - the leaver's courses become owner-only;
  - their future sessions appear in the unassigned list;
  - their assistants are paused;
  - a course created during a demotion is not owned by the person demoted.
- [ ] T073 [US5] FR-009: `NotifyTeacherAssignmentSubmitted.php:17,44` and `NotifyTeacherSessionRescheduleRequested.php:39` follow the course's teacher. Test that after a transfer the old teacher receives nothing.
- [ ] T074 [US5] Frontend: an owner-only «نقل الكورس» dialog on the course page, listing the blocking sessions and requests from the 422.

---

## Phase 8: User Story 6 — ما ليس له صاحب للمالك وحده (P2) — batch B (doors, nav) + batch E (owner lists)

**Goal**: anything that belongs to no course and no calendar is owner-only, and the owner can see it and re-link it.

**Independent Test**: spec US6, plus quickstart scenario 7.

- [ ] T075 [P] [US6] Add dataset rows (owner allowed; A and B get 404) for:
  - rewards, redemptions, shipments, the store;
  - the whole-workspace freeze;
  - grading and unlock defaults (course 0);
  - workspace plans and `all` announcements;
  - course-less exams, assignments and questions;
  - exam-mode windows, articles, certificate designs;
  - concept writes.
- [ ] T076 [US6] Gate these with `actsForWholeAcademy`:
  - `RewardPolicy`, `RedemptionPolicy`, `ShipmentPolicy` and the store policies;
  - `FreezePeriodPolicy` (whole-workspace scope);
  - `GradingSchemePolicy` and the unlock-rule defaults;
  - `ExamModeWindowPolicy:46-64`;
  - `ArticlePolicy:93-110`;
  - `CertificateDesignPolicy`;
  - `ConceptPolicy`, write abilities only; reads stay open (FR-004 amendment).
- [ ] T077 [US6] Unless the actor `actsForWholeAcademy`, creating an exam, assignment, session, announcement (`all` refused), plan or store item requires `course`. Enforce this in the Actions, not only in the requests.
- [ ] T078 [US6] ⚑Q2 In `backend/app/Modules/Assessments/Actions/SaveQuestion.php` (`:102-104`), a question needs a lesson inside the actor's scope unless the actor `actsForWholeAcademy`.
- [ ] T079 [US6] Frontend nav:
  - add an `owner: true` flag in `frontend/src/lib/panel-nav.tsx`, read from `acts_for_whole_academy` on `/auth/me`;
  - set it on rewards, store, freeze, grading-schemes, unlock-rules and plans;
  - add a vitest case in `frontend/src/lib/panel-nav.test.ts`.
- [ ] T080 [US6] Frontend:
  - hide the course-less option from non-owners in `manage/announcements`, `manage/assignments`, `manage/plans`, `manage/store/shipments` and `components/community/AnnouncementForm.tsx`;
  - `exams/new/page.tsx:27` and its test read `!acts_for_whole_academy`.
- [ ] T081 [US6] Batch E: two owner-only endpoints, in the Courses and Assessments modules:
  - `GET /manage/courses/unassigned`: courses with no teacher, or whose teacher no longer teaches here;
  - `GET /manage/ownerless-items`: exams, assignments and questions with no course.
- [ ] T082 [US6] Batch E: `GET /manage/teacher-isolation/summary` returns:
  - the count of courses whose `teacher_user_id <> created_by`;
  - the unassigned courses;
  - the ownerless items;
  - the NAMES of paused assistants (FR-016أ).
- [ ] T083 [US6] Frontend, batch E: an owner page showing the summary, the unassigned courses (with transfer) and the ownerless items (with link-to-course). Add an inbound link to it from the owner's dashboard.

---

## Phase 9: Polish & cross-cutting

- [ ] T084 [P] Document the design:
  - add a teacher-isolation entry to `docs/gotchas/tenancy.md`: one resolver, a positive null, 404, the factory trap;
  - add its headline to `CLAUDE.md`;
  - update the Live-sessions headline about `actsForCalendar`.
- [ ] T085 [P] Grep `frontend/e2e` for every label, menu entry and field this feature changes (the owner-only nav entries, the messages picker), and fix the specs that use them.
- [ ] T086 Run the remaining mutation proofs, so all eight in research R11 are done. Record each red run in the PR of the batch that adds it.
- [ ] T087 Production: after batch A deploys, the user runs the T005 audit and the backfill count check with `!`. Do the same after batch D.
- [ ] T088 Walk quickstart scenarios 1–8 in a local browser on MySQL, using the seeded academy (no `migrate:fresh`).

---

## Dependencies & execution order

- **Phase 1 (batch 0)** → **Phase 2 (batch A)**. This blocks everything else.
- **Batch B** groups US1 (T034–T037), US2, the batch-B part of US3, and the doors and nav of US6 (T075–T080). They can go in any order. They share `ColleagueTeacherIsolationTest.php`, so its rows are appended one after another.
- **Batch C** (US4) needs B.
- **Batch D** (US3 conversations, T049–T055) needs C, because the staff side reads the linked assistants. T056 ships one release after D.
- **Batch E** (US5, T081–T083) needs D. T067 must merge before T068 ships.

## Parallel opportunities

- **Phase 2**: T010, T011, T012 and T027–T030 touch separate files.
- **Within a story**: the [P] dataset rows and test files run beside the policy edits, and policies in different modules are independent.
- **Frontend tasks** (T037, T055, T066, T074, T079, T080, T083) run beside their batch's backend work once the contract is fixed.

## Implementation strategy

- **MVP**: batches 0 + A plus the US1 tasks. A teacher then sees only their own courses, and every door that already asked the directory is closed.
- **Then**: B completes the wall for teachers; C, D and E follow in that order.
- A batch merges only when its full GitHub run is green, and merging deploys it.
