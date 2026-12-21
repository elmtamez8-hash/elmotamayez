# API contract changes — 043

Every route keeps its path and response envelope.

Two refusal shapes (research R4):

| Case | Status | Body |
|---|---|---|
| A colleague's row (read, change, decide) | **404** | «غير موجود» (FR-007) |
| The actor's own create or move with no course, or a course outside their scope | **422** | «اختر كورساً من كورساتك» |

A reference field that names a colleague's row (question, lesson, session, cohort) is answered 404.

## Changed responses

| Endpoint | Change |
|---|---|
| `GET /auth/me` | Adds `acts_for_whole_academy: boolean`. **Removes** `is_confined_assistant`. |
| `GET /courses` (manage) | A scoped reader gets only their own courses. Each row carries `teacher: {uuid, name} \| null`. The owner may pass `?teacher=<uuid>` or `?teacher=none` (unassigned). |
| `GET /exams`, `/assignments`, `/questions` (manage) | Owner only: `?course=none` lists the course-less items, for linking them (FR-021). |
| `GET /manage/assistants` | Each row carries `teacher: {uuid, name} \| null`. `null` = paused (FR-016أ badge). |
| Every manage list in research R3/R4 | Filtered by the staff scope. `meta.total` counts the filtered set. |
| `GET /workspaces/{workspace}/members` | A scoped reader sees the staff (names only) and their own students. |
| `GET /conversations` | Private threads carry `teacher: {uuid, name}`. |

## Changed requests

| Endpoint | Change |
|---|---|
| `POST /conversations` | Adds `course` (uuid) **or** `teacher_profile` (uuid), naming where the student clicked. The teacher is derived from it. 422 if neither is given. |
| `POST /workspaces/{workspace}/invitations` | Inviting `assistant-teacher` requires `teacher`: the uuid of a user who teaches here. |
| Create exam / assignment / session / announcement / plan / store item | `course` is required unless `acts_for_whole_academy` (422 otherwise). |
| Bank `POST/PUT /questions` | `lesson` is required unless `acts_for_whole_academy`. |
| Question import upload | Adds `lesson` (uuid), required unless `acts_for_whole_academy`. A missing concept fails the import and names it. |

## New endpoints — owner only, 404 to anyone else

| Method + path | Body | Result |
|---|---|---|
| `PUT /manage/assistants/{assignment}/teacher` | `{teacher: uuid}` | 200 with the assignment; its scope rows are cleared. |
| `POST /manage/courses/{course}/transfer` | `{teacher: uuid}` | 200 with the course. 422 `course_has_live_work`, listing the blocking sessions and requests. 409 if the course changed hands meanwhile. |
