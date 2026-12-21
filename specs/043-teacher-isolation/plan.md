# Implementation Plan: عزل المدرسين داخل الأكاديمية الواحدة

**Branch**: `043-teacher-isolation` | **Date**: 2026-12-21 | **Spec**: [spec.md](spec.md)

**Input**: Feature specification from `specs/043-teacher-isolation/spec.md`

## Summary

Today a teacher can read and change everything a colleague owns in the same academy. Every policy asks «same workspace + permission + assistant scope», and the assistant scope answers «unrestricted» for everybody who is not an assistant.

The plan does not add a second rule. It does four things:
- It stores the course's teacher as a column (`courses.teacher_user_id`), backfilled from the creator.
- It widens the one predicate the code already asks about 67 times, `AssistantScopeDirectory` → `StaffScopeDirectory`, so that a teacher's scope is their own courses and an assistant's is their linked teacher's courses.
- It closes the dozen doors that never asked any scope.
- It splits private conversations per teacher.

Owner-only becomes the meaning of «unrestricted scope» (R2, R4).

## Technical Context

**Language/Version**: PHP 8.5 (Laravel 13); TypeScript (Next.js 15).

**Primary Dependencies**: spatie/laravel-permission (team mode), Sanctum, Pest, Vitest.

**Storage**: MySQL 8 in production; MySQL locally (Laragon); in-memory SQLite in tests. Three new nullable columns and one unique-index swap (data-model.md).

**Testing**: Pest feature tests per module; a new cross-module isolation dataset and a policy-coverage architecture test (R11); Vitest for the nav flag and the conversation teacher picker.

**Target Platform**: Linux VPS (Docker), browsers.

**Project Type**: Web service + web app (modular monolith).

**Performance Goals**: manage lists within +10% of today (SC-007). The scope is memoised per request and resolves to a short `whereIn` of course ids.

**Constraints**:
- Fail closed for unknown roles.
- A colleague's row is refused with 404; the actor's own course-less create is refused with 422.
- No change to student, guardian, public or settlement behaviour (FR-023–026).
- Batches A and B must be invisible on production. The pre-flight audit confirms that; batch C changes the student's contact flow by design.

**Scale/Scope**:
- 16 Pattern-B policies plus orders and reference fields, and about 27 list endpoints (research R3/R4).
- 4 migrations, plus a second conversation backfill in the next release.
- A mechanical rename across 78 app files, done last (batch E).
- About 59 test files that need a teacher who owns their course, and about 107 `assertForbidden` → `assertNotFound` flips.
- 12–15 frontend screens (R10).

## Constitution Check

| Principle | Status |
|---|---|
| I. عزل المستأجرين | **Extends it.** The principle stops at the workspace boundary. This feature adds a fourth layer, «مملوك لمدرّس داخل مساحة العمل», guarded by the staff scope. The constitution gets an amendment in batch A naming that layer and the rule that a new course- or student-keyed door asks `StaffScopeDirectory`. No new table bypasses `BelongsToWorkspace`. |
| II. Actions own logic | Pass. `TransferCourse`, `MoveAssistantToTeacher` and the backfills are Actions or migrations. Policies only ask. |
| III. Modules via events | Pass. `CourseTeacherChanged` crosses Courses → Community/Notifications. The directory stays a Shared contract, implemented in Community. |
| IV. Green gates | Pass. Pint, PHPStan level 8 and the batch's module suites run locally. GitHub runs the full suite. |
| V. Policy-based authorization | Pass. It is strengthened by `PolicyScopeCoverageTest`. |
| VI. Deliberate public contracts | Pass. contracts/api.md lists every change. Scope refusals move from 403 to 404, which is a deliberate change. |

Re-check after design: no violation. Nothing goes in Complexity Tracking.

## Project Structure

### Documentation (this feature)

```text
specs/043-teacher-isolation/
├── spec.md
├── plan.md            # this file
├── research.md        # R1–R12
├── data-model.md
├── quickstart.md
├── contracts/api.md
└── checklists/requirements.md
```

### Source Code (repository root)

