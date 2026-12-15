---
description: "Task list for 041 — مدرسة الطالب وكتبه (revised after review round 1)"
---

# Tasks: مدرسة الطالب وكتبه

**Input**: [spec](spec.md) · [plan](plan.md) · [research](research.md) (**A1–A11 override R1–R14**) · [data-model](data-model.md) · [contracts](contracts/api.md) · [seed-source](seed-source.md) (final table at the bottom) · [quickstart](quickstart.md)

**Tests**: required (constitution IV, and the (أ)/(ب) tests from constitution I).

**Paths**:
- `B/` = `backend/app/Modules`
- `BM/` = `backend/app/Modules/Schools`
- `T/` = `backend/tests/Feature`
- `F/` = `frontend/src`

**Before you touch an area**, read its `docs/gotchas/<area>.md`: tenancy, identity, marketplace, media, notifications, compliance, frontend, database, deploy-ops, testing.

**Panel test reader**: every `/admin` refusal test uses `makePlatformStaff(Roles::FINANCE_ADMIN, $owner)` across two workspaces. Never a plain workspace owner: the panel door stops them first, so the test would prove nothing (A3).

**Not a lock**: the student picks their own school and year, so the shelf decides what they *see*, not who *may* read. Only general, freely-shareable material may be uploaded (spec SC-003ب).

---

## Phase 1: Setup

- [X] T001 Module skeleton:
  - `BM/SchoolsServiceProvider.php` (extends `App\Shared\Modules\Module`).
  - `BM/routes/api.php`.
  - `BM/Database/Migrations/`.
  - Add the module's migrations dir to `backend/phpstan.neon`.
- [X] T002 [P] `Permissions::SCHOOLS_MANAGE = 'schools.manage'` in `B/Tenancy/Support/Permissions.php`:
  - Add it to `all()`.
  - Keep it out of every role array in `RolePermissionMatrix`, with a comment beside `TAXONOMY_MANAGE`.
  - Give it an Arabic label wherever the other permissions have one.
- [X] T003 [P] Setting `schools.required_countries`, default `['QA']`:
  - `backend/config/schools.php`.
  - `PlatformSettings::KEYS`.
  - `BM/Support/SchoolsSettings::requiredCountries()`.
  - A field on `ManagePlatformSettings` that flushes the `signup:` cache on save.
  - A backfill migration like `2026_09_28_000510`.
- [X] T004 [P] Upload limits (A2):
  - New `backend/config/livewire.php` holding only `temporary_file_upload`: `disk => 'local'`, `rules => 'file|max:51200'`, `max_upload_time => 20`.
  - `docker/backend.Dockerfile:78-80`: `upload_max_filesize=55M`, `post_max_size=56M`.
  - `docs/gotchas/deploy-ops.md`: the reason, and that the rule applies to every `/admin` upload.
  - A `quickstart.md` note: a local `php artisan serve` uses the machine's own php.ini.

---

## Phase 2: Foundational (blocks every story)

Migration filenames are dated in this order (A8).

- [X] T005 Marketplace migration `create_school_year_tracks_table`:
  - Columns:
    - `school_year_id`: FK, restrictOnDelete.
    - `name`: json.
    - `slug`: string(40), unique per year.
    - `is_active`.
    - `sort_order`: default 0.
  - Model `B/Marketplace/Models/SchoolYearTrack.php`: `HasUuid`, `HasTranslations(['name'])`, full `$fillable`.
  - `SchoolYear::tracks()`.
  - On saved: `MarketplaceCache::flush()`.
- [X] T006 `TaxonomySeeder`: «علمي/أدبي» tracks for `year-11` (guarded by `hasTable`). Add a Marketplace backfill migration calling `seedMissing()`, dated after T005.
- [X] T007 Schools migrations, dated after T006, per [data-model](data-model.md) **as amended by A8**:
  - `schools`: `slug` nullable unique; `name` json.
  - `school_stage`: FK cascade.
  - `school_links`: `seed_key` nullable unique; `shows` string(16).
  - `school_books`: `title` string(160); `file_path`; `subject_id` FK nullOnDelete.
  - `school_suggestions`:
    - `student_user_id`: `constrained('users')->cascadeOnDelete()`.
    - `status`: string(16).
    - `pending_student_user_id`: unique, nullable.
    - `school_id`: nullOnDelete.
    - Index `school_suggestions_queue_index (status, country, stage_slug, normalized_name)`.
  - `school_link_reports`: no uuid; `reporter_user_id` constrained to users, cascade; unique on `open_key`.
  - `school_teacher`: both FKs cascade.
  - `sort_order default(0)` everywhere.
