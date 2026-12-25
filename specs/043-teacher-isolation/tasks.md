---
description: "Task list for 043 — teacher isolation inside one academy (revision 3)"
---

# Tasks: عزل المدرسين داخل الأكاديمية الواحدة

**Input**: `specs/043-teacher-isolation/` (plan.md, research.md R1–R12 rev 3, data-model.md, contracts/api.md, quickstart.md)

**Tests**: REQUIRED. SC-002, SC-005, SC-006 and research R11 make the guards part of the feature, and every guard row is a positive control as well as a negative one.

**Batches**: five (plan.md «Delivery»), one PR each, each green on the full GitHub suite. Local checks: pint, phpstan and the touched modules' pest suites, once per batch, one suite at a time.

**Owner decisions Q1–Q4** (plan.md) are settled.

## Format: `[ID] [P?] [Story] Description`

---

## Phase 1: Setup — pre-flight

- [ ] T001 Write the read-only tinker script `scripts/audit-043-preflight.php` (research R12). It prints, per workspace, counts only:
  - non-owner `teacher` pivots;
  - assistant assignments;
  - course-less exams, assignments and questions created by non-owners;
  - courses whose creator no longer teaches;
  - sessions whose calendar user differs from their course's would-be teacher.

  The user runs it on production with `!` before batch A merges. If a count other than the last one is non-zero, «invisible on production» is false; report it before merging.

---

## Phase 2: Foundational — batch A (columns, one resolver, guards)

**Purpose**: the predicate and the columns every story asks. ⚠️ Every story phase depends on this one.

### Ownership columns

- [ ] T002 Create `backend/app/Modules/Courses/Database/Migrations/2026_12_22_000100_add_teacher_user_id_to_courses.php`:
  - column: nullable `unsignedBigInteger('teacher_user_id')`;
  - FK → `users.id`, with no delete action;
  - index `(teacher_user_id, workspace_id)`, named by hand, 64 characters or fewer.

  The column is NOT in `Course::$fillable`.
- [ ] T003 Create the invokable `backend/app/Modules/Courses/Support/BackfillCourseTeachers.php` and call it from `2026_12_22_000110_backfill_course_teachers.php`. It sets each course's teacher to the first that applies (data-model):
  1. the creator, if they teach here now;
  2. else the profile's user, if they are a current non-owner teacher (never the owner-fallback profile);
  3. else NULL.

  Read with `DB::table`, include deleted courses, and walk with `chunkById` over `whereNull`.
- [ ] T004 Create `backend/app/Modules/Community/Database/Migrations/2026_12_22_000200_add_teacher_user_id_to_assistant_assignments.php`:
  - column: nullable, no FK;
  - index `(teacher_user_id, workspace_id)`.

  Also create the invokable `backend/app/Modules/Community/Support/BackfillAssistantTeachers.php` (2-ب) and call it from `2026_12_22_000210_backfill_assistant_teachers.php`. It covers live AND revoked assignments, and sets the teacher to the first that applies:
  1. the one distinct non-NULL course teacher in the workspace;
  2. else the one teacher of all the assistant's scope courses;
  3. else NULL.
- [ ] T005 Change `backend/app/Modules/Courses/Models/Course.php`:
  - `teacherUserId()` / `teacherUser()` read the column; NULL answers the owner;
  - leave the `creatorTeaches*` readers untouched until T060.
- [ ] T006 Change `backend/app/Modules/Courses/Actions/CreateCourse.php`:
  1. Its first statement locks the creator's `workspace_members` row (`UPDATE … SET id = id`).
  2. Re-read the role.
  3. Use `forceFill` to set `teacher_user_id`: the creator, or the assistant's linked teacher (FR-016).
  4. Call `forgetWorkspace`.
- [ ] T007 Create `backend/app/Modules/Courses/Listeners/HandOverLeaversCourses.php`, listening to `WorkspaceMemberRemoved` and `WorkspaceMemberRoleChanged`, wired in `CoursesServiceProvider::boot()`. Inside the transaction it:
  - takes the member row lock;
  - sets the leaver's courses to NULL with `DB::table`, deleted rows included;
  - pauses the leaver's assistants;
  - calls `forgetWorkspace`.

  It leaves conversations alone.
