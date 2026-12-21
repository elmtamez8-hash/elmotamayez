# Research — 043 عزل المدرسين داخل الأكاديمية الواحدة

All code facts below were read on 2026-12-21 against `origin/main` after #584. File references are the evidence; re-read before relying on one.

**Revision 2 (2026-12-21)** follows five review agents: security, migrations/concurrency, query cost, architecture, test strategy. Every CRITICAL claim was re-checked by hand before it changed this file. What changed is marked ⟲.

## R1 — The ownership key is a USER, stored on the course

**Decision**: add `courses.teacher_user_id` as the one stored answer to «whose course is this». `Course::teacherUser()` / `teacherUserId()` read it.

**Rationale**:
- `teacher_profiles.user_id` is globally UNIQUE (`Marketplace/.../2026_08_01_000400_create_teacher_profiles_table.php:17`). A profile exists only after a marketplace application (`SubmitTeacherApplication.php:49`), so a co-teacher often has none.
- `CourseTeacherProfile::resolve()` falls back to the OWNER's profile when the creator has none. Co-teacher courses therefore carry the owner's `teacher_profile_id`, so the profile cannot be the key.
- Today the answer is DERIVED on every read (`Course.php:409-548`). A list filter needs an indexed column.

⟲ **The derivation is not retired in this feature's first batches.** About 20 reader files use `creatorTeaches()` / `creatorTeachesClause()`: Marketplace `ListPublicCourses`, `ShowPublicTeacher` and `RelatedTeachers`, Certificates, Whiteboard `BoardOwnership`, and 4 Notifications listeners. The backfill writes exactly today's answer (data-model), so the column and the derivation agree until the first transfer. Batch E switches every reader to the column BEFORE `TransferCourse` ships. Doing it earlier gains nothing; doing it later would let a transferred course keep the old teacher on its public page (FR-017, FR-025).

⟲ **The column is NOT fillable.** It is an access right, and the precedent for those is a single writer using `forceFill`: `trial_lesson_id`, `cohort_id`, `price_minor`. Its writers are `CreateCourse`, `TransferCourse`, the R9 listeners and the backfill.

`teacher_profile_id` stays as the PRICING/LISTING key. It is realigned to the owning teacher's profile in this workspace when one exists.

## R2 — Widen the assistant scope directory into the staff scope; one resolver

**Decision**: `App\Shared\Contracts\AssistantScopeDirectory` → `StaffScopeDirectory`. Its scope methods answer for every reader.

⟲ **`null` is granted positively, never by absence** (security M3, architecture C1):

| Reader in this workspace | `scopedCourseIdsFor()` |
|---|---|
| `tenant-owner` pivot · super admin | `null` (no course filter) |
| a live assistant assignment (wins over the pivot role, because `AssistantAppointments` gives custom roles assignments) linked to teacher T | T's course ids ∩ scope rows (no rows = all of T's) |
| assignment with no teacher (paused) | `[]` |
| `teacher` pivot | ids of courses with `teacher_user_id = reader` (may be `[]`) |
| `student` pivot, no pivot, any other role | `[]` — fails closed (FR-006) |

Students are unaffected because every student path decides before the staff scope. The isolation dataset proves this for each student branch it touches.

⟲ **One resolver, a fixed number of queries.** The «empty means unrestricted» trap exists TWICE, not once:
- `scopedCourseIdsFor()` at `EloquentAssistantScopeDirectory.php:127`;
- `primeScopes()` at `:231-244`, which writes `null` for every non-assistant and maps `[]` to `null`.

`whoMayActOnStudent()` (`:170-176`) reads that memo with `?? null` and allows. `primeScopes()` also fills the same `$this->scopes` that `mayActOnCourse` reads, so a chat fan-out that runs first would memoise colleague B as unrestricted for the rest of the request.

Fix: `primeScopes(list<userId>, ws)` becomes the only computation, and `scopedCourseIdsFor()` calls it with one id. It costs four queries whatever the list size:
1. pivot roles, joined to `workspaces.owner_user_id`;
2. live assignments, with `teacher_user_id`;
3. `courses (teacher_user_id IN …, workspace_id = ?)`, deleted rows excluded;
4. `assistant_scopes` for those assignments.

**Memo invalidation** ⟲: the scope now depends on `courses.teacher_user_id`, so `forgetWorkspace(int $ws)` is added. Every writer of either `teacher_user_id` column calls it: `CreateCourse`, `TransferCourse`, the R9 listeners and the assistant move. Otherwise a `CourseResource` built in the same request as a create would answer `can_*` from the stale memo.