- [X] T008 [P] Identity migration `add_school_to_student_profiles`:
  - Columns `school_id` (indexed) and `school_year_track_id`.
  - `down()` drops the index in its own statement first.
  - Add both to `StudentProfile::$fillable`. **No `school()` relation** (A8).
- [X] T009 Models in `BM/Models/`:
  - `School`: `stages()` through a pivot class `SchoolStage` whose saved/deleted events flush the cache; `scopeOfferedFor()`.
  - `SchoolLink`: `url()`.
  - `SchoolBook`: `file_path` hidden.
  - `SchoolSuggestion`.
  - `SchoolLinkReport`: no `HasUuid`.
  - String-backed enums `LinkShows` and `SuggestionStatus`.
  - The (أ)/(ب) note in each model's docblock.
- [X] T010 [P] Factories in `backend/database/factories/Modules/Schools/`, plus `Marketplace/SchoolYearTrackFactory`. School factories default to country `ZZ`, so tests don't collide with the 15 seeded QA schools.
- [X] T011 Policies (A3):
  - `BM/Policies/{School,SchoolLink,SchoolBook,SchoolSuggestion,SchoolLinkReport}Policy.php`.
  - Each defines every method, and each one checks `SCHOOLS_MANAGE`: `viewAny`, `view`, `create`, `update`, `delete`, `deleteAny`, `forceDelete`, `forceDeleteAny`, `restore`, `restoreAny`, `reorder`.
  - Deleting a `School` or a `SchoolYearTrack` is always denied. The tracks get a new `SchoolYearTrackPolicy`, because `TaxonomyPolicy` has no `deleteAny`.
  - Register each one explicitly with `Gate::policy()`.
  - The student, guardian and teacher branches of `SchoolBookPolicy::view` are filled in US2, US6 and US7.
- [X] T012 `App\Shared\Contracts\SchoolDirectory` + `BM/Support/EloquentSchoolDirectory.php`:
  - `isOffered(uuid, country, stage)`
  - `suggest(User, name, country, stage)`
  - `describe(?schoolId, ?trackId)`
  - `required(?country)`
  - `requiredCountries()`
- [X] T013 [P] `SchoolYearDirectory`: add `id` and `grade_level_id` to each entry (A8). It stays `scoped()` and cached.
- [X] T014 [P] `BM/Support/SchoolNameNormalizer.php` (R7, plus stripping diacritics) and `T/Schools/SchoolNameNormalizerTest.php`.
- [X] T015 Seed:
  - `BM/Database/Seeders/SchoolsSeeder.php`, following the **final table** in seed-source.md (15 schools).
  - `run()` overwrites.
  - `seedMissing()`:
    - Schools by `slug`, links by `seed_key`.
    - Stages are attached **only when the school was just created** (`wasRecentlyCreated`).
    - A link whose `seed_key` already exists is never touched.
  - Throws on an unknown stage, year or track.
  - A backfill migration dated after T007.
  - Called from `DatabaseSeeder`.
  - Tests already get it through `migrate:fresh` (the hook is `tests/TestCase.php:20`, not `Pest.php`).
- [X] T016 [P] `T/Schools/SchoolsSeederTest.php`:
  - 15 schools.
  - Al-Furqan has 3 stages and 6 year links.
  - Shahaniya has 2 stage links.
  - A second `seedMissing()` keeps what an admin changed: a renamed school, an edited url, a deleted link, a detached stage.
- [X] T017 [P] `T/Analytics/PlatformReferenceAccessTest.php`, extended:
  - Finance staff are refused on every Schools resource and relation manager. Exercise the actual Livewire actions: list, create, edit, delete, bulk delete, inline column.
  - The super admin is allowed.
  - School and Track delete is refused even for the super admin, through the Livewire `DeleteAction`.
  - SchoolLink and SchoolBook delete is allowed for the super admin.

**Checkpoint**: `php artisan migrate` on the local DB is green, and tinker shows the 15 schools and the year-11 tracks.

