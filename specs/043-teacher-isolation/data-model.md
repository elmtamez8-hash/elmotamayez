# Data model — 043

Classification (constitution I): every change below is to a **workspace-owned** table. No new platform-owned entity. Revision 3 — see research.md.

## courses (Courses) — batch A

| Column | Change | Notes |
|---|---|---|
| `teacher_user_id` | **new**, `unsignedBigInteger` nullable, FK → `users.id` with no delete action, index `(teacher_user_id, workspace_id)` named by hand | NULL = «بلا مدرس»: only the owner acts on it, and `teacherUser()` answers the owner. |
| `teacher_profile_id` | unchanged | Pricing/listing key, realigned on transfer. |

**Index order**: the FK column comes first, so one index serves the FK, the scope read, R9 and `IS NULL AND workspace_id = ?`.

**Not in `$fillable`**. It is written with `forceFill` by `CreateCourse`, `TransferCourse`, the R9 listener and the backfill.

**Backfill (FR-020)**: an invokable class tested with fixtures. It reads `DB::table`, deleted rows included, with `chunkById` over `whereNull`. For each course:
1. The creator, if they currently teach here: a `teacher` or `tenant-owner` pivot with no live assistant assignment.
2. Else the user behind `teacher_profile_id`, if that user is a current non-owner `teacher` here. A profile that came from the owner fallback is never used.
3. Else NULL.

**Re-run in batch B**, for courses created by the old code during A's deploy window: only rule 1, applied to rows that are still NULL. Rows that rule 1 does not match stay NULL.

**Unassigned** (the owner's list, FR-021): `teacher_user_id IS NULL`.

## assistant_assignments (Community) — batch A

| Column | Change | Notes |
|---|---|---|
| `teacher_user_id` | **new**, nullable, no FK (the table declares none), index `(teacher_user_id, workspace_id)` | NULL = paused (`scopedCourseIdsFor = []`). |

The unique key `(workspace_id, assistant_user_id)` stays.

**Backfill (2-ب)** covers live and revoked rows, and its migration is named after the courses migration:
1. If the workspace has exactly one distinct non-NULL `courses.teacher_user_id`, use that user.
2. Else, if every scope course has the same teacher, use that teacher.
3. Else NULL.

## assistant_scopes

Unchanged. Its rows are read inside the linked teacher's courses only, and are deleted by `TransferCourse` and the move.

## conversations (Community) — batch C

| Column / index | Change | Notes |
|---|---|---|
| `teacher_user_id` | **new**, nullable, no FK delete action, **not fillable** | Private threads only. The owner's thread carries the owner's id, never NULL. |
| unique `conversations_ws_student_teacher_unique (workspace_id, student_user_id, teacher_user_id)` | **new**, named by hand (the default name is 65 chars) | ADDED first. |
| unique `(workspace_id, student_user_id)` | **dropped** after the new one exists | Every step is guarded by `hasIndex`. |

**Backfill**: the student's single teacher among their active enrolments, else the owner.

**Re-run in batch D**: for rows written with a NULL teacher during the deploy window. If (S, T) already has a thread, the row goes to the owner. If (S, owner) is taken too, its messages move into the existing thread and the row is hidden.

## Derived, not stored

- The staff scope of a reader (research R2).
- A teacher's student: an active enrolment in a scoped course.

## Events

`CourseTeacherChanged(course, fromUserId, toUserId)` (Courses, batch D). The Community listener drops stale scope rows.
