# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

Educational multi-tenant SaaS (courses → enrollment → exams → certificates → manual payments).
Monorepo: `backend/` (Laravel 13, PHP 8.5, modular monolith), `frontend/` (Next.js 15 App Router), `docker/`, `docs/`.
`AGENTS.md` holds the same command reference; `docs/README.md` has the module/endpoint/permission tables and `docs/erd.md` the schema.

## Commands

All backend commands run from `backend/`:

```bash
php vendor/bin/pest                              # all tests (120)
php vendor/bin/pest tests/Feature/Learning       # one directory
php vendor/bin/pest --filter="lesson"            # one test by name
php vendor/bin/pest --coverage                   # needs pcov/xdebug
./vendor/bin/pint                                # fix PSR-12 style (--test to check only)
./vendor/bin/phpstan analyse                     # Larastan level 8 (phpstan.neon) — see note below
php artisan migrate:fresh --seed                 # reset DB + roles/permissions + demo data
php artisan storage:link                         # once per checkout — serves uploaded receipts at /storage
php artisan serve                                # API on :8000, Filament on /admin, Horizon on /horizon
php artisan scribe:generate                      # regenerate /docs from route annotations
```

Frontend (`frontend/`): `npm run dev` (:3000, rewrites `/api/*` → `localhost:8000`), `npm run build`, `npx tsc --noEmit`, `npm test` (vitest + jsdom, ~2s, no build and no servers), `npm run test:e2e` (Playwright — builds for production, needs both servers).

Local dev uses SQLite; tests use in-memory SQLite with `SCOUT_DRIVER=null` (see `phpunit.xml`). Production is MySQL + Redis + Meilisearch. **SQLite hides column-width bugs** (it stores any integer in an `unsignedInteger` column) — check the migration when writing numeric values that MySQL would reject in strict mode.

`phpstan.neon` runs Larastan at level 8 over `app/` and `database/`, and the tree is clean — keep it that way. It reads every module's `Database/Migrations` directory to type model properties, so a new module must be listed there too.

## Architecture

### Module system

Modules live in `backend/app/Modules/{Name}/` and are **auto-discovered** by `App\Shared\Modules\ModulesServiceProvider` — it scans the directory and registers each `{Name}ServiceProvider` extending `App\Shared\Modules\Module`. Never register a module provider manually in `bootstrap/providers.php`.

The base `Module` class auto-loads, per module:
- `routes/api.php` → auto-prefixed `/api/v1` with the `api` middleware group (root `routes/api.php` is intentionally empty)
- `routes/web.php` → `web` group
- `Database/migrations/`, `Database/factories/`

Model factories currently live centrally in `backend/database/factories/Modules/{Module}/` (namespace `Database\Factories\Modules\{Module}`), not inside the module.

Cross-module coupling goes through **events**, not direct calls into another module's actions. Listeners are wired with `Event::listen()` in the subscribing module's provider `boot()` — there is no `EventServiceProvider`. Key chains:

- `PaymentApproved` → `Payments\Listeners\CreateEnrollmentFromOrder` → `EnrollmentCreated` → `Notifications\Listeners\NotifyStudentEnrolled` → `DispatchNotification`
- `CourseCompleted` → `Certificates\Listeners\IssueCertificateIfEligible` (idempotent) → `CertificateIssued` → notification. **Only** course completion issues the course certificate (owner decision 2026-09-25); a passed exam reaches it by completing its exam item — `ExamSubmitted` / `ExamPassed` → `Learning\Listeners\CompleteExamLessonOnSubmission` → `CourseCompleted` on the last item
- `WorkspaceCreated` → `Tenancy\Listeners\SeedDefaultRoles`

### Multi-tenancy

Single database, partitioned by `workspace_id`. Three moving parts:

1. `BelongsToWorkspace` trait — adds the `WorkspaceScope` global scope and auto-fills `workspace_id` on create. **Every tenant-owned model must use it.**
2. `WorkspaceScope` — filters queries by the current workspace; skipped entirely when the context resolves to `null` (Super Admin operating globally). Bypass deliberately with `withoutWorkspaceScope()` or `WorkspaceContext::withoutScope()`.
3. `WorkspaceContext` — resolves the current workspace from the session key `workspace_id`, falling back to `users.last_workspace_id`. The `EnsureCurrentWorkspace` middleware (in the `api` group and the Filament panel's `authMiddleware`) also pushes that id into spatie's `PermissionRegistrar` team id.

`WorkspaceContext` is an **application-wide singleton that caches its resolution**, so outside an HTTP request never call `set()`: a queued job or console command that does leaks its workspace into whatever the same worker handles next. Use `forWorkspace($workspace, fn () => ...)`, which restores the previous context (and team id) afterwards. In tests, the first call to `id()` freezes the resolution — query tenant models only after `Sanctum::actingAs()` / `setCurrentWorkspace()`.

Validation is a second bypass route: Laravel's `exists` rule is a raw query, so use `App\Shared\Support\WorkspaceRules::exists('table')` instead of `'exists:table,id'` for any tenant-owned table. Scout is a third — `Model::search()` hits the engine outside global scopes and must be given an explicit `->where('workspace_id', ...)`.

spatie/permission runs in **team mode with `team_id = workspace_id`**, so role/permission checks are meaningless until the team id is set — that is why tests must go through `WorkspaceContext::set()` or the `WithWorkspace` helpers. Super Admin is the platform-level `users.is_super_admin` flag, not a tenant role.

### Conventions

- Business logic lives in `Actions/` (`App\Shared\Actions\Action`, one public `handle()`), never in controllers. Controllers: validate via a Form Request → build a DTO → call an Action → return an API Resource. Controllers extend `App\Http\Controllers\Controller` and read the authenticated user via `$this->currentUser($request)`.
- Factories are resolved centrally by `AppServiceProvider::guessFactoryName()` (`App\Modules\X\Models\Y` → `Database\Factories\Modules\X\YFactory`); models don't override `newFactory()`.
- DTOs extend `App\Shared\Data\DataTransferObject` (readonly promoted props, `fromArray()` named constructor).
- Every file is `declare(strict_types=1);`.
- Business rules configured on a model (attempt limits, timers, sequencing) must be enforced in the Action that performs the operation, not only validated on the way in — the Action is the single entry point that seeders, Filament and the API share.
- Models use `HasUuid`: `getRouteKeyName()` is `uuid`, so routes and API payloads expose `uuid`, never the autoincrement id.
- Authorization is policy-based (`{Module}/Policies/`) and permission names come from `Tenancy\Support\Permissions` / role names from `Tenancy\Support\Roles` constants — do not hardcode permission strings.
- Payments go through `Payments\Contracts\PaymentProviderInterface`; `ManualTransferProvider` is the only MVP implementation. Adding a provider must not require changing order/enrollment logic.
- **Notifications go through `Notifications\Actions\DispatchNotification` and nothing else.** Business logic names a recipient and a `NotificationType` — never a channel. Channels implement `NotificationChannelInterface` and are registered with one `->tag('notification.channels')` line; `InAppChannel` and `WhatsAppChannel` are implemented (email/Telegram/SMS/push are known values marked unimplemented). `ProviderAgnosticTest` fails the build if any `Actions/` file names a channel or provider — which is why `default_country_code` sits at the top of `config/notifications.php` and not under its `whatsapp` block: the Action that normalises a phone number may not name a channel to read its own setting.
- API auth is Sanctum bearer tokens; the Filament `/admin` panel is session-based and gated by `EnsureFilamentAccess`.

### Tests

Pest, `RefreshDatabase` for all suites, plus the `Tests\Support\WithWorkspace` trait auto-applied to `Feature` (`createWorkspaceWithOwner()`, `addWorkspaceMember()`). Feature tests are the primary safety net — the critical paths listed in `AGENTS.md` (workspace isolation, permissions, enrollment/lesson gating, exam grading, certificate issuance + verification, payment approval → enrollment) must stay green.

## Gotchas

The rules live in `docs/gotchas/<area>.md`: each with its failure story, the measurement and the reasoning. **Before changing code in an area, read its file** — when it is long, grep it for the class, column or route you are about to touch. Several of these defects shipped twice because somebody acted without reading.

| Read | before touching |
|---|---|
| [`docs/gotchas/tenancy.md`](docs/gotchas/tenancy.md) | `Modules/Tenancy/`, any policy, `WorkspaceScope`/`WorkspaceContext`, Filament resources, platform-permission reads and writes |
| [`docs/gotchas/identity.md`](docs/gotchas/identity.md) | `Modules/Identity/`, auth, two-factor, devices, auth sessions |
| [`docs/gotchas/marketplace.md`](docs/gotchas/marketplace.md) | `Modules/Marketplace/`, public listing, subjects/stages/school years, signup forms |
| [`docs/gotchas/courses.md`](docs/gotchas/courses.md) | `Modules/Courses/`, `Modules/Learning/`, cohorts, lesson doors, progress |
| [`docs/gotchas/assessments.md`](docs/gotchas/assessments.md) | `Modules/Assessments/`, exams, the question bank, practice, study rooms |
| [`docs/gotchas/live-sessions.md`](docs/gotchas/live-sessions.md) | `Modules/LiveSessions/`, LiveKit, join tickets, the room UI, attendance |
| [`docs/gotchas/media.md`](docs/gotchas/media.md) | `Modules/Media/`, Bunny/R2, recording ingest, the video player |
| [`docs/gotchas/billing.md`](docs/gotchas/billing.md) | `Modules/Billing/`, `Modules/Payments/`, credits, withholding, webhooks, subscriptions |
| [`docs/gotchas/settlement.md`](docs/gotchas/settlement.md) | `Modules/Settlement/`, teaching units, the ledger, payouts |
| [`docs/gotchas/notifications.md`](docs/gotchas/notifications.md) | `Modules/Notifications/`, templates, WhatsApp, push, guardian fan-out |
| [`docs/gotchas/community.md`](docs/gotchas/community.md) | `Modules/Community/`, `Modules/Gamification/`, Reverb/Echo, feature flags |
| [`docs/gotchas/compliance.md`](docs/gotchas/compliance.md) | `Modules/Compliance/`, retention sweeps, data requests, legal holds, teacher exit |
| [`docs/gotchas/schools.md`](docs/gotchas/schools.md) | `Modules/Schools/`, the signup school picker, `/books`, the book files, the teacher's schools |
| [`docs/gotchas/frontend.md`](docs/gotchas/frontend.md) | anything under `frontend/src/` |
| [`docs/gotchas/http-and-security.md`](docs/gotchas/http-and-security.md) | routes, middleware, rate limiters, API response shapes, logging |
| [`docs/gotchas/database.md`](docs/gotchas/database.md) | any migration, seeder, raw query, Eloquent relation or runtime catalogue |
| [`docs/gotchas/deploy-ops.md`](docs/gotchas/deploy-ops.md) | `docker/`, `scripts/`, Horizon, the scheduler, env and secrets, dependencies |
| [`docs/gotchas/testing.md`](docs/gotchas/testing.md) | writing or debugging any test |

**A new rule goes into its area file, never here.** This file is loaded into every session, so it holds only what can be broken from anywhere:

- **Scope:** `WorkspaceScope` is inert for guests AND for students (null context), so the policy or the Action is the guard. A resolved context proves nothing about membership: «a member» is a `workspace_members` row, and that table carries students too, so «staff» is the pivot ROLE.
- **Confined assistants:** every staff door on a course, a student or a room also asks `AssistantScopeDirectory` (`mayActOnCourse()` / `mayActOnStudent()`), and a list is narrowed in the query (`scopedCourseIdsFor()`: `null` is unconfined, `[]` is nothing).
- **Platform permissions** are held by no tenant role. In Filament v5 a missing policy method means ALLOW, and a list never calls the row policy.
- **Claims** (seats, attempts, captures) are one conditional `UPDATE`, never read-then-write. `lockForUpdate()` is a no-op on SQLite, so a local test of it proves nothing.
- **Money** is integer minor units; `(int) null` is `0`, and that has been a plan's duration and a platform row.
- **MySQL differs from the tests' SQLite:** identifiers over 64 characters, column widths, strict mode, a string compared with an integer key. `nightly.yml` runs the suite on MySQL.
- **A migration's new column** goes into `$fillable` (or is deliberately claimed elsewhere), and a new table holding personal data into the module's `*PersonalData`.
- **A catalogue row a release adds** never reaches an existing database without a migration.
- **In a job, a listener or a command** use `WorkspaceContext::forWorkspace()`, never `set()` or `forget()`.
- **Never log `$exception->getMessage()`** from a query, and never show a raw error to a person.
- **Whether an email has an account** is told to nobody who is only asking (`RefusesTakenEmailLast`), never by a `unique:users` rule.
- **Frontend:** Arabic and RTL only; colours come from `@theme` tokens, and an undefined token paints nothing, silently; counted nouns go through `counted()`; times through `useViewerTimeZone()`; an endpoint or page nothing links to is a feature nobody has.
- **Never run two pest suites at once**, nor `npm run build` beside `npm run dev`.