---

## Phase 3: US1 — طالب قطري بيختار مدرسته وقت التسجيل (P1) 🎯 MVP

**Independent test**: a QA student in `year-8` sees preparatory schools only and can't sign up without a school; EG stores nothing; the page still renders when the schools route fails.

- [X] T018 [US1] `GET /signup/schools`:
  - `BM/Actions/Public/ListSignupSchools.php` returns `{required_countries, schools: [{uuid, name, country, stages: [slug]}]}`.
    - It selects `id` so the eager load works.
    - It's cached under `MarketplaceCache::key('signup:schools')`.
  - `SignupSchoolsController`, behind `throttle:public`.
  - A `PublicFieldAllowlist` entry, with the reason for exposing `uuid` written beside it.
  - A case in `T/Marketplace/SignupTaxonomyExposureTest.php` (A6).
- [X] T019 [US1] `ListSchoolYears`:
  - Select `school_years.id`, and drop it from the output.
  - Add `tracks: [{slug, name}]`, active tracks only.
  - Extend `PublicFieldAllowlist::SIGNUP_TAXONOMY` with `tracks`.
  - Test: `year-11` has 2 tracks.
- [X] T020 [US1] Signup backend (A6):
  - `RegisterStudentRequest`:
    - New fields: `school_uuid`, `school_name` (2–120), `school_year_track_slug`.
    - One of the two school fields is required when `SchoolDirectory::required(country)`; each prohibits the other.
    - The track must belong to the year. It's required when the year has active tracks and the country is required.
    - All three fields are stripped when the country isn't required.
    - Arabic attribute names.
  - `RegisterStudentData`.
  - `RegisterStudent::handle()` wrapped in one `DB::transaction` (user, profile, suggestion).
- [X] T021 [US1] `BM/Actions/SuggestSchool.php`, in one transaction:
  - Deletes the student's pending suggestion.
  - Inserts the new one.
  - Nulls `student_profiles.school_id`.
  - Catches `UniqueConstraintViolationException` on a double submit.
- [X] T022 [US1] `UserResource` (A6, A4):
  - `student_profile` gains `school`, `school_year_track`, `school_required`, `school_country`, `school_suggestion`, read through `SchoolDirectory`.
  - A top-level `books_available`, read through `BookShelf`.
  - Mirror both in `F/lib/types.ts`.
- [X] T023 [P] [US1] `F/components/ui/Combobox.tsx` + test:
  - `role=combobox/listbox`, keyboard support, RTL, `@theme` tokens.
  - Search through `matchesSearch` (`lib/search-text.ts`).
  - `id` + `aria-invalid`.
  - An `emptyAction` slot.
- [X] T024 [US1] `F/components/schools/SchoolField.tsx`:
  - Props: the schools, `gradeLevelSlug`, `country`, the tracks.
  - Filters the schools by country and stage.
  - Switches to a text input for a typed name.
  - Renders the track `Select`.
  - Shows the `school_uuid`, `school_name` and `school_year_track_slug` errors in either mode.
- [X] T025 [US1] Signup frontend:
  - `F/lib/public-api.ts`: `schools()`, and `tracks?` on the `SchoolYearOption` type.
  - `F/app/(public)/signup/student/page.tsx`: when the schools call fails, fall back to `{required_countries: [], schools: []}`.
  - `StudentSignupForm.tsx`:
    - Renders `SchoolField` in step 2 when the dial country is in `required_countries`.
    - A dedicated year setter resets the school and the track.
    - `changeDial` clears them for a country that isn't required.
    - Any `school_*` error opens the field.
    - An error on a field that isn't rendered falls back to the banner.
- [X] T026 [P] [US1] `T/Identity/RegisterStudentSchoolTest.php`:
  - QA with a school → stored. QA without one → 422.
  - A hidden school, a school of another stage, or a school in another country → 422.
  - EG with a school → stored as null.
  - Track required, or a track from another year → 422.
  - `school_name` creates a pending suggestion, and a failure there rolls back the whole account.
  - The new `/auth/me` fields.
- [X] T027 [P] [US1] `T/Schools/SignupSchoolsTest.php`:
  - The payload shape.
  - Hidden schools and inactive stages are excluded.
  - The cache is flushed when a school is saved, **and when its stages are synced** (through the panel).
  - Door = screen: every uuid listed for a stage passes the request rule.
