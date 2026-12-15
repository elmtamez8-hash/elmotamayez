# Implementation Plan: مدرسة الطالب وكتبه

**Branch**: `041-school-books` | **Date**: 2026-12-15 | **Spec**: [spec.md](spec.md)

**Input**: Feature specification from `specs/041-school-books/spec.md`

## Summary

١. **وحدة جديدة `Schools`**:
- قايمة مدارس تبع المنصة، مربوطة بالمراحل.
- لينكات كتب لكل مدرسة، على المرحلة أو الصف أو المسار، ولينكات عامة لكل الدولة.
- كتب PDF متخزنة على القرص الخاص، وأي ملف ما يفضلش على السيرفر من غير كتاب.
- اقتراحات مدارس بيراجعها الأدمن.

٢. **وحدة Identity**:
- `student_profiles` بيزيد عليه عمودين: المدرسة والمسار.
- التسجيل والإعدادات بيطلبوهم من طلاب قطر.
- `/auth/me` بيرجّع حالتهم.

٣. **وحدة Marketplace**: مسارات الصفوف جنب `school_years`.

٤. **في الواجهة**:
- قايمة منسدلة بتدوّر بالكتابة (أول واحدة في المشروع).
- صفحة `/books` («كتبي») للطالب وولي الأمر والمدرس.
- كارت في لوحة الطالب، وكارت لكل ابن في لوحة ولي الأمر.
- خانة «مدارسي» للمدرس.

كل قرار ومصدره في الكود مكتوب في [research.md](research.md).

## Technical Context

**Language/Version**: PHP 8.5 / Laravel 13، وTypeScript / Next.js 15

**Primary Dependencies**: Filament v5، وLivewire 4 (الرفع المؤقت)، وspatie/laravel-translatable، وspatie/permission (الفرق). مفيش مكتبة جديدة.

**Storage**: MySQL (الإنتاج) وSQLite (التطوير والاختبارات). والـ PDF على قرص `local` الخاص (`storage/app/private/school-books`).

**Testing**: Pest (Feature)، وvitest + jsdom.

**Target Platform**: الـ VPS الحالي (Docker: nginx + php-fpm + next).

**Project Type**: web (backend + frontend).

**Performance Goals**:
- `/books`: عدد استعلامات ثابت، مهما كان عدد اللينكات والكتب (اختبار ميزانية).
- `/signup/schools`: كاش.

**Constraints**:
- الـ PDF أقصاه ٥٠ ميجا، فحدود PHP وLivewire بتترفع (R8).
- مفيش ملف من غير صف، ولا صف من غير ملف.
- العربي فقط، ومن اليمين للشمال.

**Scale/Scope**: عشرات المدارس، ومئات اللينكات، وكتب بالمئات.

## Constitution Check

| المبدأ | الحكم |
|---|---|
| I. عزل المستأجرين | ✅ التصنيف موثّق في research R2.<br>• **(ب)**: صلاحية منصة `SCHOOLS_MANAGE`، واختبار إن صاحب المساحة بيترد بـ 403 (`PlatformReferenceAccessTest`).<br>• **(أ)**: اختبار إن المدرس ما يشوفش مدرسة طالب، وإن الطالب ليه مدرسة واحدة.<br>• **تجاوز النطاق**: `withoutWorkspaceScope()` على `TeacherProfile` في `school_teacher` عليه تعليق واختبار. |
| II. المنطق في الـ Actions | ✅ كل كتابة في Action: التسجيل، و`UpdateStudentStudies` (نقلناها من الكنترولر)، والاقتراح والقرارات، والكتب، والبلاغ، ومدارس المدرس. وشاشات `/admin` بتستدعي نفس الـ Actions. |
| III. استقلال الوحدات | ✅ Identity بتتكلم مع Schools عن طريق عقد `Shared\Contracts\SchoolDirectory`، مش بالـ Actions. واستيراد موديلات Marketplace جوه Identity موجود من قبل كده (`StudentProfile.php:8-10` و`RegisterStudentRequest.php:8-10`)، ومش بنزوّد عليه غير موديل المسار. والوحدة الجديدة بتتضاف لـ `phpstan.neon`. والمايجريشن في `Database/Migrations`. |
| IV. البوابات الآلية | ✅ pest على الوحدات اللي اتلمست، وpint وphpstan وtsc وvitest. والحزمة الكاملة على GitHub. |
| V. الصلاحيات | ✅ `Permissions::SCHOOLS_MANAGE`. وسياسات `SchoolPolicy` و`SchoolBookPolicy`. وكل `Action::make()` في `/admin` عليه `->authorize()`. |
| VI. العقود الظاهرة | ✅ `uuid` بس، وكل الردود عن طريق Resources، وكل الإضافات على المسارات القديمة بتضيف حقول من غير ما تكسر حاجة. |

**Re-check بعد التصميم**: الحكم زي ما هو. الحاجة الوحيدة اللي محتاجة تبرير (Complexity Tracking) هي الوحدة الجديدة.

## Project Structure

### Documentation (this feature)

```text
specs/041-school-books/
├── spec.md · seed-source.md · plan.md · research.md · data-model.md · quickstart.md
├── contracts/api.md
├── checklists/requirements.md
└── tasks.md            # /speckit-tasks
```

