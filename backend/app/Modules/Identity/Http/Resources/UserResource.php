<?php

declare(strict_types=1);

namespace App\Modules\Identity\Http\Resources;

use App\Models\User;
use App\Modules\Identity\Actions\SaveAccountPhoto;
use App\Modules\Identity\Support\AccountPhoto;
use App\Modules\Marketplace\Support\SchoolYearDirectory;
use App\Modules\Tenancy\Support\Permissions;
use App\Modules\Tenancy\Support\Roles;
use App\Shared\Contracts\AssistantScopeDirectory;
use App\Shared\Contracts\SchoolDirectory;
use App\Shared\Support\WorkspaceContext;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin User */
class UserResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'uuid' => $this->uuid,
            'first_name' => $this->first_name,
            'last_name' => $this->last_name,
            'name' => $this->name,
            'email' => $this->email,
            'email_verified_at' => $this->email_verified_at,
            'status' => $this->status,
            'is_super_admin' => $this->is_super_admin,
            /*
            | مَن يملكُ أن يدخُلَ لوحةَ المنصّة — وهو سؤالٌ غيرُ `is_super_admin`.
            |
            | ⚠️ **الجوابُ من `mayAccessAdminPanel()` نفسِها التي يسألُها الباب**
            | (`EnsureFilamentAccess`)، لا من إعادةِ اشتقاقِه في TypeScript. فهي
            | تقولُ «مديرُ المنصّةِ **أو** موظّفٌ في `platform_staff`»، والثاني —
            | مسؤولُ الماليّةِ مثلاً — لا يحملُ `is_super_admin` ولا يُميَّزُ من
            | قائمةِ الصلاحيّاتِ وحدَها. فشرطٌ مكتوبٌ في الواجهةِ كانَ سيُخفي عنه
            | شاشاتِه الوحيدة، وهي عينُ عطبِ «تهجئتَينِ لسؤالٍ واحد».
            |
            | ولا يفتحُ شيئاً: `‎/admin` جلسةٌ على Laravel بحارسِها، وهذا الحقلُ
            | يقرِّرُ عرضَ لينكٍ لا دخولاً.
            */
            'may_access_admin_panel' => $this->resource->mayAccessAdminPanel(),
            /*
            | أيُّ أنواعِ البياناتِ الشخصيّةِ تخصُّ هذا الحساب — تُقرَنُ في
            | الواجهةِ بـ`data_categories.subject_roles`.
            |
            | ⚠️ **والقاعدتانِ كلتاهُما على الخادم**: «مَن يُدرِّس» هنا، و«هذه
            | الفئةُ لمن» في الجدول. والواجهةُ تتقاطعُ مجموعتَينِ وصلتاها، ولا
            | تشتقُّ قاعدةً — وهو الفرقُ بينَ قراءةِ جوابٍ وتهجئتِه ثانيةً.
            */
            'data_subject_roles' => $this->subjectRoles(),
            // FR-012: the frontend routes on this after login. Hidden on the model
            // so it never leaks through a stray ->toArray(); named here on purpose.
            'platform_role' => $this->platform_role?->value,
            'last_workspace_id' => $this->last_workspace_id,
            /*
            | The workspace this request RESOLVED, which the page then names in
            | `X-Workspace` on every call (`RefuseStaleWorkspace`). Never derived
            | from `last_workspace_id` on the client: the session key outranks the
            | column for same-origin browser traffic, so the two can disagree and
            | a header built from the column would 409 every request for ever.
            | Null for a student or guardian who is a member of nothing — no header
            | is sent then, and nothing is checked.
            */
            'current_workspace' => $this->currentWorkspace(),
            // The clock this person reads — null until their browser stamps it
            // (`PUT /me/timezone`), in which case the browser's own zone is used.
            'timezone' => $this->timezone,
            // `manual` when the person chose it in settings — the screen then
            // never replaces it with the browser's.
            'timezone_source' => $this->timezone_source,
            // Nested rather than flattened onto the root: these are true of a
            // student and of nobody else, and a null grade_level_slug on a
            // teacher's payload reads as missing data rather than as inapplicable.
            //
            // Read straight off the relation, not whenLoaded: every caller of this
            // resource passes a single user (never a collection), so the lazy load
            // is one query, and whenLoaded would silently omit the key wherever a
            // caller forgot to eager-load it.
            'student_profile' => $this->studentProfile === null ? null : [
                /*
                | ⚠️ `grade_level_slug` KEEPS ITS NAME AND BECOMES DERIVED
                | (spec 022 · FR-005). Every existing reader asks for a broad
                | stage and must keep getting one; what changed is where the
                | answer comes from — the student's YEAR, falling back to the old
                | column for anyone who registered before years existed. Renaming
                | the key would break readers for no gain; adding a second stage
                | key would be two answers to one question.
                */
                'grade_level_slug' => $this->studentProfile->stageSlug(),
                'school_year_slug' => $this->studentProfile->school_year_slug,
                'school_year_name' => app(SchoolYearDirectory::class)
                    ->nameFor($this->studentProfile->school_year_slug),
                'registered_by_parent' => $this->studentProfile->registered_by_parent,
                // The region was stored at registration and never sent back, so
                // an edit form had nothing to prefill itself with — and the
                // student would have re-picked it blind on every save.
                'region_slug' => $this->studentProfile->region?->slug,
                // Spec 041 — the school, the track, and whether they are asked.
                ...$this->schoolFields(),
            ],
            /*
            | Spec 041 · A4 — whether «كتبي» has anything to say to this account.
            | The sidebar reads THIS, never `teacher_profile_uuid` (resolved under
            | the current workspace) and never a country code of its own: the
            | answer is the Schools module's shelf, asked through the contract.
            */
            'books_available' => app(SchoolDirectory::class)->booksAvailable($this->resource),
            /*
            | صورةُ الحساب، مهما كانَ الملفُّ الذي تحملُها.
            |
            | ⚠️ هنا في الجذرِ لا داخلَ `student_profile`: «ما صورةُ هذا الحساب؟»
            | سؤالٌ صحيحٌ عن كلِّ حساب، والعمودُ الذي يجيبُه يختلفُ باختلافِ
            | الملفِّ لا باختلافِ السؤال. ومفتاحانِ — واحدٌ للمدرّسِ وآخرُ للطالبِ —
            | يعنيانِ أنّ كلَّ شاشةٍ ترسمُ صورةً تسألُ سؤالَينِ وتنسى أحدَهما.
            */
            'photo_url' => $this->accountPhotoUrl(),
            /*
            | ⚠️ «هل يستضيفُ هذا الحسابُ حصصاً؟» — لا «ما دَورُه؟» (٠٢٩ · `FR-007أ`).
            |
            | اللوحةُ تقيِّدُ به قراءةَ الحصصِ على صاحبِها (`?teacher={uuid}`
            | تحتَ «حصصي»)، وتُفرِّقُ به بينَ **مدرّسٍ بلا حصصٍ هذا الأسبوع**
            | و**مساعدٍ لا يستضيفُ شيئاً أصلاً**: جملتانِ مختلفتانِ على الشاشة،
            | وبلا الحقلِ تُرسَمُ الأولى مكانَ الثانية.
            |
            | ⚠️ ولا تحميلَ مسبقٌ يُضاف: `accountPhotoUrl()` أسفلَه يقرأُ
            | `teacherProfile` على كلِّ نداءٍ سلفاً، فالعلاقةُ محمَّلةٌ قبلَ أن
            | يصلَ هذا السطرُ وكلفتُه صفرُ استعلامات — و`whenLoaded` هنا كانت
            | ستُسقِطُ المفتاحَ عندَ كلِّ مُنادٍ لم يُحمِّل، وهو السببُ نفسُه
            | المكتوبُ فوقَ `student_profile`.
            */
            'teacher_profile_uuid' => $this->teacherProfile?->uuid,
            /*
             | ⚠️ WHAT THIS PERSON MAY DO, because the client had no way to ask.
             |
             | The panel's sidebar offered every teacher screen to every account:
             | a student signed in and was shown the course editor, the exam
             | builder, the question bank and the settlement statement. The server
             | refused all four with a 403 — this was never an authorisation hole —
             | but a menu of links that answer "forbidden" reads as a product that
             | is broken, and it teaches the reader that the app does not know who
             | they are.
             */
            'permissions' => $this->grantedPermissions(),
            /*
             | ⛔ «ظهور الكورس» على صفحةِ الإنشاءِ للمدرّسِ وحدَه (قرارُ المالك
             | 2026-09-26) — والمساعدُ يحملُ `courses.create` فلا تُجيبُ عنه
             | `permissions`. الجوابُ من `User::decidesCourseVisibilityIn()`، وهو
             | ما يسألُه `CoursePolicy::chooseVisibility()` عندَ الباب؛ صفحةُ
             | التعديلِ تقرأُ `can_change_visibility` عن الكورسِ نفسِه.
             */
            'can_choose_course_visibility' => $this->choosesCourseVisibility(),
            /*
             | ⛔ و«كورس مجاني» على صفحةِ الإنشاءِ للمدرّسِ وحدَه كذلك (قرارُ المالك
             | 2026-09-30) — الجوابُ نفسُه (`User::decidesCoursePricingIn()` يقرأُ
             | سؤالَ الظهور)، فلا استعلامَ ثانٍ. صفحةُ التعديلِ تقرأُ
             | `can_change_pricing` عن الكورسِ نفسِه.
             */
            'can_choose_course_pricing' => $this->choosesCourseVisibility(),
            /*
             | ⛔ Spec 043 — only whole-academy staff (owner, co-owner, super
             | admin) set anything «for all my students»: course-less work is the
             | owner's (FR-004). «اختبار جديد» reads this to make its course picker
             | required for everyone else; the server still refuses on its own.
             | (Replaces `is_confined_assistant`, which a colleague teacher passed.)
             */
            'acts_for_whole_academy' => $this->actsForWholeAcademy(),
            /*
             | ⚠️ `workspaces`, NOT `workplaces` — spec 025 · FR-021 draws the line
             | itself: what changes is what a PERSON reads, not what a machine
             | does. Two keys one letter apart in the payload that also carries
             | `last_workspace_id` is the mistake made once per reading. The
             | Arabic renaming lives in the interface text, where FR-012 lives.
             |
             | Purely additive, so no existing reader breaks. `uuid` and never
             | `id` (Constitution VI); `last_workspace_id` stays despite being a
             | serial, because it is a field today's clients read and dropping it
             | would break a contract for nothing.
             |
             | ⚠️ SKIPPED ENTIRELY FOR A STUDENT OR A GUARDIAN, who are the
             | majority of accounts and are members of nothing by design — the
             | premise `WorkspaceScope` rests on. Zero rows, always, so the query
             | is pure cost. The empty list is still SENT: absent and empty are
             | different answers, and the banner reads the count.
             */
            'workspaces' => $this->workplaces(),
            'created_at' => $this->created_at,
        ];
    }

    /**
     * The student's school as `/auth/me` describes it (spec 041 · T022).
     *
     * Read through `SchoolDirectory` — Identity holds the two ids and never
     * reads `schools` itself (research A8). A hidden school is still described:
     * a linked student keeps it (US5-2).
     *
     * ⚠️ `school_country` IS THE SERVER'S ANSWER, so the settings screen and the
     * card filter the list by the same country the door checks — never by a
     * dial code re-derived in the browser.
     *
     * ⚠️ THE SUGGESTION IS READ ONLY WHEN IT CAN EXIST: a pending suggestion
     * clears `school_id` in its own transaction, and picking a school deletes it
     * — so a student with a school, or outside a required country, costs nothing.
     *
     * @return array<string, mixed>
     */
    private function schoolFields(): array
    {
        $profile = $this->studentProfile;
        $schools = app(SchoolDirectory::class);
        $required = $schools->required($this->country);
        $described = $schools->describe($profile?->school_id, $profile?->school_year_track_id);

        return [
            'school' => $described['school'],
            'school_year_track' => $described['track'],
            'school_required' => $required,
            'school_country' => $this->country === null ? null : strtoupper((string) $this->country),
            'school_suggestion' => $required && $profile !== null && $profile->school_id === null
                ? $schools->pendingSuggestion((int) $this->resource->getKey())
                : null,
        ];
    }

    /**
     * The places this person works — owned or assisted at (spec 025 · FR-014).
     *
     * ⚠️ THE COUNT IS WHAT THE INTERFACE READS, and all three answers differ:
     * zero means no banner at all, one means the PLACE'S OWN NAME (never a
     * singular carved out of a plural, which keeps telling the reader there are
     * others), and more means «أماكن عملي». So this ships the name, not just a
     * number, and the banner needs no second fetch inside the shell layout.
     *
     * ⚠️ IT RIDES ON EIGHT ENDPOINTS, not just `/auth/me` — `UserResource` is
     * returned by register, registerStudent, login, me, updateProfile, the parent
     * controller and the two-factor controller. Hence the student/parent skip:
     * one query saved on every one of them, for the accounts that are most of the
     * platform.
     *
     * ⚠️ THE SKIP IS A RULE NOW, NOT ONLY A SAVING (owner decision 2026-09-26):
     * a student or parent account may not become staff — `InviteMember`,
     * `AcceptInvitation` and `UpdateWorkspaceMemberRole` all refuse it through
     * `Tenancy\Support\StaffAccounts` — so such an account has no workplace to
     * list. What it does NOT cover: rows written before that date, and accounts
     * whose `platform_role` is null, which is why the pivot filter below stays.
     *
     * @return list<array{uuid: string, name: string}>
     */
    private function workplaces(): array
    {
        return array_map(
            static fn (array $place): array => ['uuid' => $place['uuid'], 'name' => $place['name']],
            array_values($this->workplaceRows() ?? []),
        );
    }

    /**
     * The places rows keyed by workspace id, read ONCE per payload — or null for
     * a student or parent account, for whom the read is skipped (see above).
     *
     * The same rows answer «teaches» ({@see subjectRoles()}) and name the current
     * workspace when it is one of them ({@see currentWorkspace()}), so neither
     * asks the pivot or the workspace row a second time.
     *
     * @return array<int, array{uuid: string, name: string}>|null
     */
    private function workplaceRows(): ?array
    {
        if ($this->workplaceRowsRead) {
            return $this->workplaceRows;
        }

        $this->workplaceRowsRead = true;

        $role = $this->platform_role?->value;

        if ($role === 'student' || $role === 'parent') {
            return $this->workplaceRows = null;
        }

        return $this->workplaceRows = $this->resource->workspaces()
            /*
            | ⚠️ A `student` PIVOT ROW IS NOT A PLACE THIS PERSON WORKS. A teacher,
            | an invitation or a seeder can put a student INTO a workspace (six
            | such rows measured live), and `platform_role` is null for thirty-
            | seven accounts, so the skip above does not catch them. Returned
            | here, the frontend read «has workspaces» as «teaches» and hid every
            | purchase button from a real student. Same predicate, in the same
            | negative form, as `User::teachesOnPlatform()` — the server's own
            | «a teacher never buys» guard — so the screen and the door agree.
            */
            ->wherePivot('role', '!=', Roles::STUDENT)
            ->get(['workspaces.id', 'workspaces.uuid', 'workspaces.name'])
            ->mapWithKeys(fn ($workspace): array => [(int) $workspace->id => [
                'uuid' => (string) $workspace->uuid,
                'name' => (string) $workspace->name,
            ]])
            ->all();
    }

    /** @var array<int, array{uuid: string, name: string}>|null */
    private ?array $workplaceRows = null;

    private bool $workplaceRowsRead = false;

    /**
     * `User::dataSubjectRoles()`, with «teaches» taken from the places rows when
     * they were read: same relation, same `role != student` predicate, so a
     * non-empty list IS `teachesOnPlatform()`. A student or parent account
     * skipped that read, so the model asks its own question — which still
     * matters for them (rows written before the 2026-09-26 rule).
     *
     * @return list<string>
     */
    private function subjectRoles(): array
    {
        $rows = $this->workplaceRows();

        return $rows === null
            ? $this->resource->dataSubjectRoles()
            : $this->resource->dataSubjectRolesGiven($rows !== []);
    }

    /**
     * The resolved workspace as `{uuid, name}`, or null.
     *
     * The same `?? last_workspace_id` fallback as {@see choosesCourseVisibility()}:
     * on the sign-in response `Auth::user()` is not yet this user, so the context
     * resolves nothing, while every later request will resolve the column.
     *
     * @return array{uuid: string, name: string}|null
     */
    private function currentWorkspace(): ?array
    {
        $workspaceId = app(WorkspaceContext::class)->id() ?? $this->resource->last_workspace_id;

        if ($workspaceId === null) {
            return null;
        }

        // One of the places already read, or the context's per-id read that
        // `RefuseStaleWorkspace` used for the same row earlier in this request.
        return $this->workplaceRows()[(int) $workspaceId]
            ?? app(WorkspaceContext::class)->summaryOf((int) $workspaceId);
    }

    /**
     * Whether this person decides a new course's visibility in the workspace
     * they are in — the same workspace `grantedPermissions()` answers about.
     * A student or parent account holds no staff row (see `workplaces()`), so
     * the query is skipped for them.
     *
     * Asked ONCE per payload: the pricing flag reads the same answer.
     */
    private function choosesCourseVisibility(): bool
    {
        return $this->decidesCourses ??= $this->askDecidesCourses();
    }

    private ?bool $decidesCourses = null;

    /** Spec 043 — whether this person acts on the whole current academy. Fails closed. */
    private function actsForWholeAcademy(): bool
    {
        $role = $this->platform_role?->value;

        if ($role === 'student' || $role === 'parent') {
            return false;
        }

        $workspaceId = app(WorkspaceContext::class)->id() ?? $this->resource->last_workspace_id;

        return $workspaceId !== null
            // «May set work for no course» — the owner, a co-owner, and the
            // owner's unconfined assistant (owner decision 2026-12-21).
            && app(AssistantScopeDirectory::class)->mayActOnCourse($this->resource, (int) $workspaceId, null);
    }

    private function askDecidesCourses(): bool
    {
        $role = $this->platform_role?->value;

        if ($role === 'student' || $role === 'parent') {
            return false;
        }

        $workspaceId = app(WorkspaceContext::class)->id() ?? $this->resource->last_workspace_id;

        return $workspaceId !== null && $this->resource->decidesCourseVisibilityIn((int) $workspaceId);
    }

    /**
     * Every permission name this user holds in the workspace they are in.
     *
     * ⚠️ ASKED THROUGH THE GATE, never through spatie's `getAllPermissions()`.
     * A super admin's powers come from `users.is_super_admin` and a platform
     * officer's from `platform_staff`, and BOTH are granted by a `Gate::before`
     * hook that spatie's own accessors cannot see — so the spatie-derived list
     * hands the super admin an empty sidebar. Both layers memoise per request, so
     * walking the constants costs nothing worth caching.
     *
     * ⚠️ AND IT IS COMPUTED INSIDE `forWorkspace()`, which is what makes the
     * LOGIN response correct. spatie runs in team mode, and during `/auth/login`
     * the context resolved as a guest and froze there — the singleton caches its
     * resolution — so every check would answer false and the panel would come up
     * with an empty menu until the first reload.
     *
     * @return list<string>
     */
    private function grantedPermissions(): array
    {
        $user = $this->resource;

        $resolve = static function () use ($user): array {
            /*
            | ⚠️ THE LOADED RELATIONS ARE DROPPED FIRST, and without this line the
            | answer is whichever workspace was asked about EARLIER in the same
            | process. spatie reads `$user->roles`, and once Eloquent has loaded
            | that relation it hands back the same rows however the team id moves
            | underneath it. Two symptoms, both found by the tests beside this
            | file: a person who teaches at one academy and studies at another saw
            | the first one's menu at the second, and the LOGIN response — where
            | the guest-resolved context is replaced a moment later — came back
            | with an empty list.
            */
            $user->unsetRelation('roles')->unsetRelation('permissions');

            $granted = [];

            foreach (Permissions::all() as $permission) {
                if ($user->can($permission)) {
                    $granted[] = $permission;
                }
            }

            return $granted;
        };

        $workspaceId = app(WorkspaceContext::class)->id() ?? $user->last_workspace_id;

        // No workspace at all is a marketplace account, and the honest answer for
        // one is the empty list — not a guess at what they would hold somewhere.
        return $workspaceId === null
            ? $resolve()
            : app(WorkspaceContext::class)->forWorkspace((int) $workspaceId, $resolve);
    }

    /**
     * المسارُ العامُّ لصورةِ الحساب.
     *
     * ملفُّ المدرّسِ أوّلاً ثمّ ملفُّ الطالب، بنفسِ ترتيبِ
     * {@see SaveAccountPhoto} — ترتيبانِ
     * مختلفانِ يعنيانِ حساباً يرفعُ صورةً في مكانٍ وتُقرأُ من مكانٍ آخر.
     * والقاعدةُ في {@see AccountPhoto} وحدَها، وتقرؤها المحادثةُ أيضاً.
     */
    private function accountPhotoUrl(): ?string
    {
        return AccountPhoto::url($this->resource);
    }
}