- [X] T028 [P] [US1] Update the **existing** `F/components/marketplace/StudentSignupForm.test.tsx`:
  - Every render passes schools.
  - The invite-code tests use a non-required dial code, or pick a school.
  - New cases:
    - The field shows for QA only.
    - It's stage-filtered.
    - Changing the year resets it.
    - A typed name sends `school_name`.
    - A 422 on a hidden field shows the banner.

---

## Phase 4: US2 — الطالب يشوف كتبه (P1)

**Independent test**: a student in Al-Furqan, year 11 science, sees the science link, not the literary one, plus the general link. Another track's PDF returns 404.

- [X] T029 [US2] `BM/Support/BookShelf.php`, the one predicate from data-model:
  - `forStudent(User)`: state plus items, in a fixed number of queries.
    - Slug → id goes through `SchoolYearDirectory`.
    - Names come from eager loads or the map.
  - The track predicate is grouped in `where(fn…)`, with `whereNull` when T is null.
  - A student with a stage but no year sees the stage links only, and is asked for the year.
  - `allows(User, SchoolBook)`.
  - `teacherProfileOf(User)` comes in US7.
- [X] T030 [US2] `BooksController::index` → `ShelfResource`:
  - Every link and book carries a nullable `title` and `track_name`.
  - No `file_path`.
- [X] T031 [US2] `BooksController::file`:
  - Every refusal is the same 404: missing, not yours, hidden.
  - `response()->file(Storage::disk('local')->path(...), [...])` — a `BinaryFileResponse`, which answers `Range` (206), so PdfBookViewer (`api.fileSource` → PDF.js `{url, httpHeaders}`) shows page one before the file ends. NOT `Storage::response()`: a `StreamedResponse` ignores `Range`. Test a `Range: bytes=0-99` request → 206.
  - Headers: `application/pdf`, `nosniff`, `Cache-Control: private, no-cache`, `ETag` = the file name.
  - No CSP sandbox (A1).
  - Limiter `books-files`.
- [X] T032 [US2] `POST /books/links/{link}/report` → `BM/Actions/ReportBrokenLink.php`:
  - `insertOrIgnore` with an explicit `created_at`, then read the row: 201 if new, 200 if it already existed.
  - Every refusal → 404.
- [X] T033 [P] [US2] `F/lib/books.ts`: types plus `mine()`, `child(uuid)`, `report(uuid)`, `fileUrl(uuid)`, `download(uuid)` (via `api.blob()`).
- [X] T034 [US2] `F/components/schools/PdfBookViewer.tsx` (A1), plus a test:
  - `pdfjs-dist` `getDocument({url, httpHeaders: {Authorization}})`.
  - Pages render lazily as the reader scrolls.
  - A progress indicator.
  - Errors through `userMessage()`.
  - A «تنزيل» button.
  - Reuse the worker setup in `lib/whiteboard/pdf-pages.ts`.
- [X] T035 [US2] `F/app/(app)/(shell)/books/page.tsx` («كتبي»):
  - Sections in order: year links, stage links, PDF books (`PdfBookViewer` inline), general links.
  - A link renders only for `https:`, with `rel="noopener noreferrer"`.
  - A report button.
  - A message for each `state`.
  - Counts through `counted()`, sizes in Latin digits.
  - Add `/books` to `hidesFloatingChrome()`.
- [X] T036 [US2] `F/lib/panel-nav.tsx`:
  - A «كتبي» item gated by `user.books_available`. That's a new `NavItem` predicate; don't reuse `needsTeacherProfile` (A10).
  - It goes in «دراستي», with per-audience `labels` for guardian and teacher.
  - It stays out of `QUICK_ACCESS`.
  - Extend `panel-nav.test.ts`.
- [X] T037 [US2] `F/app/(app)/(shell)/dashboard/cards/BooksCard.tsx`:
  - The first 3 items, plus a link to `/books`.
  - A prompt state for `needs_school` / `needs_track`.
  - Not rendered at all when `school_required` is false, and `/books` isn't requested.
  - Placed in **both** branches of `StudentDashboard`, and at the top of `/enrollments`.
