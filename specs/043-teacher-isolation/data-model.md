# Data model — 043

Classification (constitution I): every change below is to a **workspace-owned** table (or a bridge). No new platform-owned entity.

## courses (Courses)

| Column | Change | Notes |
|---|---|---|
| `teacher_user_id` | **new**, `unsignedBigInteger` nullable, FK → `users.id` `nullOnDelete`, index `(workspace_id, teacher_user_id)` | The owner of the course. Null only between a user's deletion and the owner being handed the course (R9). Readers treat null as «owner only». |
| `teacher_profile_id` | unchanged | Pricing/listing key; realigned to `teacher_user_id`'s profile in this workspace when one exists. |

The column must be added to `$fillable`: a column missing from it is never written, and spec 013 shipped three of them (`docs/gotchas/database.md`).

**Backfill (FR-020)**, in order:
1. `created_by` holds a `teacher` or `tenant-owner` pivot role here and has no live assistant assignment → `created_by`.
2. `created_by` is an assistant with a linked teacher (after batch C; before it, fall through) → that teacher.
3. Otherwise → the workspace owner (`workspaces.owner_user_id`).

The backfill uses `chunkById` (`docs/gotchas/database.md` — renumbering vs `chunk`).

## assistant_assignments (Community)

| Column | Change | Notes |
|---|---|---|
| `teacher_user_id` | **new**, nullable FK → users, index | null in a multi-teacher academy means the assistant is PAUSED: `scopedCourseIdsFor = []`. |

Unique `(workspace_id, assistant_user_id)` stays: one teacher per assistant for now. A many-teacher future replaces this column with a pivot behind the same directory.

**Backfill (decision 2-ب)**:
- The academy has exactly one teaching user (owner or teacher) → that user.
- Otherwise, the assistant's `assistant_scopes` course ids are non-empty and all share one `teacher_user_id` → that teacher.
- Otherwise null.

## assistant_scopes

Unchanged. Rows are now read as «within the linked teacher's courses»; a row whose course belongs to another teacher is ignored by the read and deleted by `TransferCourse` / the teacher move.

## conversations (Community)

| Column | Change | Notes |
|---|---|---|
| `teacher_user_id` | **new**, nullable FK → users | Set for `kind = private` only. |
| unique `(workspace_id, student_user_id)` | **dropped**, in its own statement first | |
| unique `(workspace_id, student_user_id, teacher_user_id)` | **new** | Public rooms have a null student, so the index stays inert for them on both engines. |

Index name ≤ 64 chars (MySQL).

**Backfill**: the student's single teacher among their active enrolments in this workspace, else the owner.

## Derived, not stored

- **Staff scope of a reader** — see research R2. It is never persisted.
- **A teacher's student** — active enrolment in a course in the reader's scope.

## Events

- `CourseTeacherChanged(course, fromUserId, toUserId)` — new, Courses. Listeners: Community drops stale assistant scope rows; Notifications tells the new teacher.