**Lifetime**: the `scoped()` binding stays (`CommunityServiceProvider.php:95`). Tests that act twice inside one test (move, then retry) call `app()->forgetScopedInstances()` between steps, the same as a new production request.

`isAssistantIn()` keeps its meaning, because it keys the financial wall (`User.php:482`).

**Alternative**: a new `TeacherOwnership` contract beside the directory. Rejected: two predicates for one question is the defect this repo keeps paying for.

## R3 — «Is this student mine» is enrolment in a course I may act on

**Decision**: the student methods use the widened scope, with one change in cost ⟲:
- `mayActOnStudent()` takes the student's id (no `User::find`).
- A memo per `(workspace, student)` holds the student's active course ids.
- `primeStudents(list<studentId>, ws)` runs one `enrollments WHERE workspace_id=? AND student_user_id IN (…)` query on the existing `(workspace_id, student_user_id)` index. List screens and the Filament subscriptions table call it once before they render rows.
- `EnrollmentDirectory::activeStudentIdsForCourses(ws, list<courseId>)` replaces the loop of one query per course in `scopedStudentIdsFor()` (`:147-151`), `WorkspaceController.php:81-83` and `ListConversations.php:183-190`. The members list filters with an enrolment SUBQUERY, not a materialised `IN` list.

**Per-course data for a shared student** (US3-4): these lists are filtered by course where keyed by course, and get a course filter where keyed only by student:
- balances,
- attendance,
- grades,
- report cards,
- subscriptions,
- orders (R4).

## R4 — Doors that ask no scope today get one; workspace-level things are owner-only

**Course-keyed** rows get `mayActOnCourse`:
- questions, through their lesson's course or an exam of a scoped course;
- ⟲ orders and credit transactions. `OrderController::index` (`:39-74`), `OrderPolicy::view` (`:39-50`) and `CreditTransactionPolicy::view` (`:41-54`) rest on `ORDERS_VIEW_ALL`, which the teacher role holds (`RolePermissionMatrix.php:118`). A course or plan order filters by the course; a store order by the item's course; anything else is owner-only. Receipts are reached only through the order.

**Student-keyed** rows get `mayActOnStudent`:
- accommodations,
- periodic reviews,
- a freeze for one student,
- credit balances,
- subscriptions,
- enrolments,
- workspace bans (already),
- ⟲ the attendance register. `AttendanceController::index` (`:50-61`) widens on `can(ATTENDANCE_VIEW)` after `authorize('view')`, which a seat can pass; it must ask the staff scope instead.

**Owner-only** — the new `actsForWholeAcademy(user, ws)` ⟲ is its own method: the owner pivot or a super admin, failing closed. It is **never** derived from `scopedCourseIdsFor() === null`. It covers:
- rewards, redemptions, shipments, the shop;
- a whole-workspace freeze;
- grading-scheme and unlock-rule defaults (course id 0);
- workspace plans and `all` announcements;
- course-less exams, assignments and questions;
- ⟲ exam-mode windows (`ExamModeWindowPolicy:46-64`; no course, and a window changes withholding for every student);
- ⟲ articles (`ArticlePolicy:93-110`);
- ⟲ certificate designs;
- creating, renaming and deleting concepts.

⟲ **Reference fields are a door too.** `WorkspaceRules::exists` accepts any workspace row. Each of these gets an Action-level check that the named row is within the actor's scope, refused as «غير موجود»:
- `SyncExamItems.php:102-104`: B could attach A's question to B's exam and read its correct key;
- `SaveAssignmentRequest.php:45-46`: raw lesson and session ids;
- `StoreExamRequest.php:29`;
- `SaveQuestionRequest.php:50`: B writing a question onto A's lesson;
- cohort ids.

**Concepts — spec amendment** ⟲: a teacher must read concept names to tag questions. They are names only, with no student data. FR-004 gets one sentence: «أسماء المفاهيم تُقرأ لكل الطاقم، وتعديلها للمالك».

**Question with no lesson and no exam**: see open decision Q2 in plan.md.

## R5 — The calendar rule reads the same directory; course and calendar must agree

**Decision**: `SchedulableTeachers::actsForCalendar($actor, $profile)` is true when any of these holds:
- the actor is the profile's own user;
- `actsForWholeAcademy`;
- the actor is an assistant linked to the profile's user.

`CALENDAR_STAFF_ROLES` and its uncached role read are removed. The role comes from the directory's memo.