- [ ] T008 Make `backend/app/Modules/Community/Support/AssistantAppointments.php` re-check, on revival, that the kept teacher still teaches here; if not, the assignment is paused.
- [ ] T009 [P] Update `backend/database/factories/Modules/Courses/CourseFactory.php` and `backend/database/seeders/ScenarioSeeder.php:958`:
  - `CourseFactory` gets a `teacher_user_id` closure after `created_by`;
  - `ScenarioSeeder` sets the column.

  Also give the assistant-assignment factory a `teacher_user_id`.
- [ ] T010 [P] Add `addTeacher(Workspace $ws): array{0: User, 1: Course}` to `backend/tests/Support/WithWorkspace.php`.
- [ ] T011 [P] Create the fixture tests `backend/tests/Feature/Courses/BackfillCourseTeachersTest.php` and `backend/tests/Feature/Community/BackfillAssistantTeachersTest.php`.
  - Course cases:
    - creator teaches;
    - creator became an assistant;
    - the owner-fallback profile is ignored;
    - a departed creator → NULL;
    - a deleted course;
    - a re-run is idempotent.
  - Assistant cases:
    - a single teacher;
    - an owner who teaches nothing does not count;
    - all scope courses with one teacher;
    - a mix → NULL;
    - a revoked row;
    - a re-run.
- [ ] T012 [P] Create `backend/tests/Feature/Courses/HandOverLeaversCoursesTest.php`:
  - a removal or a demotion → courses NULL and assistants paused;
  - a course created during a demotion is not owned by the demoted person;
  - revival re-check (T008).

### One resolver

- [ ] T013 Rewrite `primeScopes(list<int>, int $ws)` in `backend/app/Modules/Community/Support/EloquentAssistantScopeDirectory.php` as THE only computation, at four queries, following the research R2 table:
  - a `tenant-owner` pivot (Q3) or a super admin → `null`;
  - a linked assistant → the teacher's courses ∩ rows;
  - a paused assistant → `[]`;
  - a teacher → their own courses;
  - platform staff, a student pivot, no pivot, or any other role → `[]`.
- [ ] T014 In the same file:
  - `scopedCourseIdsFor()` calls `primeScopes([$id], $ws)`;
  - delete the `[]→null` line at `:127` and at `:244`;
  - in `whoMayActOnStudent()` (`:170-176`), a missing memo entry is a refusal.
- [ ] T015 In `backend/app/Shared/Contracts/AssistantScopeDirectory.php` and its implementation:
  - add `actsForWholeAcademy(User, int $ws): bool` (a `tenant-owner` pivot or a super admin; fails closed);
  - add `forgetWorkspace(int $ws)`;
  - rewrite the contract docblock (`:28-33`).
- [ ] T016 Make the student methods cheaper (research R3):
  - `mayActOnStudent()` takes an id and has a per-(ws, student) memo;
  - add `primeStudents(list<int>, int $ws)`;
  - add `EnrollmentDirectory::activeStudentIdsForCourses(int $ws, list<int>)`, used by `scopedStudentIdsFor()`.
- [ ] T017 Add `whoMayActOnCourse(list<int>, int $ws, ?int $courseId): list<int>`. Use it in `backend/app/Modules/Courses/Actions/ReportBrokenEmbed.php:262` and `backend/app/Modules/LiveSessions/Actions/CloseClassSession.php:488`.
- [ ] T018 Move every reader that tests `scopedCourseIdsFor(...) === null` / `!== null` to `actsForWholeAcademy` or `isAssistantIn` (find them with grep). They include:
  - `ModerationActionPolicy.php:128`;
  - `ConversationResource.php:282`.

  In `UserResource.php:369-381`: delete `is_confined_assistant` and add `acts_for_whole_academy`. Move `frontend/src/app/(app)/(shell)/exams/new/page.tsx:27` and its test to the new field.

### Sessions

- [ ] T019 Add `mayActOnSession(User, ClassSession)`:
  - a session with a course → `mayActOnCourse`;
  - a course-less session → `actsForCalendar`;
  - fast path: if the course is loaded with the user as its teacher, no query.

  Rebuild `actsForCalendar` in `backend/app/Modules/LiveSessions/Support/SchedulableTeachers.php`. It allows:
  - the profile's own user;
  - `actsForWholeAcademy`;
  - an assistant linked to the profile's user.

  Delete `CALENDAR_STAFF_ROLES`.