- [X] T038 [P] [US2] `T/Schools/StudentShelfTest.php`:
  - Filtering by stage, year and track; the order of items.
  - General links for the student's own country only.
  - A hidden school still shows for a linked student.
  - A year in another stage → `needs_school`. EG → `not_offered`.
  - Query budget for 1 vs 30 items, warmed until steady.
- [X] T039 [P] [US2] `T/Schools/BookFileAccessTest.php`:
  - Own school, year and track → 200, with the headers and the ETag.
  - Another track, another school, another year, an inactive book, or an unknown uuid → the same 404.
  - Admin → 200.
- [X] T040 [P] [US2] `T/Schools/StudentSchoolPrivacyTest.php` (FR-021, constitution أ):
  - Give the student's school a name with an ASCII marker, since `getContent()` escapes Arabic.
  - Assert the marker is absent from every door a teacher reads: `ReadCohortRoster`, `ReadSessionRoster`, `ParentStudentRelationResource`, `ConversationResource`, the workspace members list.
  - The student has one school across two teachers.
- [X] T041 [P] [US2] `T/Schools/ReportBrokenLinkTest.php`:
  - A double tap is deduplicated.
  - A link that isn't on the reader's shelf → 404.
  - The open count.
- [X] T042 [P] [US2] Vitest:
  - `books/page.test.tsx`.
  - `BooksCard.test.tsx`.
  - `dashboard/page.test.tsx`: add `/books` to `studentAnswer`, and keep the `UNKNOWN_MESSAGE` and «غير ممنوح» counts intact.
  - The `/enrollments` page test.

---

## Phase 5: US3 — مدرسة مش في القايمة والأدمن يراجعها (P1)

**Independent test**: three students suggest «مدرسة الوكرة», «مدرسه الوكره» and «الوكرة». They show as one group; approving it as a preparatory school links all three and notifies them.

- [X] T043 [US3] `ApproveSchoolSuggestion` / `MergeSchoolSuggestion` / `RejectSchoolSuggestion`, per A7:
  - Re-check the permission inside the Action.
  - Inside one transaction:
    - Link the students: an UPDATE whose subselect keeps pending suggestions only.
    - Claim the group: a conditional UPDATE. If the affected count differs from the group size, refuse.
  - Approve: the chosen stages must include the group's stage. Refuse when a school with the same normalised name already exists in the country, and offer a merge.
  - Merge: the target school is read inside the Action.
  - `MarketplaceCache::flush()`.
  - After commit, fire an event carrying only the students who were linked.
- [X] T044 [US3] Notification `NotificationType::SchoolSuggestionDecided`:
  - All six match arms.
  - `NotificationCategory`.
  - A template in `NotificationTemplateSeeder` (`{{ outcome }}`), plus its backfill migration.
  - A Schools listener that sends it through `DispatchNotification`, with `actionUrl` `/books`.
- [X] T045 [US3] `BM/Filament/Resources/SchoolSuggestionResource.php`:
  - `AuthorizesPagesWithCanMethods`, `AwaitsDecision`.
  - `decisionQueueVisible()` → `canViewAny()`; registered in `DecisionQueueWidget`.
  - The grouped `selectRaw` query (A7).
  - Actions:
    - «موافقة»: name and stages.
    - «دمج»: a school select.
    - «رفض»: a reason.
  - Each action has `->authorize()` and calls its Action inside a try/catch on `DomainException`, shown as a Filament Notification.
- [X] T046 [P] [US3] `T/Schools/SchoolSuggestionReviewTest.php`:
  - Names group after normalisation.
  - Approve creates the school and links all three students.
  - A student who still holds an **old** school, then suggests a new one, gets linked, not skipped.
  - Merge links the students and creates no school.
  - Reject leaves the students without a school, and the prompt comes back.
  - A student who picked a listed school drops out of the group.
  - Deciding twice is refused. Assert on the affected count, not on a sequential read.
  - Stages missing the group's stage → refused. A duplicate name → refused.
  - The finance-staff reader is refused on the screen and on every action.
  - One notification per outcome, sent to linked students only.
  - The group query runs green. Leave a MySQL note about `ONLY_FULL_GROUP_BY`.

---

## Phase 6: US4 — طالب قطري قديم من غير مدرسة (P2)

**Independent test**: an existing QA student with no school picks one from the dashboard card. Changing only their region in settings still works.

