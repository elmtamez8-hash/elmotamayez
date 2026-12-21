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
- Refusals are 404.
- No change to student, guardian, public or settlement behaviour (FR-023–026).
- Production academies each hold one teacher today, so every batch must be invisible there.

**Scale/Scope**:
- 16 Pattern-B policies plus orders and reference fields, and about 27 list endpoints (research R3/R4).
- 4 migrations, plus a second conversation backfill in the next release.
- A mechanical rename across 78 app files.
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
backend/tests/Feature/Tenancy/ColleagueRouteWalkTest.php
backend/tests/Feature/Community/ColleagueNotificationFanOutTest.php
backend/database/factories/Modules/Courses/CourseFactory.php     # teacher_user_id default
backend/tests/Support/WithWorkspace.php                         # addTeacher()
frontend/src/lib/nav*.ts · app/(app)/(shell)/manage/… · messages/ · workspaces/members
```

**Structure Decision**: the existing modular monolith. No new module. The predicate lives where it already lives (Shared contract, Community implementation).

## Delivery

Six batches (research R12). Each one is its own PR, green on the full GitHub suite, and invisible on today's production (one teacher per academy, no assistants):

| Batch | Content |
|---|---|
| **0** | Mechanical rename to `StaffScopeDirectory`. No behaviour change. |
| **A** | `courses.teacher_user_id` + backfill + factory + `addTeacher()` · one resolver, `null` granted positively · `actsForWholeAcademy` · `mayActOnSession` + course/calendar invariant · scope refusals → 404 · isolation dataset, coverage test, empty-scope and query-budget tests · constitution amendment |
| **B** | Pattern-B doors · orders · reference checks · owner-only things · `/auth/me` flag + nav · members list · per-course student lists · route walk · list tests |
| **C** | Assistant ↔ teacher link |
| **D** | Per-teacher private conversations, with the second backfill in the following release · fan-out test |
| **E** | Readers switched to the column · course transfer · departure/demotion · owner's unassigned/ownerless lists and summary · notification listeners follow the course's teacher |

## Open owner decisions (asked before batch B/D tasks are final)

- **Q1 — prospect cap per teacher.** Today a «prospect» means enrolled nowhere in the academy, and the cap is counted per thread.
  - Recommended: a prospect *toward a teacher* is a student with no active enrolment in any of THAT teacher's courses.
  - Otherwise, a student enrolled with A writes to B with no cap.
- **Q2 — a question with no lesson and no exam.** It has no owner column.
  - Recommended: a teacher's new question must sit under a lesson of their own course, and the existing orphans go to the owner. Bank authoring keeps working with a lesson picked.
  - Alternative: add `questions.teacher_user_id`, so the question belongs to whoever wrote it.

## Risks

- **The empty-means-unrestricted line exists twice** (`EloquentAssistantScopeDirectory.php:127` and `primeScopes` `:244`), and `whoMayActOnStudent` allows on `?? null`. One resolver replaces all three (R2), and mutation proof 1 pins it.
- **Fixtures that hide the wall**: the factory defaults make rows nobody may touch. Every dataset row is a positive control too (R11). A failing old test is fixed by giving the teacher the course, never by switching the actor to the owner.
- **Two answers to «whose course»** until batch E, when the readers move to the column. The backfill makes them identical until the first transfer, and transfer ships in E.
- **Conversation unique with a NULL teacher**: closed three ways, including a second backfill in the following release (R6).
- **Transfer races**: claimed by a conditional UPDATE, serialised with `SessionClash`, and refused while sessions or requests are live (R8).
- **Student-path fall-through**: a teacher enrolled as a student elsewhere keeps student powers only. The dataset has an explicit case for it.
- **Queued work**: the directory is request-scoped. A job asks it inside `forWorkspace()`, and every writer of a `teacher_user_id` column calls `forgetWorkspace`.
- **MySQL**: index names ≤ 64 characters, ADD-before-DROP with `hasIndex` guards, `chunkById`, `DB::table` for the soft-deleted rows.

## Complexity Tracking

None.