- [ ] T020 Make these doors ask `mayActOnSession`:
  - `ClassSessionPolicy`;
  - `AsksAssistantScope`;
  - `AttendancePolicy.php:78-84`;
  - `MediaAssetPolicy.php:106-107`;
  - `IssuePlaybackGrant.php:422`;
  - `CloseClassSession.php:489`;
  - the session rooms in `ConversationPolicy::withinStaffScope`.
- [ ] T021 Update `HostOwnCalendarTest.php` and the last two tests of `PrivateSessionAcceptTest.php` to allow the calendar teacher, the owner and the linked assistant.

### Two refusal shapes

- [ ] T022 Add `backend/app/Shared/Support/StaffScope.php`, with `rowRefusal()` (a `denyAsNotFound` response) and `pickYourCourse()` (a 422 `ValidationException` saying «اختر كورساً من كورساتك»). Then sort all 31 «خارج نطاق عملك» sites (`grep -rn "خارج نطاق عملك" backend/app`):
  - **422 (`pickYourCourse`)**: the create/save sites:
    - `CreateAnnouncement:100`;
    - `SaveGradingScheme:97`;
    - `SavePlan:108`;
    - `RequestPlanChange:85`;
    - `SaveStoreItem:53`;
    - `FreezePeriodPolicy:73`;
    - `UnlockRuleController:125,272`.
  - **404 (`rowRefusal`)**: every row site.
- [ ] T023 In its own commit, flip the scope tests' assertions to match the split: row refusals `assertForbidden` → `assertNotFound`, and create refusals → `assertUnprocessable`.

### Guards (written to fail first)

- [ ] T024 [P] Create `backend/tests/Feature/Tenancy/ColleagueTeacherIsolationTest.php` with a dataset helper.
  - **Actors**: the owner, teacher A and teacher B. A and B are non-owner `teacher` pivots, not super admins, and hold the permission. Each has a mirror row.
  - **Each row asserts**:
    - the owner is allowed;
    - A is allowed;
    - B gets 404;
    - B is allowed on their own row;
    - `workspace_id` matches.
  - **Rows**:
    - course view, update, delete, publish, manageLessons, deleteLessons;
    - a co-owner (Q3) allowed on everything;
    - B holding a seat in A's course gets student powers only.
- [ ] T025 [P] Create `backend/tests/Feature/Architecture/PolicyScopeCoverageTest.php`:
  - strip comments first;
  - a model-taking method must call the directory, `actsForCalendar` or `actsForWholeAcademy`, directly or through one `$this->`/trait hop;
  - row-less methods map to their list test in a PHP array inside the test;
  - the allowlist count is pinned.
- [ ] T026 [P] Create `backend/tests/Feature/Community/StaffScopeEmptyTest.php`. Cover these readers:
  - a teacher with no courses;
  - a paused assistant;
  - a custom role holding the permissions;
  - platform staff with no pivot.

  Each must get:
  - `scopedCourseIdsFor() === []`;
  - `mayActOnCourse(null)` false;
  - `scopedStudentIdsFor() === []`;
  - excluded by `whoMayActOnStudent`.

  Add one case that runs `whoMayActOnStudent` first and `mayActOnCourse` second in the same request.
- [ ] T027 [P] Add budgets to `backend/tests/Feature/QueryBudgetTest.php`, each with a teacher who has 20 courses, warmed until steady:
  - the host heartbeat;
  - a teacher posting in chat;
  - the members list;
  - the Filament subscriptions table.

  This is how SC-007 is measured.
- [ ] T028 Fix the about 59 tests that act as a non-owner teacher on factory courses: give the teacher the course with `addTeacher()`. **Never** switch the actor to the owner. List every actor swap in the PR description.
- [ ] T029 Amend `.specify/memory/constitution.md`. In the same PR:
  - add a 4th layer to principle I, «مملوك لمدرّس داخل مساحة العمل»: a course- or student-keyed door asks the scope directory;
  - bump the version to **1.3.0** (MINOR) and set «Last Amended»;
  - name batches B–D as the plan for the code that does not comply yet;
  - get the owner's approval in the PR.
