# Research — 043 عزل المدرسين داخل الأكاديمية الواحدة

All code facts below were read on 2026-12-21 against `origin/main` after #584. File references are the evidence; re-read before relying on one.

## R1 — The ownership key is a USER, stored on the course

**Decision**: add `courses.teacher_user_id` (nullable FK → users, indexed with `workspace_id`) as the one stored answer to «whose course is this». `Course::teacherUser()` / `teacherUserId()` read it. The creator-teaches derivation (`Course::creatorTeaches()`, `primeCreatorTeaches()`, `creatorTeachesClause()`) survives only inside the backfill and is then retired.

**Rationale**:
- `teacher_profiles.user_id` is globally UNIQUE (`Marketplace/.../2026_08_01_000400_create_teacher_profiles_table.php:17`). A profile exists only after a marketplace application (`SubmitTeacherApplication.php:49`), so a co-teacher often has none.
- `CourseTeacherProfile::resolve()` falls back to the OWNER's profile when the creator has none. Co-teacher courses therefore carry the owner's `teacher_profile_id`, and the profile cannot be the key.
- Today the answer is DERIVED on every read (`Course.php:409-548`). A list filter needs an indexed column, not a per-row derivation.

**Alternatives**:
- `teacher_profile_id` — rejected for the reasons above.
- A `course_teachers` pivot now — rejected: one teacher per course for now (owner, 2026-12-21). The single predicate (R2) is where a pivot would plug in later.

`teacher_profile_id` stays as the PRICING/LISTING key. The backfill and every transfer set it to the owning teacher's profile in this workspace when one exists, and leave it otherwise.

## R2 — Widen the assistant scope directory into the staff scope; do not add a second predicate

**Decision**: `App\Shared\Contracts\AssistantScopeDirectory` is renamed `StaffScopeDirectory`. Its scope methods now answer for every member of the workspace:

| Reader (pivot role) | `scopedCourseIdsFor()` |
|---|---|
| `tenant-owner`, student, platform staff (no pivot) | `null` (unrestricted; students and platform are gated elsewhere) |
| `teacher` | ids of courses with `teacher_user_id = reader` (may be `[]`) |
| `assistant-teacher` linked to teacher T | T's course ids ∩ scope rows (no rows = all of T's) |
| `assistant-teacher` with no teacher (paused) | `[]` |
| any other role | `[]` — fails closed (FR-006) |

`isAssistantIn()` keeps its meaning (it keys the financial wall, `User.php:482`).

**Rationale**:
- About 67 files already ask `mayActOnCourse` / `scopedCourseIdsFor` / `mayActOnStudent` / `scopedStudentIdsFor` / `whoMayActOnStudent`. That includes 27 list sites (inventory, 2026-12-21), most Pattern-A policies, the broken-link fan-out and the chat staff side. Widening the answer closes those doors without touching them.
- `mayActOnCourse(null)` already refuses a confined reader, so a course-less row becomes owner-only for teachers and assistants — exactly FR-004.

**Two traps, both measured**:
- `EloquentAssistantScopeDirectory::scopedCourseIdsFor()` maps an EMPTY result to `null` («no confinement»), at `:127`. For a teacher with no courses, that would read as «everything». The mapping must move to the assistant-scope-rows step only. `[]` then means nothing.
- The directory is a `scoped()` container binding (`CommunityServiceProvider.php:95`) with per-request memo. Keep that lifetime: it is per request in HTTP, and must not leak across queue jobs.

**Alternatives**: a new `TeacherOwnership` contract beside the directory — rejected. Two predicates for one question is the defect this repository has paid for repeatedly (see `RoomRevocation::isHost()`).

## R3 — «Is this student mine» is enrolment in a course I may act on

**Decision**: `mayActOnStudent()` / `scopedStudentIdsFor()` / `whoMayActOnStudent()` use the widened `scopedCourseIdsFor()`. The body is unchanged: an ACTIVE enrolment in a course in the reader's scope.

**Rationale**: this already holds for confined assistants (`EloquentAssistantScopeDirectory.php:67/130`) and matches the constitution's «رؤية المدرّس للطالب تمرّ بالتسجيل».

**Per-course data for a shared student** (FR scenario US3-4) — balances, attendance, grades — is filtered by course where the list is keyed by course. A list keyed only by student must add the course filter too; the plan's batch B lists them.

## R4 — Doors that ask no scope today (Pattern B) get one, and workspace-level things become owner-only

**Decision**:
- Course-keyed rows that never asked get `mayActOnCourse`. Example: questions through their lesson's course.
- Student-keyed rows get `mayActOnStudent`: accommodations, periodic reviews, freeze for one student, credit balances, subscriptions, enrolments.
- Workspace-level things ask a new `actsForWholeAcademy(user, workspaceId)`, which is `scopedCourseIdsFor() === null` for a staff member:
  - rewards, redemptions, shipments, shop
  - whole-workspace freeze
  - grading-scheme / unlock-rule defaults (course id 0)
  - workspace plans, `all` announcements
  - course-less exams and assignments
  - concepts (`unique(workspace_id, name)`, shared)

**Rationale**: FR-004 «لا منطقة رمادية». The inventory lists these as Pattern B (`QuestionPolicy`, `ConceptPolicy`, `AccommodationPolicy`, `FreezePeriodPolicy`, `ShipmentPolicy`, `RewardPolicy`, `RedemptionPolicy`, `GradingSchemePolicy`, `PeriodicReviewPolicy`, `CreditBalancePolicy`, `SubscriptionPolicy`, `EnrollmentPolicy`, `ModerationActionPolicy`).

