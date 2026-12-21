# Research — 043 عزل المدرسين داخل الأكاديمية الواحدة

All code facts below were read on 2026-12-21 against `origin/main` after #584. The file references are the evidence: re-read one before relying on it.

**Revision 3 (2026-12-21).**
- Revision 2 followed five review agents (security, migrations/concurrency, query cost, architecture, tests).
- Revision 3 follows `/speckit-analyze` and an independent design critique.
- Every CRITICAL claim was re-checked by hand. Owner decisions taken the same day: Q1 to Q4 in plan.md.

## R1 — The ownership key is a USER, stored on the course; NULL means «بلا مدرس»

**Decision**: add `courses.teacher_user_id`. NULL means the course has no teacher, and only the owner (R2) acts on it.

`Course::teacherUser()` answers the owner when the column is NULL. Public pages therefore keep showing what they show today (FR-025).

**Why NULL, and not the owner's id, for «no teacher»**:
- **The owner's own courses stay distinguishable.** With NULL, the owner's unassigned list (US5-2) is simply `IS NULL`.
- **Assistants do not inherit.** An assistant linked to an owner who teaches would otherwise inherit every unclear course.

**Other facts**:
- `teacher_profiles.user_id` is globally UNIQUE, and a profile belongs to one workspace (`Marketplace/.../2026_08_01_000400_create_teacher_profiles_table.php:15,17`). A co-teacher often has none.
- `CourseTeacherProfile::resolve()` falls back to the OWNER's profile. So the profile is not the key, and a profile's user is never taken from that fallback.
- Today the answer is DERIVED on every read, from current membership (`Course.php:409-466`). A list filter needs a column.

**The column is not fillable.** It is an access right, and the precedent for those is a single writer using `forceFill` (`trial_lesson_id`, `cohort_id`, `price_minor`). The writers are:
- `CreateCourse`;
- `TransferCourse`;
- the R9 listener;
- the backfill.

**The column is maintained from its first batch.** The R9 listener ships with the column, in batch A. The column and the live derivation would otherwise disagree from the first departure.

The readers of `creatorTeaches()` / `creatorTeachesClause()` are about 20 files: Marketplace, Certificates, Whiteboard `BoardOwnership` and 4 Notifications listeners. They move to the column in batch D, before `TransferCourse` ships.

`teacher_profile_id` stays as the pricing/listing key, and is realigned on transfer.

## R2 — Widen the scope directory; one resolver; `null` granted positively

**Decision**: the scope methods of `App\Shared\Contracts\AssistantScopeDirectory` answer for every reader. The rename to `StaffScopeDirectory` comes LAST (batch E), as a mechanical PR, so it does not conflict with work in flight. Batch A rewrites the contract's docblock (`:28-33`), which today says «returns true for people who are not assistants».

| Reader in this workspace | `scopedCourseIdsFor()` | `actsForWholeAcademy()` |
|---|---|---|
| `tenant-owner` pivot (the owner **and** any co-owner, owner decision Q3) · super admin | `null` | true |
| a live assistant assignment linked to teacher T. The assignment wins over the pivot role. | T's course ids ∩ scope rows (no rows = all of T's) | false |
| an assignment with no teacher (paused) | `[]` | false |
| `teacher` pivot | own course ids (may be `[]`) | false |
| platform staff with no pivot (the officer `/manage` entries) | `[]` | false |
| `student` pivot, no pivot, any other role | `[]` — fails closed (FR-006) | false |

**The trap exists twice, and one resolver replaces both**:
- `scopedCourseIdsFor()` at `EloquentAssistantScopeDirectory.php:127`;
- `primeScopes()` at `:231-244`.

Both map «not an assistant» or «empty» to `null`. `whoMayActOnStudent()` (`:170-176`) then allows on `?? null`, and all three fill the same memo. The fix: `primeScopes(list<userId>, ws)` becomes the only computation, at four queries:
1. pivot roles;
2. live assignments with `teacher_user_id`;
3. `courses (teacher_user_id IN …, workspace_id = ?)`;
4. `assistant_scopes`.

`scopedCourseIdsFor()` calls it with one id.

**Readers that used `=== null` to mean «not a confined assistant»** move to `actsForWholeAcademy` or `isAssistantIn`. A grep for `scopedCourseIdsFor(...) === null` / `!== null` lists them all, including:
- `ModerationActionPolicy.php:128`, the ban lift;
- `ConversationResource.php:282`;
- `UserResource.php:381`.

`is_confined_assistant` is DELETED. Its only reader, `exams/new/page.tsx:27`, moves to `acts_for_whole_academy`.

**Lists with no context**: about 15 list controllers grant `null` when the workspace context is null (`GradingController:127`, `ClassSessionController:71`, `PlanController:131`). They stay as they are: that branch is the super admin operating globally.