- [ ] T030 Batch A gate:
  1. pint;
  2. phpstan;
  3. pest, one module at a time: Courses, Community, LiveSessions, Assessments, Tenancy, Whiteboard, Payments, Identity;
  4. the frontend `exams/new` test;
  5. mutation proofs 1, 5, 7 and 8 (research R11) — each must go red, then revert it.

  Push after all of these pass.

**Checkpoint**: every door that already asked the directory is closed. Assistants work for one teacher.

---

## Phase 3: User Story 1 — المدرس يرى كورساته وحدها (P1) — batch B 🎯 MVP

**Goal**: a teacher's course lists and doors show only their own courses; the owner filters by teacher or «بلا مدرس».

**Independent Test**: spec US1.

- [ ] T031 [P] [US1] Create `backend/tests/Feature/Courses/CourseListIsolationTest.php`:
  - seed more than `per_page` courses for A, plus B, the owner and NULL;
  - assert the literal uuids, `meta.total` and `last_page`;
  - the owner sees all of them;
  - `?teacher=<uuid>` and `?teacher=none` filter the owner's list.
- [ ] T032 [US1] In `backend/app/Modules/Courses/Http/Controllers/CourseController.php`:
  - add the owner-only `?teacher=` filter (uuid or `none`) on the SQL path;
  - add `teacher_user_id` to `toSearchableArray()` and to Meilisearch's `filterableAttributes`;
  - note `search:rebuild-indexes` in the PR.
- [ ] T033 [P] [US1] Add `teacher: {uuid, name} | null` to `backend/app/Modules/Courses/Http/Resources/CourseResource.php`, eager-loaded.
- [ ] T034 [P] [US1] On `frontend/src/app/(app)/(shell)/manage/courses/page.tsx`, add a teacher column and an owner-only filter (by teacher, or «بلا مدرس»).
- [ ] T035 [US1] Create `2026_12_24_000100_rebackfill_course_teachers.php`. It applies rule 1 only («creator teaches now») to the rows still NULL, which catches courses the old code created during A's deploy window.

---

## Phase 4: User Story 2 — ما يتعلّق بالكورس يتبع صاحبه (P1) — batch B

**Goal**: everything keyed to a course follows the course.

**Independent Test**: spec US2.

- [ ] T036 [P] [US2] Add dataset rows for:
  - sessions, bookings, private requests and reschedule requests;
  - exams, assignments, submissions, grading;
  - questions (view, include, update, disable);
  - cohorts, plans, announcements, unlock rules;
  - certificates, playback grants, whiteboards;
  - orders, credit transactions.
- [x] T037 [US2] In `backend/app/Modules/Assessments/Policies/QuestionPolicy.php` (`:49-71`):
  - view and include: the lesson's course, or an exam of a scoped course;
  - update, disable and delete: the lesson's course only;
  - no lesson and no exam: owner-only.
- [x] T038 [US2] Scope orders by course:
  - `backend/app/Modules/Payments/Policies/OrderPolicy.php::view` and `CreditTransactionPolicy::view`:
    - a course or plan order → its course;
    - a store order → its item's course;
    - anything else → owner-only.
  - `OrderController::index` (`:39-74`) filters by the same rule.
- [x] T039 [US2] Add Action-level reference checks that answer 404 when the referenced row is outside the actor's scope:
  - `SyncExamItems.php:102-104`;
  - `SaveAssignmentRequest.php:45-46`;
  - `StoreExamRequest.php:29`;
  - `SaveQuestionRequest.php:50`;
  - cohort ids.
- [x] T040 [US2] Narrow every course-keyed list not yet narrowed:
  - grading (`GradingController.php:131`);
  - the question bank;
  - plans;
  - store items;
  - announcements;
  - unlock rules.

  Give each list a test in T031's shape.
- [x] T041 [P] [US2] Create `backend/tests/Feature/Tenancy/ColleagueListWalkTest.php`:
  - enumerate automatically every `GET /manage…` route that has no route parameter;
  - seed once;
  - assert that no ROW uuid of A's appears in B's response (user uuids are excluded).

**Checkpoint**: mutation proofs 2 and 3.

---

## Phase 5: User Story 3 — الطالب يُرى بعين مدرّسه فقط (P1) — batch B (students) + batch C (conversations)

**Goal**: a student's data, messages and notifications reach only their teacher, that teacher's assistant and the owner.

**Independent Test**: spec US3, plus quickstart scenarios 3–4.

