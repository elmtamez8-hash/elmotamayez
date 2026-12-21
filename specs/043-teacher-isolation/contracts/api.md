# API contract changes — 043

Every route keeps its path and response envelope. Refusals of a colleague's row are **404** with the existing «غير موجود» body (FR-007), never 403.

## Changed responses

| Endpoint | Change |
|---|---|
| `GET /auth/me` | + `acts_for_whole_academy: boolean` for the current workspace (R10). |
| `GET /courses` (manage) | Scoped readers get their own courses only. The owner may pass `?teacher=<user uuid>`. Each row carries `teacher: {uuid, name}`. |
| Every manage list in research R2/R4 | Filtered by the staff scope. `meta.total` counts the filtered set. |
| `GET /workspaces/{workspace}/members` | A scoped reader sees staff (names only) and their own students. |
| `GET /conversations` | Private threads carry `teacher: {uuid, name}`. A student sees one thread per teacher. |
| `GET /conversations/contact-options` | Lists the teachers the student may write to in that workspace: teachers of the student's active enrolments, plus listed teachers for a prospect. |

## Changed requests

| Endpoint | Change |
|---|---|
| `POST /conversations` | + required `teacher` (user uuid, one of `contact-options`). 422 otherwise. |
| `POST /workspaces/{workspace}/invitations` | Inviting role `assistant-teacher` requires `teacher` (user uuid of a teacher or the owner in this workspace). |
| Create exam / assignment / session / announcement / plan / store item | `course` is required for a scoped reader (as for a confined assistant today). A course-less create is owner-only. |

## New endpoints

| Method + path | Who | Body | Result |
|---|---|---|---|
| `PUT /manage/assistants/{assignment}/teacher` | owner | `{teacher: uuid}` | 200 · the assignment. Scope rows are cleared. |
| `POST /manage/courses/{course}/transfer` | owner | `{teacher: uuid}` | 200 · the course; 422 `upcoming_sessions` listing the blocking sessions (uuid, starts_at). |
| `GET /manage/courses/unassigned` | owner | — | Courses whose `teacher_user_id` is the owner by backfill fallback, or null. |
| `GET /manage/teacher-isolation/summary` | owner | — | Counts after the update (FR-022): courses re-owned, unassigned courses, paused assistants, course-less items handed to the owner. |