**Memo invalidation**: `forgetWorkspace(int $ws)`. It is called by every writer of either `teacher_user_id` column. The `scoped()` lifetime stays (`CommunityServiceProvider.php:95`). A test that acts twice calls `app()->forgetScopedInstances()` between the steps.

## R3 — «My student» = active enrolment in a course I may act on

The student methods use the widened scope, and their cost is bounded:
- `mayActOnStudent()` takes an id, and memoises per `(ws, student)`.
- `primeStudents(list, ws)` makes one `enrollments … IN` query.
- `EnrollmentDirectory::activeStudentIdsForCourses(ws, list)` replaces the loop of one query per course in:
  - `scopedStudentIdsFor()`;
  - `WorkspaceController.php:81-83`;
  - `ListConversations.php:183-190`.
- The members list filters with an enrolment SUBQUERY.

**A shared student**: these lists filter by course:
- balances;
- attendance;
- grades;
- report cards;
- subscriptions;
- orders;
- progress.

## R4 — Doors that ask no scope today, and owner-only things

**Course-keyed doors** get `mayActOnCourse`. The cases that need a rule:
- **Questions.**
  - *view / include*: the question's lesson course, or an exam of a scoped course.
  - *update / disable / delete*: the lesson course ONLY. B including A's question in B's exam must not let B edit it.
  - A question with neither a lesson nor an exam is owner-only.
- **Orders and credit transactions.** `OrderController::index` (`:39-74`), `OrderPolicy::view` and `CreditTransactionPolicy::view` rest on `ORDERS_VIEW_ALL`, which the teacher holds (`RolePermissionMatrix.php:118`).
  - Course and plan orders follow the course.
  - Store orders follow the item's course.
  - Anything else is owner-only.

**Student-keyed doors** get `mayActOnStudent`:
- accommodations, periodic reviews, the one-student freeze;
- credit balances, subscriptions, enrolments;
- the attendance register: `AttendanceController::index` widens on the bare permission today.

**Workspace bans stay ACADEMY-WIDE** (owner decision Q4). A teacher may still ban only their own student (`mayActOnStudent`, unchanged), and the ban silences that student toward every teacher. A ban scoped to one teacher is a later feature.

**Owner-only things** — `actsForWholeAcademy`:
- rewards, redemptions, shipments, the shop;
- the whole-workspace freeze;
- grading-scheme and unlock-rule defaults (course 0);
- workspace plans and `all` announcements;
- course-less exams, assignments and questions;
- exam-mode windows, articles, certificate designs;
- concept writes. Concept names stay readable to all staff (FR-004).

**Reference fields are doors too.** An Action-level scope check covers:
- `SyncExamItems.php:102-104`;
- `SaveAssignmentRequest.php:45-46`;
- `StoreExamRequest.php:29`;
- `SaveQuestionRequest.php:50`;
- cohort ids.

**Question import** (`ImportQuestions.php`) is a queued job and has no actor today:
- **A lesson is required.** The upload carries a lesson in the uploader's scope, applied to every row (`:170`), unless the uploader `actsForWholeAcademy`.
- **Dedupe is narrowed.** The `content_hash` dedupe (`:205-214`) looks only within the uploader's scope. Today it skips a colleague's question and so reveals that it exists.
- **No concept is created for a teacher.** A missing concept fails the import with a message that names the missing concepts. `Concept::create` (`:317`) is owner-only.

**Two refusal shapes** (FR-007 + US6-1):
- **Someone else's row** (read, change, decide): 404, through one `denyAsNotFound` helper.
- **The actor's own create or move without a course, or with a course outside their scope**: 422, with the message «اختر كورساً من كورساتك». 31 sites carry «خارج نطاق عملك» today.
  - Create/save sites move to 422: `CreateAnnouncement:100`, `SaveGradingScheme:97`, `SavePlan:108`, `RequestPlanChange:85`, `SaveStoreItem:53`, `FreezePeriodPolicy:73`, `UnlockRuleController:125,272`.
  - Row sites move to 404.
  - The `assertForbidden` flips are recounted under that split.

## R5 — Sessions: one ownership question; no forced calendar = course rule

`mayActOnSession(user, session)`:
- a session with a course → `mayActOnCourse`;
- a course-less session → `actsForCalendar`;
- fast path: the course is loaded and its `teacher_user_id` is the user, so no query.

These all ask it:
- `ClassSessionPolicy`;
- `AsksAssistantScope`;
- `AttendancePolicy:78-84`;
- `MediaAssetPolicy:106-107`;
- `IssuePlaybackGrant:422`;
- `CloseClassSession:489`;
- the session rooms in `ConversationPolicy::withinStaffScope`.

`actsForCalendar(actor, profile)` is true for:
- the profile's own user;
- `actsForWholeAcademy`;
- an assistant linked to that user.