### Source Code (repository root)

```text
backend/app/Modules/Schools/                      # جديد
├── SchoolsServiceProvider.php                    # policies, SchoolDirectory binding, personal-data tag, schedule
├── Models/{School,SchoolLink,SchoolBook,SchoolSuggestion,SchoolLinkReport}.php
├── Actions/{SuggestSchool,ApproveSchoolSuggestion,MergeSchoolSuggestion,RejectSchoolSuggestion,
│           StoreSchoolBook,ReplaceSchoolBookFile,DeleteSchoolBook,ReportBrokenLink,
│           SyncTeacherSchools}.php
├── Support/{BookShelf,EloquentSchoolDirectory,SchoolNameNormalizer,SchoolsSettings,SchoolsPersonalData}.php
├── Policies/{SchoolPolicy,SchoolBookPolicy}.php
├── Jobs/PruneOrphanSchoolBookFiles.php
├── Http/{Controllers,Requests,Resources}/…
├── Filament/Resources/{SchoolResource(+RelationManagers),GeneralLinkResource,SchoolSuggestionResource}.php
├── Database/{Migrations,Seeders/SchoolsSeeder.php}
└── routes/api.php
backend/app/Shared/Contracts/SchoolDirectory.php  # جديد
backend/app/Modules/Identity/…                    # RegisterStudentRequest/Data/Action, StudentProfileController→UpdateStudentStudies, UserResource, IdentityPersonalData, migration
backend/app/Modules/Marketplace/…                 # school_year_tracks + model + RelationManager على SchoolYearResource + ListSchoolYears + TaxonomySeeder
backend/app/Modules/Tenancy/Support/{Permissions,PlatformSettings}.php
backend/app/Modules/Notifications/Support/{NotificationType,NotificationCategory}.php + NotificationTemplateSeeder
backend/config/livewire.php (جديد) · docker/backend.Dockerfile (حدود الرفع) · phpstan.neon
frontend/src/components/ui/Combobox.tsx           # جديد: قايمة منسدلة بتدوّر بالكتابة
frontend/src/components/marketplace/{StudentSignupForm,SchoolField}.tsx
frontend/src/app/(app)/(shell)/books/page.tsx     # جديد: «كتبي»
frontend/src/app/(app)/(shell)/dashboard/cards/{BooksCard,ChildBooksCard}.tsx
frontend/src/app/(app)/(shell)/settings/profile/page.tsx   # المدرسة والمسار للطالب، و«مدارسي» للمدرس
frontend/src/lib/{books.ts,panel-nav.tsx,types.ts,public-api.ts}
docs/{README.md,erd.md,gotchas/deploy-ops.md}
```

**Structure Decision**: نفس شكل المشروع (backend + frontend). وفيه وحدة باك إند جديدة واحدة، والسبب في research R1.

## مراحل التنفيذ (لـ `/speckit-tasks`)

١. **الأساس**:
- الوحدة، والصلاحية، والإعداد، والمايجريشن، والموديلات.
- المسارات.
- الـ seed والـ backfill: المدارس الـ ١٥ واللينكات، ومسارات الحادي عشر.

٢. **US1 + US3: التسجيل والاقتراح.** حقول التسجيل، و`/signup/schools`، و`SchoolDirectory`، و`SuggestSchool`، وشاشة المراجعة، والإشعار.

٣. **US2: «كتبي» للطالب.**
- `BookShelf`، و`/books`، و`/books/{book}/file`، والسياسة.
- الصفحة والكارت، والقايمة الجانبية.

٤. **US5: الإدارة.** شاشة المدرسة بأجزائها التلاتة، واستبدال الملف ومسحه، و`PruneOrphanSchoolBookFiles`، وحدود الرفع.

٥. **US4: الطالب القديم.** الكارت، والمدرسة والمسار في الإعدادات (`UpdateStudentStudies`).

٦. **US6 + US7: ولي الأمر والمدرس.** `/books/child`، و`ChildBooksCard`، و`/teacher/schools`، و«مدارسي».

٧. **البيانات الشخصية والتوثيق.** `IdentityPersonalData` و`SchoolsPersonalData`، وصفوف `DataCategorySeeder` والـ backfill، و`docs/README.md`، و`erd.md`، و`deploy-ops.md`.

## Complexity Tracking

| Violation | Why Needed | Simpler Alternative Rejected Because |
|---|---|---|
| وحدة جديدة `Schools` | ٦ جداول ومنطق مراجعة وملفات، كلهم ملهمش علاقة بالسوق | لو اتحطت في Marketplace، المدارس هتتخلط بقوايم السوق، وكاشها هيتربط بالسوق |
| رفع حدود PHP وLivewire للرفع لـ ٥٠ ميجا | كتب المدارس عادة أكبر من ٢٠ ميجا | الرفع المباشر بالـ PUT اللي بيستخدمه `MediaAsset` معمول على إن الملف تبع مساحة مدرس (`BelongsToWorkspace`) وتبع درس |
| قايمة منسدلة بتدوّر بالكتابة، جديدة في `components/ui` | عشرات المدارس ما ينفعش تتعرض في `<select>` عادي من غير بحث | `<datalist>` ما بيربطش الاسم بالـ `uuid`، وشكله مختلف على كل متصفح |