`CloseClassSession::wasDelivered()` counts stays of users for whom `actsForCalendar` holds. It gains a batch form, `whoMayActOnCourse(list<userId>, ws, ?courseId)`, built on `primeScopes()`. The same batch replaces the per-recipient loop in `ReportBrokenEmbed.php:262-263`.

⟲ **One session-ownership question, asked everywhere.** `mayActOnSession(user, session)` in the directory:
- a session with a course → `mayActOnCourse`;
- a course-less session → `actsForCalendar`.

`ClassSessionPolicy`, `AsksAssistantScope`, `AttendancePolicy:78-84`, `MediaAssetPolicy:106-107`, `IssuePlaybackGrant:422`, `CloseClassSession:489` and `ConversationPolicy::withinStaffScope` (session rooms) all ask it. Today some of these ask the course and some the calendar, so a course-less session would be allowed by one door and refused by the next.

⟲ **Invariant**: a session's calendar teacher is the course's teacher. `ScheduleClassSession` and `DecidePrivateSessionRequest` refuse a profile whose user is not the course's `teacher_user_id` (the owner is exempt as actor, never as calendar). A read-only audit query before batch A counts the existing rows that break this. They are reported, not rewritten.

**Host fast path**: when the session's course is loaded and `course.teacher_user_id === user`, the answer needs no query. A new host-heartbeat query budget is pinned beside the student one in `QueryBudgetTest`.

## R6 — One private conversation per (student, teacher)

**Decision**:
- `conversations.teacher_user_id`, nullable at the schema level, with NO foreign-key delete action (users are never deleted).
- Unique `(workspace_id, student_user_id, teacher_user_id)`, named by hand: `conversations_ws_student_teacher_unique`. The default name is 65 characters.
- `POST /conversations` takes `teacher`. `contact-options` returns the student's teachers.

⟲ **The NULL hole**: a nullable column in a unique index does not bite (`docs/gotchas/database.md`). A private row with a NULL teacher would let two first messages create two threads. There were three routes to such a row, and each is closed:
1. **Not fillable**: `Conversation::$fillable` does not list the column (`Conversation.php:35-42`). `StartConversation` writes it with `forceFill`.
2. **Deploy window**: `deploy.sh:200` migrates before the containers swap, so the old code writes NULL-teacher rows after the backfill. The same idempotent backfill runs again in a second migration shipped in the FOLLOWING release. A guard test asserts no private conversation has a NULL teacher.
3. **Delete action**: there is no `nullOnDelete`.

⟲ **Index swap order (MySQL DDL cannot roll back)**:
1. add the column;
2. backfill;
3. ADD the new unique;
4. DROP the old one.

Each step is guarded by `hasIndex` / `hasColumn`, so a failed run can re-run. The new key is weaker than the old, so both can coexist. (R6 used to cite the drop-column gotcha, which is about columns, not indexes.)

⟲ **Every lookup takes the teacher**: `StartConversation::find()` (`:131-139`) and `ReadContactOptions.php:97`.

⟲ **The staff side of a private thread is one predicate**: the thread's `teacher_user_id` is the reader, OR an assistant linked to that teacher, OR `actsForWholeAcademy`. It is asked in four places, and none of them uses `mayActOnStudent` for private threads any more:
- `ConversationPolicy::teacherSide()` (`:662`);
- the `ListConversations` query;
- `PostMessage::staffSideOf()`, read directly from `assistant_assignments WHERE teacher_user_id = ?` plus the owner;
- both broadcast channels (`routes/channels.php:53,92`, through Gate `view`).

**Backfill**: the student's single teacher among their active enrolments, else the owner.

**Prospect cap**: see open decision Q1 in plan.md. `ProspectAllowance::isProspect()` (`:57`) and the epoch (`:67`) ask about the WHOLE workspace today.

## R7 — An assistant is linked to one teacher

**Decision**:
- `assistant_assignments.teacher_user_id` (nullable; null = paused).
- The invite carries `teacher`.
- `PUT /manage/assistants/{assignment}/teacher` moves the assistant, deletes their scope rows and calls `forgetWorkspace`.

**Backfill (decision 2-ب)** ⟲ makes three things precise:
- **«One teaching user»** is the distinct `courses.teacher_user_id` values in the workspace, so it is the people who teach. An owner who teaches nothing does not count.
- **Revoked assignments** are backfilled too, because a revived assignment keeps the column.
- **Order**: the migration is named after the courses one, because it reads `courses.teacher_user_id`.

