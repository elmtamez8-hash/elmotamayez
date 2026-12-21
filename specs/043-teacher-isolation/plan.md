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

**Scale/Scope**: about 13 Pattern-B policies plus about 25 list endpoints (research R2/R4), 3 migrations, about 6 frontend screens (nav, members, messages, exams/new, assistants, courses).

## Constitution Check

| Principle | Status |
|---|---|
| I. عزل المستأجرين | **Extends it.** The principle stops at the workspace boundary. This feature adds a fourth layer, «مملوك لمدرّس داخل مساحة العمل», guarded by the staff scope. The constitution gets an amendment in batch A naming that layer and the rule that a new course- or student-keyed door asks `StaffScopeDirectory`. No new table bypasses `BelongsToWorkspace`. |
| II. Actions own logic | Pass. `TransferCourse`, `MoveAssistantToTeacher` and the backfills are Actions or migrations. Policies only ask. |
| III. Modules via events | Pass. `CourseTeacherChanged` crosses Courses → Community/Notifications. The directory stays a Shared contract, implemented in Community. |
| IV. Green gates | Pass. Pint, PHPStan level 8 and the batch's module suites run locally. GitHub runs the full suite. |
| V. Policy-based authorization | Pass. It is strengthened by `PolicyScopeCoverageTest`. |
| VI. Deliberate public contracts | Pass. contracts/api.md lists every change. Refusal stays 404. |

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
└── Events/CourseTeacherChanged.php
backend/app/Modules/Community/
├── Database/Migrations/…_add_teacher_user_id_to_assistant_assignments.php
├── Database/Migrations/…_split_private_conversations_by_teacher.php
├── Actions/MoveAssistantToTeacher.php
└── Actions/PostMessage.php                                   # staffSideOf per teacher
backend/app/Modules/LiveSessions/Support/SchedulableTeachers.php   # reads the directory
backend/app/Modules/*/Policies/*.php                          # Pattern-B doors (R4)
backend/tests/Feature/Tenancy/ColleagueTeacherIsolationTest.php
backend/tests/Architecture/PolicyScopeCoverageTest.php
frontend/src/lib/nav*.ts · app/(app)/(shell)/manage/… · messages/ · workspaces/members
```

**Structure Decision**: the existing modular monolith. No new module. The predicate lives where it already lives (Shared contract, Community implementation).

## Delivery

Five batches (research R12). Each one is its own PR, green on the full GitHub suite, and invisible on today's one-teacher production:

| Batch | Content |
|---|---|
| **A** | Directory rename · `courses.teacher_user_id` + backfill · widened scope · calendar rule on the directory · constitution amendment |
| **B** | Pattern-B doors · owner-only things · `acts_for_whole_academy` + nav · members list |
| **C** | Assistant ↔ teacher link: column, backfill, invite, move screen |
| **D** | Per-teacher private conversations |
| **E** | Course transfer · departure/demotion hand-over · owner's unassigned list and summary |

## Risks

- **The empty-means-unrestricted line** (`EloquentAssistantScopeDirectory.php:127`): if it is moved wrong, a teacher with no course sees everything. It needs a dedicated test: a teacher with zero courses sees zero.
- **Student-path fall-through**: several policies refuse the staff branch and then fall through to an enrolment branch (`ExamPolicy::view`, `AssignmentPolicy::view`). A teacher who is also enrolled as a student elsewhere keeps student powers only. This is unchanged, but must be kept.
- **Queued work**: the directory is request-scoped. A job that asks it must run inside `forWorkspace()`, and must never reuse a memo from another job.
- **Backfill on MySQL**: a unique-index drop gets its own statement, identifiers stay ≤ 64 chars, and loops use `chunkById`.

## Complexity Tracking

None.