- [ ] T047 [US4] `B/Identity/Http/Requests/UpdateStudentStudiesRequest.php` + `B/Identity/Actions/UpdateStudentStudies.php`, a **partial PATCH** (A6):
  - A key that isn't sent stays unchanged.
  - The school rules apply when school keys are sent, or when the year moves to another stage.
  - Resending the current `school_uuid` is accepted even when that school is hidden.
  - A year change clears a track from another year.
  - Picking a school deletes the pending suggestion.
  - Reuse T020's rule objects.
  - `StudentProfileController::update` becomes request → DTO → Action.
- [ ] T048 [US4] Settings «بياناتي الدراسية»:
  - `SchoolField` plus the track.
  - The page's local `SchoolYear` type gains `grade_level_slug` and `tracks`.
  - The `saveStudent` type in `F/lib/profile.ts`.
  - `refreshUser` after a save.
- [ ] T049 [US4] `BooksCard` prompt:
  - An inline `SchoolField` that sends **only** the school keys, using `school_country` from `/auth/me`.
  - A student without a year is asked for the year first.
- [ ] T050 [P] [US4] `T/Identity/UpdateStudentStudiesTest.php`:
  - The old year/region behaviour still holds.
  - A region-only change by a QA student without a school → 200.
  - A school of another stage → 422.
  - The current school, now hidden, resent → 200.
  - A track from another year is cleared.
  - The school is kept after a stage move, and the shelf says `needs_school`.
  - The pending suggestion is dropped.
  - A country that isn't required ignores the school fields.
- [ ] T051 [P] [US4] Vitest:
  - The `BooksCard` prompt.
  - `settings/profile/page.test.tsx`: update the exact `saveStudent` assertion at `:390`.

---

## Phase 7: US5 — الأدمن يدير المدارس واللينكات والكتب (P2)

**Independent test**:
- An inline link edit reaches the student, and a `javascript:` link is refused.
- Replacing a PDF leaves exactly one file; two replaces at once leave one winner and no orphan.
- Hiding a school removes it from signup but not from its linked students.

- [X] T052 [US5] `BM/Filament/Resources/SchoolResource.php`:
  - `AuthorizesPagesWithCanMethods`, plus `canViewAny()`.
  - Form: name (translatable via `EditsTranslatableRecord`), country, stages, `is_active`, `sort_order`, and `slug` read-only.
  - Deleting is closed off:
    - Override `getDeleteAuthorizationResponse` and `getDeleteAnyAuthorizationResponse` to deny.
    - The edit page has `getHeaderActions(): []`.
    - No bulk delete.
  - `afterCreate` and `afterSave` call `MarketplaceCache::flush()`.
- [X] T053 [US5] `LinksRelationManager` + `BM/Actions/SaveSchoolLink.php`:
  - `SaveSchoolLink`:
    - Re-checks `SCHOOLS_MANAGE`.
    - Requires `https://` on both urls.
    - `shows=resolved` only when there is a resolved url.
    - The year must sit in the stage, and the track must belong to the year.
    - Derives `country` and `grade_level_id` itself.
  - Every inline column has `->updateStateUsing(fn … => SaveSchoolLink)` plus `->rules()`.
  - Create and edit go through `->using()`.
  - An open-report count column, and a «تم الحل» action through `BM/Actions/ResolveLinkReports.php`.
- [X] T054 [US5] The book file lifecycle (A2): `BM/Actions/StoreSchoolBook.php`, `ReplaceSchoolBookFile.php`, `DeleteSchoolBook.php`.
  - The form field is `pdf`, with `storeFiles(false)->disk('local')`.
  - The Action:
    - Takes a `TemporaryUploadedFile`, and refuses a string.
    - Checks the `%PDF-` bytes and ≤ 50 MB.
    - Writes a fresh copy at `school-books/{ulid}.pdf`.
  - Replace:
    - A conditional `UPDATE … WHERE file_path=$old`. On a zero count, delete the new file and refuse.
    - The old file is deleted after commit.
    - A try/catch deletes the new file on any exception.
    - A failed `delete()` is logged without `getMessage()`.
  - `BooksRelationManager`: `CreateAction`, `EditAction` and `DeleteAction` each `->using()` these Actions. **No bulk delete.**
