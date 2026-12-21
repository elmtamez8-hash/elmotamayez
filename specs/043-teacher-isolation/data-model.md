# Data model — 043

Classification (constitution I): every change below is to a **workspace-owned** table. No new platform-owned entity. **Revision 2** follows the review (research.md header).

## courses (Courses)

| Column | Change | Notes |
|---|---|---|
| `teacher_user_id` | **new**, `unsignedBigInteger` nullable, FK → `users.id` with no delete action. Index `(teacher_user_id, workspace_id)`. | Who owns the course. NULL means «بلا مدرس»: only the owner acts on it, and `teacherUser()` answers the owner. |
| `teacher_profile_id` | unchanged | Pricing/listing key; realigned to the owner's profile in this workspace when one exists. |

**Index order**: MySQL backs a foreign key with an index whose FIRST column is the FK column. An index starting with `workspace_id` would therefore come with a second, silent one. The single index `(teacher_user_id, workspace_id)` serves:
- the FK;
- the scope read (`IN (…) AND workspace_id = ?`);
- R9's reassignment;
- the unassigned list.

**Not in `$fillable`** (research R1). It is written with `forceFill` by `CreateCourse`, `TransferCourse`, the R9 listeners and the backfill.

**Backfill (FR-020)** reproduces today's `Course::teacherUser()` (`Course.php:409-416`) exactly. It is an invokable class, tested with fixtures, and it:
- reads through `DB::table('courses')`, deleted rows included, using `chunkById` over `whereNull('teacher_user_id')`;
- uses `created_by` when the creator teaches in the workspace (owner or co-teacher pivot, no live assistant assignment);
- otherwise uses the user behind `teacher_profile_id`;
- otherwise, or when `created_by` is NULL, uses the workspace owner.

**Unassigned** (owner's list, FR-021/022): `teacher_user_id` is NULL, or it names someone who is no longer a `teacher` or `tenant-owner` member here.

**Changed owner** (summary count): `teacher_user_id <> created_by`. It is derived, so no marker column is stored.

**Pre-migration audit (read-only)**: count the sessions whose `teacher_profile_id` user differs from their course's backfilled teacher (research R5). The count is reported and nothing is rewritten.

## assistant_assignments (Community)

| Column | Change | Notes |
|---|---|---|
| `teacher_user_id` | **new**, nullable. No FK: the table declares none (`create_assistant_assignments_table.php:45`). Index `(teacher_user_id, workspace_id)`. | NULL means PAUSED from batch C on; before C, research R12 applies. |

Unique `(workspace_id, assistant_user_id)` stays: one teacher per assistant for now.

**Backfill (2-ب)** covers live AND revoked rows. Its migration is named after the courses migration. It sets the teacher as follows:
- If the workspace has exactly one distinct `courses.teacher_user_id`, use that user.
- Otherwise, if the assistant's scope course ids are non-empty and all share one teacher, use that teacher.
- Otherwise leave NULL.

## assistant_scopes

Unchanged. Rows are read as «within the linked teacher's courses». A row whose course belongs to another teacher is ignored by the read, and is deleted by `TransferCourse` and by the move.

## conversations (Community)

| Column / index | Change | Notes |
|---|---|---|
| `teacher_user_id` | **new**, nullable, no FK delete action, **not fillable** | Set for `kind = private` only, with `forceFill` in `StartConversation`. |
| unique `conversations_ws_student_teacher_unique (workspace_id, student_user_id, teacher_user_id)` | **new**, named by hand (the default is 65 chars) | ADDED before the old one is dropped. |
| unique `(workspace_id, student_user_id)` | **dropped** after the new one exists | Every step is guarded by `hasIndex`. |

**Backfill**: the student's single teacher among active enrolments, else the owner. It runs twice: in the migration, and again in a migration shipped in the following release, to catch rows the old code wrote during the deploy window. A guard test asserts no private conversation has a NULL teacher.

## Derived, not stored

- **Staff scope of a reader**: research R2.
- **A teacher's student**: an active enrolment in a course within the reader's scope.

## Events

`CourseTeacherChanged(course, fromUserId, toUserId)` is new, in Courses. Its listener in Community drops stale assistant scope rows. FR-009 routes later notifications to the course's teacher through the existing listeners. No «you received a course» notification is sent, because the spec does not ask for one.
