# API contract changes — 043

Every route keeps its path and response envelope. A refusal of a colleague's row is **404** with the existing «غير موجود» body (FR-007).

Today the scope refusals answer **403** («…خارج نطاق عملك»). Batch A moves them to one shared `denyAsNotFound` response (research R12). Reference fields that name a colleague's row (question, lesson, session, cohort) answer the same 404.

## Changed responses

| Endpoint | Change |
|---|---|
| `GET /auth/me` | + `acts_for_whole_academy: boolean`. `is_confined_assistant` is true for assistants only (R10). |
| `GET /courses` (manage) | A scoped reader gets their own courses. The owner may pass `?teacher=<user uuid>` (column filter on the SQL path; also added to the Meilisearch filterable attributes and reindexed). Each row carries `teacher: {uuid, name}`. |
| Every manage list in research R3/R4, orders included | Filtered by the staff scope. `meta.total` counts the filtered set. |
| `GET /workspaces/{workspace}/members` | A scoped reader sees staff (names only) and their own students. |
| `GET /conversations` | Private threads carry `teacher: {uuid, name}`. A student sees one thread per teacher. |
| `GET /conversations/contact-options` | The teachers the student may write to: teachers of the student's active enrolments, plus listed teachers for a prospect. |

## Changed requests

| Endpoint | Change |
|---|---|
| `POST /conversations` | + required `teacher` (user uuid from `contact-options`); anything else is 422. |
| `POST /workspaces/{workspace}/invitations` | Inviting `assistant-teacher` requires `teacher` (a user uuid who teaches here). |
| Create exam / assignment / session / announcement / plan / store item | `course` is required unless the actor `acts_for_whole_academy`. |

## New endpoints (owner only — 404 to anyone else)

| Method + path | Body | Result |
|---|---|---|
| `PUT /manage/assistants/{assignment}/teacher` | `{teacher: uuid}` | 200 with the assignment; its scope rows are cleared. |
| `POST /manage/courses/{course}/transfer` | `{teacher: uuid}` | 200 with the course. 422 `course_has_live_work` lists the blocking sessions (uuid, starts_at) and requests (uuid, kind). 409 when the course changed hands meanwhile. |
| `GET /manage/courses/unassigned` | — | Courses whose teacher is NULL or no longer teaches here (data-model). |
| `GET /manage/ownerless-items` | — | Course-less exams, assignments and questions, so they can be linked (FR-021). |
| `GET /manage/teacher-isolation/summary` | — | Counts (FR-022): courses whose owner differs from their creator, unassigned courses, ownerless items. Also the **names** of paused assistants (FR-016أ). |