### Batch B

- [x] T042 [P] [US3] Add dataset rows for:
  - accommodations, periodic reviews, the one-student freeze;
  - credit balances, subscriptions, enrolments;
  - the attendance register, report cards, guardians, progress;
  - workspace bans: placed only on one's own student, academy-wide (Q4).
- [ ] T043 [US3] Add `mayActOnStudent` to these policies (under `backend/app/Modules/*/Policies/`):
  - `AccommodationPolicy` (create path);
  - `PeriodicReviewPolicy`;
  - `FreezePeriodPolicy` (one student);
  - `CreditBalancePolicy`;
  - `SubscriptionPolicy`;
  - `EnrollmentPolicy`.
- [ ] T044 [US3] In `backend/app/Modules/LiveSessions/Http/Controllers/AttendanceController.php:50-61`, widen by the staff scope instead of the bare permission. Add a dataset case for a colleague who holds a seat.
- [ ] T045 [US3] In `backend/app/Modules/Tenancy/Http/Controllers/WorkspaceController.php:81-99`, give scoped readers staff names plus their own students, via an enrolment SUBQUERY.
- [x] T046 (the walk proves a shared student shows each teacher their own half; the extra filter was dropped) [US3] Add a course filter to each per-course student list for a shared student: balances, attendance, grades, report cards, subscriptions and progress. Call `primeStudents()` before the rows render, in the controllers and in `backend/app/Filament/**/SubscriptionResource.php`.

### Batch C — per-teacher private conversations

- [x] T047 [US3] Create `backend/app/Modules/Community/Database/Migrations/2026_12_29_000100_add_teacher_user_id_to_conversations.php`, every step guarded by `hasColumn`/`hasIndex`:
  1. Add the column: nullable, no FK delete action, not fillable.
  2. Backfill it through the invokable `backend/app/Modules/Community/Support/BackfillConversationTeachers.php`: the only teacher, else the owner.
  3. ADD `conversations_ws_student_teacher_unique`.
  4. DROP the old unique index.
- [x] T048 [US3] Change `backend/app/Modules/Community/Actions/StartConversation.php`:
  - `forceFill` the teacher;
  - `find()` (`:131-139`) and `ReadContactOptions.php:97` take the teacher;
  - `POST /conversations` takes `course` or `teacher_profile`, and the teacher is derived from it (research R6).
- [x] T049 [US3] Add one private-thread staff predicate: the thread's teacher, their linked assistant, or `actsForWholeAcademy`. Use it in:
  - `ConversationPolicy::teacherSide()` (`:662`);
  - the `ListConversations` query;
  - `PostMessage::staffSideOf()`;
  - `routes/channels.php:53,92`.
- [x] T050 [US3] Q1: `ProspectAllowance::isProspect()` and `epoch()` (`backend/app/Modules/Community/Support/ProspectAllowance.php`) ask about the thread teacher's courses.
- [x] T051 [P] [US3] Create `backend/tests/Feature/Community/ColleagueNotificationFanOutTest.php`:
  - a student writes to A: A, A's assistant and the owner are notified; B, who holds `chat.reply`, is not;
  - `/api/broadcasting/auth` refuses B on A's thread, tested over HTTP;
  - broken-link report;
  - submitted assignment.
- [x] T052 [P] [US3] Create `backend/tests/Feature/Community/BackfillConversationTeachersTest.php`:
  - two threads for one student with two teachers are accepted;
  - a same-teacher duplicate is refused;
  - a re-run is idempotent.
- [x] T053 [US3] Frontend: `ContactTeacherButton.tsx` sends `course` or `teacher_profile` from its page, and `enrollments/page.tsx` sends the course. The thread list shows `teacher.name`. Update `frontend/e2e/messages.spec.ts`.

**Checkpoint**: mutation proof 4.

---

## Phase 6: User Story 4 — المساعد يعمل مع مدرس واحد (P1) — batch B (link already in A)

**Goal**: the owner invites an assistant for a teacher and moves them; access flips at once.

**Independent Test**: spec US4, plus quickstart scenario 5.