**Revival**: `AssistantAppointments` re-checks that the kept teacher still teaches here. If they do not, the assignment is paused.

## R8 — Course transfer: owner-only, claimed first, refuses live work

**Decision**: `TransferCourse` ⟲ runs inside one transaction whose first statement is the claim:

`UPDATE courses SET teacher_user_id = ? WHERE id = ? AND teacher_user_id <=> ?`

Zero rows means a concurrent change, answered as 409. The transaction also bumps the from-profile's `schedule_version`, which serialises it against `SessionClash`. Only then does it count what blocks the transfer:
- sessions with `ends_at > now` that are not cancelled or completed. A lesson in progress counts, so the check is not `starts_at > now`.
- ⟲ pending private-session requests and reschedule requests on the course. They carry the OLD profile (`RequestPrivateSession.php:141,243`), so after a transfer the old teacher could still accept one. They are listed in the refusal like sessions.

After that it realigns `teacher_profile_id`, deletes assistant scope rows of other teachers' assistants for the course, calls `forgetWorkspace` and emits `CourseTeacherChanged`.

## R9 — Departure and demotion

**Decision**: the listeners on `WorkspaceMemberRemoved` / `WorkspaceMemberRoleChanged` run inside the transaction ⟲ and do the following:
- Take the `workspace_members` row lock first (`UPDATE … SET id = id`). `CreateCourse` takes the same lock and re-reads the creator's role, so a course created during a demotion cannot end up owned by the demoted person.
- Set the leaver's courses to NULL, deleted rows included, using `DB::table`. NULL means «بلا مدرس», which only the owner acts on (data-model). Future sessions stay on the leaver's calendar and appear in the owner's unassigned list; the owner cancels them or transfers after.
- ⟲ Leave the leaver's private conversations where they are. Moving them to the owner would collide with the unique index wherever the student already has an owner thread, and roll back the whole role change. The owner reads them through `actsForWholeAcademy`. The «departed teacher's chat closes for writing» rule already covers the student side.
- Pause the leaver's assistants (`teacher_user_id` → null).
- Call `forgetWorkspace`.

## R10 — The frontend reads one flag

- `/auth/me` gains `acts_for_whole_academy`, read from `actsForWholeAcademy`.
- ⟲ `is_confined_assistant` is redefined as `isAssistantIn() && scopedCourseIdsFor() !== null`. Otherwise it turns true for every teacher. Its only reader is `exams/new/page.tsx:27`.
- `panel-nav.tsx` gains `owner: true`, next to the existing `officer:` flag.
- ⟲ Realistic count, 12–15 screens:
  - nav;
  - members;
  - messages (`ContactTeacherButton.tsx`, `lib/conversations.ts`, `enrollments/page.tsx`);
  - `exams/new`;
  - assistants (invite and move);
  - courses (filter, transfer, unassigned);
  - the owner summary;
  - the course-less create option in `manage/announcements`, `manage/assignments`, `manage/plans`, `manage/store/shipments` and `AnnouncementForm.tsx`.

## R11 — Guards that fail on a build with no isolation

⟲ The first design was green against a build with no ownership code. Two reasons:
- **The file would never run.** `tests/Architecture/` is in no testsuite (`phpunit.xml:9,12` lists Unit and Feature). Architecture tests live in `tests/Feature/Architecture/`.
- **A refusal-only dataset proves nothing.** The factory defaults make rows that both teachers are refused for other reasons:
  - `CourseFactory` sets `created_by` to the owner;
  - `ClassSessionFactory` uses a stranger's profile and no course;
  - exams, assignments and questions default to no course;
  - students default to enrolled nowhere;
  - several factories hard-code `workspace_id => 1`.

**Guards**:
1. **`tests/Feature/Tenancy/ColleagueTeacherIsolationTest.php`**. Every row is a positive and negative control together:
   - the owner is allowed;
   - A is allowed;
   - B is refused with **404**;
   - B is allowed on B's mirror row, which proves the refusal is not a permission gap;
   - `row->workspace_id` equals the fixture workspace.

   A and B are non-owner `teacher` members, not super admins, and both hold the permission. Assistant rows use non-financial abilities only, because the financial wall would refuse them anyway. One case covers «B also holds a seat in A's course»: B gets student powers only.