**Concepts**: a teacher reads concepts in order to tag questions. Reading stays workspace-wide (names only, no student data). Creating, renaming and deleting are owner-only. This is a deliberate exception, recorded in the policy.

## R5 — The calendar rule reads the same directory

**Decision**: `SchedulableTeachers::actsForCalendar($actor, $profile)` = the profile's own user, OR `actsForWholeAcademy`, OR an assistant linked to the profile's user. `CALENDAR_STAFF_ROLES` and the role read added in #582/#584 are removed in favour of the directory. `CloseClassSession::wasDelivered()` counts stays of users for whom `actsForCalendar` holds.

**Course-less session**: `ClassSessionPolicy` asks `actsForCalendar` when `course_id` is null (FR-003), instead of refusing every scoped reader.

## R6 — One private conversation per (student, teacher)

**Decision**:
- Add `conversations.teacher_user_id` (nullable; set only for `kind = private`).
- Replace `unique(workspace_id, student_user_id)` with `unique(workspace_id, student_user_id, teacher_user_id)`.
- **Backfill**: the student's only teacher by active enrolment, else the academy owner.
- `POST /conversations` takes `teacher` (uuid). `contact-options` returns the student's teachers.
- The staff side of a private thread is the teacher, their linked assistants, and the owner (`PostMessage::staffSideOf()`).
- Prospect threads already target a listed teacher: that teacher becomes `teacher_user_id`.

**Rationale**:
- Owner decision 1-أ.
- MySQL treats NULLs as distinct in a unique index, so public rooms (student null) are unaffected. The same reasoning is already written at `create_conversations_table.php:51`.
- The epoch, prospect cap and `UPDATE conversations SET id = id` gate are per THREAD, so they carry over per teacher.

**Gotcha to respect**: dropping a unique index on MySQL must happen in its own statement before the new one (`docs/gotchas/database.md` — «Dropping a column drops its index FIRST»).

## R7 — An assistant is linked to one teacher

**Decision**:
- Add `assistant_assignments.teacher_user_id` (nullable; null = paused when the academy has more than one teacher).
- The invite carries `teacher`. A new `PUT /manage/assistants/{assignment}/teacher` moves the assistant and deletes their scope rows.
- **Backfill (decision 2-ب)**: an academy with one teacher-or-owner who teaches links the assistant to that person. Otherwise, the teacher who owns EVERY course in the assistant's scope rows. Otherwise null.
- `AssistantAppointments` (role change / removal) keeps `teacher_user_id` when it revives an assignment.

**Rationale**: `invited_by_user_id` is always the owner (only the owner invites), so it cannot be used to infer the teacher.

## R8 — Course transfer is an owner-only Action that refuses upcoming sessions

**Decision**: `TransferCourse` (Courses module) is owner-only (`actsForWholeAcademy`). It:
- refuses while any non-cancelled session of the course has `starts_at > now` (FR-018), and names them in the refusal;
- sets `teacher_user_id` and realigns `teacher_profile_id`;
- deletes `assistant_scopes` rows for the course whose assignment belongs to another teacher;
- emits `CourseTeacherChanged`.

Exams and assignments follow by `course_id` with no write.

## R9 — Departure and demotion hand courses to the owner

**Decision**: listeners on `WorkspaceMemberRemoved` and `WorkspaceMemberRoleChanged` (Tenancy events, already used by `AssistantAppointments`) set `teacher_user_id = owner` on the leaver's courses, inside the same transaction. Settlement is untouched: units hang off `class_sessions.teacher_profile_id`.

## R10 — The frontend reads one flag

**Decision**: `/auth/me` gains `acts_for_whole_academy` (bool) per current workspace. Its two uses:
- Nav entries for owner-only pages carry `owner: true` and are hidden when it is false.
- `is_confined_assistant`'s use on `exams/new` («كل طلابي») becomes `!acts_for_whole_academy`.

`is_confined_assistant` stays for the financial screens that read it.

## R11 — The guard that fails when a new door forgets

**Decision**, two tests:
1. **`ColleagueTeacherIsolationTest`**: a dataset of every course-owned and student-owned model factory × every policy ability. Teacher B is refused on teacher A's row. It mirrors `WorkspaceIsolationTest`.
2. **`PolicyScopeCoverageTest`**: reads every `*Policy.php` with comments stripped (`docs/gotchas/testing.md`). Every public ability method must call the staff scope directory or `actsForCalendar`, or be listed in an allowlist with a one-line reason. A new policy method that forgets fails the build (SC-002).

**List coverage**: one test per list endpoint, asserting the page count equals what the reader may open (SC-005).

## R12 — Delivery in batches, each one safe on today's production

Every production academy has one teacher (2026-12-21), so each batch changes nothing visible there. That is still not a reason to merge half a wall.

| Batch | Content | Why this order |
|---|---|---|
| A | rename the directory (mechanical) · `courses.teacher_user_id` + backfill + read path · widened scope semantics · `actsForCalendar` on the directory | most doors close at once; everything else builds on the column |
| B | Pattern-B doors · owner-only things · `/auth/me` flag + nav · members list | finishes the wall for teachers |
| C | assistant link (column, backfill, invite, move) | assistants pause only when B already narrows them correctly |
| D | per-teacher conversations | largest data change, isolated module |
| E | course transfer · departure/demotion listeners · owner's «بلا مدرس» list and post-update summary | owner tooling over a finished model |