- [x] T054 [US4] In `backend/app/Modules/Tenancy/Actions/InviteMember.php` and its request, inviting `assistant-teacher` requires `teacher` (a user uuid of someone who teaches here). It is stored on acceptance.
- [x] T055 [US4] Add `backend/app/Modules/Community/Actions/MoveAssistantToTeacher.php` and `PUT /manage/assistants/{assignment}/teacher`, owner only (404 to everyone else). The action sets the teacher, deletes the scope rows and calls `forgetWorkspace`. The assistants list returns `teacher` (null = paused).
- [x] T056 [P] [US4] Add dataset rows on non-financial abilities, plus a move test: an assistant of A is refused on B's row; after the move and `app()->forgetScopedInstances()`, they are allowed on B's row and refused on A's.
- [x] T057 [US4] Frontend, in `frontend/src/app/(app)/(shell)/manage/assistants/`:
  - a teacher picker on the invite;
  - a «نقل لمدرس آخر» action;
  - a «بلا مدرس» badge (FR-016أ).

---

## Phase 7: User Story 5 — كل كورس له صاحب، والمالك ينقله (P2) — batch D

**Goal**: transfer by the owner, and one answer to «whose course» everywhere.

**Independent Test**: spec US5, plus quickstart scenario 6.

- [x] T058 [US5] Switch every reader of `creatorTeaches()`, `primeCreatorTeaches()` and `creatorTeachesClause()` to `teacher_user_id` (find them with `grep -rln creatorTeaches backend/app`). The readers include:
  - Marketplace;
  - Certificates;
  - Whiteboard `BoardOwnership`;
  - the 4 Notifications listeners.

  Add the index the public teacher page needs, then delete the derivation.
- [x] T059 [US5] Add the owner-only Action `backend/app/Modules/Courses/Actions/TransferCourse.php`. In one transaction, in this order:
  1. Claim the course with `UPDATE … WHERE teacher_user_id <=> ?`. If no row changes, answer 409.
  2. Bump `schedule_version`.
  3. Refuse with 422 `course_has_live_work` while there are sessions with `ends_at > now` (not cancelled or completed) or pending private/reschedule requests.
  4. Realign `teacher_profile_id`.
  5. Keep other teachers' assistants' scope rows: the directory intersects them with their teacher's courses, and deleting an assistant's last row would open every course of that teacher.
  6. Call `forgetWorkspace`.
  7. Emit `CourseTeacherChanged`.

  Add the route `POST /manage/courses/{course}/transfer`.
- [x] T060 [P] [US5] Create `backend/tests/Feature/Courses/TransferCourseTest.php`:
  - refused for a future session;
  - refused for a lesson in progress;
  - refused for a pending request;
  - accepted after cancellation;
  - the old teacher loses access immediately;
  - delivered pay is unchanged;
  - B gets 404;
  - of two concurrent transfers, one wins and the other gets 409.

  This is mutation proof 6.
- [x] T061 [US5] Make `NotifyTeacherAssignmentSubmitted.php:17,44` filter the author through `mayActOnCourse` when sending. After a transfer, the old teacher receives nothing.
- [x] T062 [US5] Create `2027_01_05_000100_rebackfill_conversation_teachers.php`. It re-runs the conversation backfill with collision handling (research R6):
  - (S, T) is taken → move the row to the owner;
  - (S, owner) is taken too → merge its messages into the existing thread and hide the row.

  Add fixture cases to T052.
- [x] T063 [US5] Frontend: an owner-only «نقل الكورس» dialog on the course page. It lists the blocking sessions and requests from the 422.

---

## Phase 8: User Story 6 — ما ليس له صاحب للمالك وحده (P2) — batch B (doors) + batch D (filters)

**Goal**: anything that belongs to no course and no calendar is owner-only, and the owner can find it.

**Independent Test**: spec US6, plus quickstart scenario 7.

- [x] T064 [P] [US6] Add dataset rows: the owner is allowed, A and B get 404. Cover:
  - rewards, redemptions, shipments, the store;
  - the whole-workspace freeze;
  - course-0 defaults;
  - workspace plans and `all` announcements;
  - course-less exams, assignments and questions;
  - exam-mode windows, articles, certificate designs;
  - concept writes.

  Add 422 cases for a course-less create by a teacher.