`CALENDAR_STAFF_ROLES` is removed, and the role comes from the directory memo. `wasDelivered()` uses the batch form `whoMayActOnCourse(list, ws, ?course)`. So does `ReportBrokenEmbed`.

**No invariant tying the calendar to the course** (revision 3). A teacher with no profile in this academy cannot schedule (`StoreClassSessionRequest.php:170-176`), and the owner puts that course's sessions on the owner's calendar. Forcing calendar = course would leave such a course with no sessions at all. `mayScheduleFor` already stops B from writing to A's calendar. The T005 audit only reports mismatches.

## R6 — One private conversation per (student, teacher)

**Schema**:
- `conversations.teacher_user_id`: nullable in the schema, not fillable, with no FK delete action.
- The new unique key is `conversations_ws_student_teacher_unique (workspace_id, student_user_id, teacher_user_id)`.
- The index swap runs in this order: add the column → backfill → ADD the new unique → DROP the old one. Every step is guarded by `hasIndex` / `hasColumn`.

**For conversations the owner's id, not NULL, marks the owner's thread.** A NULL in a unique key does not bite (`docs/gotchas/database.md`).

**The thread's teacher comes from where the student clicked** (no separate picker; FR-012أ is satisfied by the click):
- `POST /conversations` takes `course` (→ `course.teacher_user_id`, or the owner when it is NULL) or `teacher_profile` (→ that profile's user).
- `ContactTeacherButton` is mounted on `(public)/courses/[slug]` and `(public)/teachers/[slug]` only. The enrolments page passes the course.
- A prospect may write to a teacher whose public course or teacher page they opened.

**Lookups**:
- `StartConversation::find()` (`:131-139`) and `ReadContactOptions.php:97` take the teacher.
- `StartConversation` uses `forceFill`.

**The staff side** is one predicate: the thread's teacher, an assistant linked to that teacher, or `actsForWholeAcademy`. It is asked in:
- `ConversationPolicy::teacherSide()`;
- the `ListConversations` query;
- `PostMessage::staffSideOf()`;
- both broadcast channels (`routes/channels.php:53,92`).

None of these asks `mayActOnStudent` for private threads any more.

**Backfill** (an invokable class): the student's single teacher by active enrolment, otherwise the owner.

**The deploy window**: migrations run before the containers swap (`deploy.sh:200`), so the old code writes rows with a NULL teacher. The re-run ships in the NEXT batch's PR (D) and resolves collisions. When (S, T) already has a thread, the old row goes to the owner. If (S, owner) is also taken, its messages move into the existing thread and the row is hidden. A fixture test covers each case. A test that asserts on an empty database is not a guard.

**Prospect cap (Q1)**: a prospect toward a teacher has no active enrolment in any of that teacher's courses (`ProspectAllowance::isProspect`, `epoch`).

**Interim, A → C**: a shared student's single thread is readable by both teachers through `mayActOnStudent`. Production has no shared students; the gap is stated, not fixed early.

## R7 — An assistant is linked to one teacher (batch A)

**Column**: `assistant_assignments.teacher_user_id`, nullable; NULL means paused. It ships in batch A with its backfill, so no interim rule for unlinked assistants exists.

**Backfill (2-ب)** covers live and revoked rows, and runs after the courses backfill. It picks:
- the workspace's single distinct `courses.teacher_user_id`, when there is exactly one;
- otherwise the single teacher of every scope course;
- otherwise NULL.

**Revival** re-checks that the kept teacher still teaches here; if not, the assignment is paused.

**Batch B adds**:
- the `teacher` field on the invite;
- `PUT /manage/assistants/{assignment}/teacher`;
- the screens.

## R8 — Course transfer (batch D)

`TransferCourse` is owner-only. It runs in one transaction, in this order:
1. **Claim**: `UPDATE courses SET teacher_user_id=? WHERE id=? AND teacher_user_id <=> ?`. If zero rows change, answer 409.
2. **Bump** the from-profile's `schedule_version`.
3. **Refuse** with 422 `course_has_live_work`, listing:
   - sessions with `ends_at > now` that are not cancelled or completed (a lesson in progress counts);
   - pending private-session and reschedule requests.
4. **Realign** `teacher_profile_id`.
5. **Delete** other teachers' assistant scope rows for the course.
6. Call `forgetWorkspace`.
7. Emit `CourseTeacherChanged`.

## R9 — Departure and demotion (batch A)

The listener on `WorkspaceMemberRemoved` / `WorkspaceMemberRoleChanged` runs inside the transaction:
- It takes the member row lock first. `CreateCourse` takes the same lock and re-reads the role.
- It sets the leaver's courses to NULL with `DB::table`, deleted rows included.
- It pauses the leaver's assistants.
- It leaves their conversations alone. The owner reads them, and the student side already closes for writing.
- It calls `forgetWorkspace`.

**Future sessions** stay on the leaver's calendar. They show up through the course's place in the unassigned list.

## R10 — Frontend

**What changes**:
- `/auth/me` gains `acts_for_whole_academy`.
- `panel-nav.tsx` gains `owner: true`.
- The course-less create options are hidden from non-owners in:
  - `manage/announcements`;
  - `manage/assignments`;
  - `manage/plans`;
  - `manage/store/shipments`;
  - `AnnouncementForm.tsx`.
- Owner-only `?course=none` filters on the exam, assignment and question lists replace a separate «ownerless items» page (FR-021).
- The unassigned courses list is a filter on the owner's course list.
- Paused assistants carry a badge on the assistants list (FR-016أ).

**Q2 in the bank**:
- the bank form requires a lesson from a non-owner;
- the import form takes a lesson.

## R11 — Guards that fail on a build with no isolation

**Context**: architecture tests live in `tests/Feature/Architecture/`; `tests/Architecture/` is in no testsuite. Factory defaults make rows that everyone is refused for other reasons. Every guard row is therefore a positive control too.

1. **`ColleagueTeacherIsolationTest`** — for each row:
   - the owner is allowed;
   - A is allowed;
   - B is refused with 404;
   - B is allowed on B's mirror row;
   - `workspace_id` matches.

   Setup: A and B are non-owner `teacher` pivots, not super admins, and both hold the permission. Assistant rows use non-financial abilities. One case covers «B holds a seat in A's course», which grants student powers only.
2. **`PolicyScopeCoverageTest`** — a policy method that takes a model must call:
   - the directory;
   - `actsForCalendar`;
   - or `actsForWholeAcademy`.

   The call may be direct, or one `$this->` / trait hop away. Row-less methods are mapped to their list test in a PHP array inside the test, not in comments. The allowlist count is pinned.
3. **`ColleagueListWalkTest`** — every `GET /manage…` route with no route parameter, found automatically:
   - seeded once;
   - asserts that no ROW uuid of A's appears in B's response (user uuids excluded).

   Row routes belong to guard 1.
4. **Per-list tests** — more than `per_page` rows for A, plus B, the owner, NULL and course-less rows. They assert literal uuids, `meta.total` and `last_page`.
5. **`ColleagueNotificationFanOutTest`** covers a chat message, the broken-link report and a submitted assignment.
   - B holds `chat.reply`.
   - The broadcast channels are tested over HTTP.
6. **Backfills** — invokable classes, each tested with fixtures, including the conversation collision cases.
7. **Empty scope** — a teacher with no courses, a paused assistant, a custom role, and platform staff all get `[]`. A case runs `whoMayActOnStudent`, then `mayActOnCourse`, in the same request.
8. **Query budgets** with 20 courses:
   - the host heartbeat;
   - a teacher posting in chat;
   - the members list;
   - the Filament subscriptions table.

   **SC-007 is measured as query counts**, not milliseconds.

**Factories**: `CourseFactory` gets `teacher_user_id`, and `WithWorkspace::addTeacher()` is added. About 59 test files are fixed by giving the teacher the course, never by switching the actor to the owner.

**Mutation proofs** — eight, each turning a named test red:
1. `[] → null` for teachers;
2. `scope || can`;
3. a dropped list filter;
4. `staffSideOf` returning every holder;
5. `actsForCalendar` accepting any teacher;
6. no live-work refusal on transfer;
7. a factory NULL teacher;
8. a throwaway unscoped policy method.

**Notifications (FR-009)**:
- The reschedule listener already notifies the session's host, so it is unchanged.
- The assignment listener filters its recipient (the author) through `mayActOnCourse` at send time.

## R12 — Delivery

| Batch | Content |
|---|---|
| **A** | Both ownership columns + backfills + the R9 listener · one resolver · `actsForWholeAcademy` · `mayActOnSession` · 404/422 split · `=== null` readers fixed · guards 1, 2, 6, 7, 8 · factories · constitution 1.3.0 |
| **B** | Pattern-B doors · orders · reference checks · question import · owner-only things · nav flag · members · per-course student lists · assistant invite/move + screens · guards 3, 4 · course re-backfill for the deploy window (creator teaches → creator, else stays NULL) |
| **C** | Per-teacher conversations · guard 5 |
| **D** | Readers switched to the column · transfer · owner filters (unassigned, `course=none`) · conversation re-backfill with collision handling |
| **E** | Mechanical rename `AssistantScopeDirectory` → `StaffScopeDirectory` |

**Before batch A, run a pre-flight audit** (T005). It counts:
- non-owner teacher pivots;
- assistant assignments;
- course-less items created by non-owners;
- session/course calendar mismatches;
- courses with no teaching creator.

«Invisible on production» holds only if that audit shows the owner is the only teacher. Batch C is visible to students by design (FR-024's exception).