2. **`tests/Feature/Architecture/PolicyScopeCoverageTest.php`**. It strips comments and checks each policy method.
   - A method that takes a model must call the directory, `actsForCalendar` or `actsForWholeAcademy`, directly or through one `$this->helper(` / trait hop inside the class.
   - A row-less method (`viewAny`, `create`) must name its list test.
   - Everything else goes in an allowlist with a reason, and the allowlist's COUNT is pinned.

   It proves that the call is present, not that it decides. That half is guard 1's job.
3. **`tests/Feature/Tenancy/ColleagueRouteWalkTest.php`**. Every authenticated `GET` route outside `/student`, `/public` and `/auth` is walked with a two-teacher fixture. It asserts no uuid of A's appears in B's response. A route missing from the walk's list fails the test.
4. **Lists**: seed more than `per_page` rows for A, plus one each for B, the owner, a course-less row and a shared student. Assert the literal uuids, `meta.total` and `last_page`.
5. **Fan-outs**: `ColleagueNotificationFanOutTest`. A student writes to A. A, A's assistant and the owner are notified; B, who HOLDS `chat.reply`, is not. It also covers the broken-link report, a submitted assignment and a reschedule request. The broadcast channels are tested over HTTP (`/api/broadcasting/auth`).
6. **Backfills** are invokable classes tested with fixtures, because `RefreshDatabase` migrates an empty DB and would never exercise them. Cases:
   - a co-teacher course stamped with the owner's profile → C;
   - a departed creator → today's answer;
   - the 2-ب cases;
   - the conversation backfill;
   - a re-run is idempotent;
   - the conversation unique, which runs on the nightly MySQL job.
7. **Empty scope**: for a teacher with zero courses:
   - `scopedCourseIdsFor() === []`;
   - `mayActOnCourse(null)` is false;
   - `scopedStudentIdsFor() === []`;
   - no students in the members list;
   - `whoMayActOnStudent` excludes them.

   The same holds for a paused assistant and for a custom role that holds the permissions.
8. **Query budgets**, each with a teacher who has 20 courses: the host heartbeat, a teacher posting in chat, the members list, the Filament subscriptions table.

**Factories** ⟲: `CourseFactory` gets a `teacher_user_id` closure after `created_by`. `WithWorkspace::addTeacher()` returns a teacher plus one course they own. About 59 test files act as a non-owner teacher on factory courses. Each one is fixed by giving the teacher the course, **never** by switching the actor to the owner. Every actor swap in the batch A diff is reviewed.

**Mutation proofs** required before batch A merges. Each must turn a named test red:
1. restore `[] → null` for teachers;
2. `scope || can` in `QuestionPolicy::update`;
3. drop one list's course filter;
4. `staffSideOf()` returns every `chat.reply` holder;
5. `actsForCalendar` accepts any teacher;
6. delete `TransferCourse`'s live-work refusal;
7. default the factory's `teacher_user_id` to null (the positive controls go red);
8. add a throwaway unscoped policy method.

## R12 — Delivery in batches, each one safe on today's production

Every production academy has one teacher, and production has no assistants (2026-12-21).

| Batch | Content |
|---|---|
| **0** ⟲ | Purely mechanical rename `AssistantScopeDirectory` → `StaffScopeDirectory`: 78 app files, 3 tests, 8 docs files, CLAUDE.md. No behaviour change, so the behaviour diff of A is reviewable on its own. |
| **A** | courses column + backfill + factory + `addTeacher()` · one resolver with positive null · `actsForWholeAcademy` · `mayActOnSession` + invariant · 403→404 for scope refusals · guards 1, 2, 7, 8 · constitution amendment |
| **B** | Pattern-B doors · orders · reference checks · owner-only things · `/auth/me` flag + nav · members list · per-course student lists · guards 3, 4 |
| **C** | Assistant link (column, backfill, invite, move, revival re-check) |
| **D** | Per-teacher conversations: two migrations across two releases · guard 5 |
| **E** | Readers switched to the column · `TransferCourse` · R9 listeners · owner's unassigned list and summary · notification listeners follow the course's teacher (FR-009) |

⟲ **Assistants between A and C**: an assistant with no teacher link keeps today's answer (scope rows, or the whole workspace's courses when it has none). They never get `actsForWholeAcademy`. No production assistant exists, so nothing visible changes. Batch C narrows them.

⟲ **403 → 404**: only 6 of 73 policies use `denyAsNotFound`. The scope refusals `Response::deny('…خارج نطاق عملك')` (about 15 sites) become one shared `StaffScope::refusal()` that returns `denyAsNotFound`. About 107 `assertForbidden` assertions in the scope tests become `assertNotFound`. That flip is reviewed as its own commit inside A.