- [x] T065 [US6] Gate these with `actsForWholeAcademy`:
  - `RewardPolicy`, `RedemptionPolicy`, `ShipmentPolicy` and the store policies;
  - `FreezePeriodPolicy` (workspace scope);
  - `GradingSchemePolicy` and the unlock defaults;
  - `ExamModeWindowPolicy:46-64`;
  - `ArticlePolicy:93-110`;
  - `CertificateDesignPolicy`;
  - `ConceptPolicy`, write abilities only.
- [x] T066 [US6] In the Actions, require a course on create unless the actor `actsForWholeAcademy` (422 `pickYourCourse`). Applies to exam, assignment, session, announcement, plan and store item.
- [x] T067 [US6] Q2: `backend/app/Modules/Assessments/Actions/SaveQuestion.php` (`:102-104`) requires a lesson in the actor's scope unless they `actsForWholeAcademy`. The bank form under `frontend/src/components/bank/` requires the lesson for non-owners.
- [x] T068 [US6] Q2: `backend/app/Modules/Assessments/Actions/ImportQuestions.php` changes:
  - the upload carries `lesson`, required unless `actsForWholeAcademy`, applied to every row (`:170`);
  - the `content_hash` dedupe (`:205-214`) looks within the uploader's scope only;
  - a missing concept fails the import and names it (`:317`, owner-only `Concept::create`);
  - the queued job carries the uploader's id.

  Update the import form and add tests.
- [x] T069 [US6] Frontend nav: add `owner: true` in `frontend/src/lib/panel-nav.tsx`, read from `acts_for_whole_academy`, on rewards, store, freeze, grading-schemes, unlock-rules and plans. Add a vitest case.
- [x] T070 [US6] Frontend: hide the course-less option for non-owners in:
  - `manage/announcements`;
  - `manage/assignments`;
  - `manage/plans`;
  - `manage/store/shipments`;
  - `components/community/AnnouncementForm.tsx`.
- [x] T071 [US6] Batch D: an owner-only `?course=none` filter on the exams, assignments and questions manage lists (FR-021), with a «بلا كورس» filter chip on each screen.

---

## Phase 9: Polish — batch E and cross-cutting

- [x] T072 (dropped: a rename with no effect) Batch E, mechanical only: rename `AssistantScopeDirectory` → `StaffScopeDirectory` and `EloquentAssistantScopeDirectory` → `EloquentStaffScopeDirectory`. This covers 78 app files, the tests, `docs/` and `CLAUDE.md`. Keep `scoped()` in `CommunityServiceProvider.php:95`. The PR must contain no logic change.
- [x] T073 [P] Docs:
  - in `docs/gotchas/tenancy.md`, add one resolver, positive null, the 404/422 split and the factory trap;
  - add the matching `CLAUDE.md` headline;
  - update the Live-sessions headline about `actsForCalendar`.
- [x] T074 [P] Grep `frontend/e2e` for every changed label, menu entry and field, and fix the specs that use them.
- [x] T075 Run all eight mutation proofs (research R11), and record each red run in the PR of the batch that introduces it.
- [ ] T076 Production: the user runs T001 before batch A, and the backfill count check with `!` after batches A, C and D.
- [ ] T077 Run quickstart scenarios 1–8 in a local browser on MySQL, on the seeded academy (no `migrate:fresh`).

---

## Dependencies & execution order

- **Setup (T001)** → **batch A (Phase 2)**, which blocks everything else.
- **Batch B** comprises:
  - US1 (T031–T035);
  - US2;
  - US3 batch-B part (T042–T046);
  - US4;
  - US6 doors (T064–T070).

  These can go in any order. Rows are appended to `ColleagueTeacherIsolationTest.php` one after another.
- **Batch C** (T047–T053) needs B.
- **Batch D** (US5, T071) needs C, because T062 re-runs C's backfill. T058 merges before T059 ships.
- **Batch E** (T072) comes last.

## Parallel opportunities

- **Phase 2**: T009–T012 and T024–T027 are separate files.
- **Inside a story**: the [P] dataset rows and test files can be written alongside the policy edits, and policies in different modules are independent.
- **Frontend tasks** (T034, T053, T057, T063, T069, T070, T071) run beside their batch's backend once the contract is fixed.

## Implementation strategy

- **MVP**: batch A plus US1 (T031–T035), which gives a teacher their own courses and every door that already asked the directory closed.
- **Then**: B finishes the wall; C, D and E follow in that order.
- A batch merges only when its full GitHub run is green. Merging deploys it.