```text
backend/app/Shared/Contracts/StaffScopeDirectory.php          # renamed from AssistantScopeDirectory
backend/app/Modules/Community/Support/EloquentStaffScopeDirectory.php
backend/app/Modules/Courses/
├── Database/Migrations/…_add_teacher_user_id_to_courses.php  # + backfill
├── Models/Course.php                                         # teacherUser() reads the column
├── Actions/TransferCourse.php
├── Events/CourseTeacherChanged.php
└── Support/BackfillCourseTeachers.php                        # invokable, tested with fixtures
backend/app/Modules/Community/
├── Database/Migrations/…_add_teacher_user_id_to_assistant_assignments.php
├── Database/Migrations/…_split_private_conversations_by_teacher.php
├── Actions/MoveAssistantToTeacher.php
└── Actions/PostMessage.php                                   # staffSideOf per teacher
backend/app/Modules/LiveSessions/Support/SchedulableTeachers.php   # reads the directory
backend/app/Modules/*/Policies/*.php                          # Pattern-B doors (R4)
backend/tests/Feature/Tenancy/ColleagueTeacherIsolationTest.php
backend/tests/Feature/Architecture/PolicyScopeCoverageTest.php
backend/tests/Feature/Tenancy/ColleagueListWalkTest.php
backend/tests/Feature/Community/ColleagueNotificationFanOutTest.php
backend/database/factories/Modules/Courses/CourseFactory.php     # teacher_user_id default
backend/tests/Support/WithWorkspace.php                         # addTeacher()
frontend/src/lib/nav*.ts · app/(app)/(shell)/manage/… · messages/ · workspaces/members
```

**Structure Decision**: the existing modular monolith. No new module. The predicate lives where it already lives (Shared contract, Community implementation).

## Delivery

Five batches (research R12). Each one is its own PR and must be green on the full GitHub suite. The pre-flight audit (T005) runs first; it is what confirms that batches A and B are invisible on production. Batch C is visible to students by design (FR-024's exception).

| Batch | Content |
|---|---|
| **A** | Ownership columns on courses and assistants, with backfills · the departure/demotion listener · one resolver, `null` granted positively · `actsForWholeAcademy` · `mayActOnSession` · 404/422 refusal split · guards · factories · constitution 1.3.0 |
| **B** | Pattern-B doors · orders · reference checks · question import · owner-only things · nav flag · members list · per-course student lists · assistant invite/move · list walk · course re-backfill |
| **C** | Per-teacher private conversations · fan-out test |
| **D** | Readers moved to the column · course transfer · owner filters · conversation re-backfill |
| **E** | Mechanical rename to `StaffScopeDirectory` |

## Owner decisions (2026-12-21)

- **Q1 — prospect cap, per teacher.** A prospect toward a teacher has no active enrolment in any of that teacher's courses.
- **Q2 — a bank question needs a lesson.** A teacher's question, created or imported, sits under a lesson of their own course. Existing orphans go to the owner.
- **Q3 — a co-owner.** Every member with the `tenant-owner` pivot acts for the whole academy, exactly like the owner.
- **Q4 — bans stay academy-wide.** A teacher bans only their own student, and the ban silences that student toward every teacher. A per-teacher ban is a later feature.

## Risks

- **The empty-means-unrestricted trap** exists twice (`:127`, `primeScopes` `:244`), plus the `?? null` allow. One resolver replaces all three. Mutation proof 1 pins this.
- **`=== null` readers** meant «not a confined assistant» (`ModerationActionPolicy:128`, `ConversationResource:282`, `UserResource:381`). All of them are found by grep and moved in batch A.
- **Fixtures that hide the wall**: every dataset row is also a positive control. A failing old test is fixed by giving the teacher the course, never by switching to the owner.
- **Deploy windows**: the old code writes NULL teachers between the migration and the container swap. Both columns get a re-run in the next batch, and the conversation re-run resolves collisions.
- **Transfer races**: a conditional UPDATE claims the course, it is serialised with `SessionClash`, and it is refused while there is live work.
- **Student-path fall-through**: a teacher who holds a seat keeps only student powers. There is an explicit dataset case for this.
- **Interim, A → C**: a shared student's single thread is readable by both teachers. Production has no shared students.
- **MySQL**: names stay within 64 characters, every index is ADDed before the old one is DROPped (behind `hasIndex` guards), loops use `chunkById`, and reads use `DB::table` so they include deleted rows.

## Complexity Tracking

None.