- [X] T055 [US5] `BM/Jobs/PruneOrphanSchoolBookFiles.php`:
  - List the files first, then read every row, inactive ones included.
  - Delete orphan files older than 1 hour, and `livewire-tmp` files older than 24 hours.
  - Runs nightly on the `maintenance` queue, `onOneServer`, scheduled in `backend/routes/console.php`.
- [X] T056 [US5] Two more screens:
  - `GeneralLinkResource`: `school_id IS NULL`, saved through `SaveSchoolLink`.
  - `TracksRelationManager` on `SchoolYearResource`:
    - The name is translatable, the slug is create-only, and the year is fixed.
    - No delete or bulk delete, and both delete authorisation responses deny.
    - Flushes the cache on save.
- [X] T057 [P] [US5] `T/Schools/SchoolBookFilesTest.php` (`Storage::fake('local')`):
  - Store.
  - Replace: the old file is gone, and files == rows.
  - Two replaces racing (simulate by changing `file_path` between the read and the update): the loser leaves no file.
  - A transaction exception: the old file stays, and no new file is left behind.
  - Delete.
  - Non-PDF bytes, a file over 50 MB, or a string path → refused.
  - Prune deletes orphans and old `livewire-tmp` files, and keeps fresh and referenced ones.
- [X] T058 [P] [US5] `T/Schools/SchoolAdminTest.php` (Livewire, finance-staff reader):
  - Refused on every resource, relation manager, action and inline column.
  - The super admin edits a link inline, and `/books` shows it.
  - `javascript:` and `http://` are refused, both inline and in the form.
  - A hidden school is gone from `/signup/schools`, but a linked student keeps it.
  - No delete for a school or a track, even for the super admin.
  - Saving without touching a translatable name keeps the Arabic name, not `[object Object]`.

---

## Phase 8: US6 — ولي الأمر يشوف كتب ابنه (P2)

**Independent test**: a guardian holding `books` sees the child's shelf. Without it, or with a pending or revoked relation, they get the same 404.

- [ ] T059 [US6] `GuardianPermission::Books` (A5):
  - The enum case and its label; `values()` includes it.
  - A migration grants it to every `active` relation (copy `2026_09_28_000600`).
  - Add it to the label map in the guardian permission editing UI.
- [ ] T060 [US6] `BookShelf::forChild(User $guardian, string $studentUuid)`:
  - Resolves through `GuardianDirectory::childrenOf($guardian, GuardianPermission::Books)`.
  - The same 404 for «not yours» and «doesn't exist».
  - The guardian branch of `SchoolBookPolicy::view`: allowed when any child who granted `books` has a shelf that allows the book.
  - `GET /books/child?student=`, 422 when `student` is missing.
  - A guardian may report a link for their child.
- [ ] T061 [US6] Frontend:
  - `ChildBooksCard.tsx` goes into `ChildCards` with the key `books`, so the existing grant gate and `PermissionMissingNote` apply. Add its label.
  - `/books` for a guardian:
    - A `ChildSwitcher`. Move it and `selectableChildren` to a shared location first.
    - `?student=` preselects the child.
    - A note for children added by name only.
- [ ] T062 [P] [US6] `T/Schools/GuardianShelfTest.php`:
  - With the grant → the same payload as the child.
  - The student revoked `books` → 404.
  - A pending or revoked relation, or another family's child → 404.
  - Opening a PDF: own child's → 200; another track's → 404.
  - The migration grants `books` to existing active relations only.
- [ ] T063 [P] [US6] Vitest:
  - `ChildBooksCard`.
  - `dashboard/page.test.tsx`: the guardian answer includes `/books/child`, and the «غير ممنوح» count is updated on purpose.

---

## Phase 9: US7 — المدرس يشوف كتب مواده في مدارسه (P3)

**Independent test**: an **approved** preparatory maths teacher with two schools sees books from both. A pending, rejected or suspended teacher gets `not_offered`.

- [ ] T064 [US7] `BookShelf::teacherProfileOf(User)`, the one read of the profile:
  - `withoutWorkspaceScope()` plus a comment.
  - Requires `approval_status = approved` (A4).
  - Also `forTeacher(User)` and the teacher branch of the policy.
- [ ] T065 [US7] `GET/PUT /teacher/schools`:
  - `SyncTeacherSchools`, plus its Request and Controller.
  - GET returns `{uuid, name, is_active}`.
  - PUT accepts visible schools, plus hidden schools the teacher is already linked to.
  - Not locked while the profile is under review.
  - Reads the profile through `teacherProfileOf`, minus the approval requirement, so an applicant can save schools before approval.
- [ ] T066 [US7] Frontend:
  - A «مدارسي» card:
    - Loads its own data and has its own success message.
    - A `Combobox`-based multi-pick, or `MultiSelectField`.
    - An anchor id.
  - `/books` for a teacher, grouped by school.
  - The `needs_school` empty state links to that anchor.
- [ ] T067 [P] [US7] `T/Schools/TeacherShelfTest.php`:
  - Filtering by stage and subject; a book with no subject is shown.
  - Another subject's PDF → 404.
  - Pending, rejected or suspended → `not_offered`, and the PDF → 404.
  - A co-teacher whose current workspace differs from the profile's still sees the books.
  - An assistant without a profile → `not_offered`.
  - Schools are absent from `ShowPublicTeacher`.
  - Saving works under review, and a hidden linked school can be kept.
- [ ] T068 [P] [US7] Vitest for «مدارسي» and the teacher's `/books` view.

---

## Phase 10: Polish

- [X] T069 Personal data (A9):
  - `IdentityPersonalData`, new category `student_school`:
    - Export the school and track names.
    - `erase()` nulls both columns.
    - Its seeder row has `owning_module=identity` and `erasure_mode=Anonymise`.
  - `BM/Support/SchoolsPersonalData.php`, tagged as a personal-data owner:
    - Categories `school_suggestion`, `broken_link_report`, `teacher_school`, all `Delete`.
    - `retain_days=365` for decided suggestions and resolved reports.
    - `expire()` honours `$exemptUserIds` and skips pending suggestions.
    - Admin columns are nulled when the admin's data is erased.
    - `teacher_school` is read through a `DB::table` join.
  - Seeder rows, plus a backfill migration calling `DataCategorySeeder::run()`.
- [ ] T070 [P] `T/Schools/SchoolsPersonalDataTest.php`:
  - Export and erase, per category.
  - `ErasureModeAgreementTest` and `PersonalDataContractCoverageTest` stay green.
  - A user under legal hold is not expired.
- [ ] T071 [P] Docs:
  - `docs/README.md`: the module, its endpoints, the permission.
  - `docs/erd.md`.
  - `docs/gotchas/` entries:
    - `BookShelf` is the only shelf predicate.
    - Book files are written only by the four Actions, with `storeFiles(false)`.
    - Production CSP blocks a PDF in a blob iframe.
    - The shelf is not a lock: only freely shareable material may be uploaded.
- [ ] T072 Gates, run once:
  - `pint --test`, `phpstan`, `tsc`.
  - `pest tests/Feature/Schools tests/Feature/Identity tests/Feature/Marketplace tests/Feature/Compliance tests/Feature/Notifications tests/Feature/Analytics` — whole modules, because a rule change runs the whole module.
  - `vitest` on the touched directories.
  - The full suite runs on CI.
- [ ] T073 Walk the quickstart, including the SC-007 file count. Before merging, open a book on a **real Android Chrome and iOS Safari** against a production build (A1).

---

## Dependencies

```
Setup → Foundational ─┬─ US1 ─┬─ US3
                      │       └─ US4
                      ├─ US2 ─┬─ US6
                      │       └─ US7
                      └─ US5
```

- US2 tests use factories, so they don't need US5's admin upload.
- US6 and US7 need US2's `BookShelf` and `SchoolBookPolicy`.

## Parallel examples

- Foundational, after T007: T008, T010, T013 and T014 together.
- US1: T023 (Combobox) beside T018–T022, then T026, T027 and T028 together.
- US2: T033 and T034 beside T029–T032, then T038–T042.
- After Foundational: US1, US2 and US5 can run as three lanes.

## Implementation strategy

1. MVP = Setup + Foundational + US1 + US2 + US3. The school is required for QA, so a student whose school isn't listed must be able to type it, and that is US3.
2. Then US5, then US4, then US6, then US7.
3. Each phase ends green on its own tests. The full suite runs on CI before merging.
