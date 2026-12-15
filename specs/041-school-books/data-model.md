# Data Model — 041

كل جدول جديد عليه `id` و`uuid` (`HasUuid`، والـ API بتكشف الـ `uuid` بس) و`timestamps`، ما عدا جداول الربط.
ومفيش أي جدول فيهم عليه `BelongsToWorkspace`؛ التصنيف بالتفصيل في research R2.
وأسماء الفهارس مكتوبة بإيدنا وأقل من ٦٤ حرف (`database.md`، آخر سطر).

## وحدة Schools (`backend/app/Modules/Schools/Database/Migrations/`)

### `schools` — صنف (ب)

| العمود | النوع | ملاحظات |
|---|---|---|
| `name` | json (مترجم `name`) | زي جيرانه في `HasTranslations`. التحقق: مطلوب، من ٢ لـ ١٢٠ حرف |
| `slug` | string(80) unique | مفتاح الـ seed، ما بيظهرش في الـ API وما بيتعدّلش (`disabledOn('edit')`) |
| `country` | char(2) | `QA` |
| `is_active` | bool default true | المخفية ما بتظهرش في القايمة، والطلاب المرتبطين بيها بيفضلوا شايفينها (US5-2) |
| `sort_order` | unsignedSmallInteger | |

- **Scope**: `scopeOfferedFor(string $country, string $stageSlug)`: `is_active` + `country` + `whereHas(stages, slug)` + المرحلة نفسها `is_active`. ده الشرط الوحيد اللي التسجيل والإعدادات والقايمة العامة بيستخدموه.
- **الحذف**: مفيش. `canDelete*` بترجع false على الـ Resource، والمدرسة بتتخفي بس، علشان `student_profiles.school_id` بيشاور عليها.

### `school_stage` (ربط بين المدرسة ومراحلها)

- `school_id` و`grade_level_id`، والاتنين مع بعض primary.
- مفيش مفتاح أجنبي على `grade_levels`، لأنها في وحدة تانية، زي نمط `region_id`.

### `school_links` — صنف (ب)

| العمود | النوع | ملاحظات |
|---|---|---|
| `school_id` | FK nullable → schools, cascadeOnDelete | NULL معناه لينك عام لكل طلاب الدولة (FR-016) |
| `country` | char(2) | لو فيه مدرسة، بيتنسخ منها |
| `grade_level_id` | unsignedBigInteger nullable, index | المرحلة. NULL مسموح بيه بس في اللينك العام |
| `school_year_id` | unsignedBigInteger nullable | لو مليان، اللينك تبع صف، وصف من المرحلة دي |
| `school_year_track_id` | unsignedBigInteger nullable | مسموح بس لو `school_year_id` مليان، والمسار تبع الصف ده |
| `title` | string(80) nullable | |
| `original_url` | string(2048) | `https://` بس |
| `resolved_url` | string(2048) nullable | `https://` بس |
| `shows` | enum(`original`,`resolved`) default `original` | `resolved` مسموح بس لو `resolved_url` مليان |
| `sort_order` | unsignedSmallInteger | |

فهرس: `school_links_school_stage_index (school_id, grade_level_id)`.

- **الرابط اللي بيتعرض**: `url()` بترجّع `shows === resolved ? resolved_url : original_url`.

### `school_books` — صنف (ب)

| العمود | النوع | ملاحظات |
|---|---|---|
| `school_id` | FK → schools, restrictOnDelete | |
| `school_year_id` | unsignedBigInteger | الصف |
| `school_year_track_id` | unsignedBigInteger nullable | |
| `subject_id` | unsignedBigInteger nullable | |
| `title` | json (مترجم) | |
| `file_path` | string(255) | `school-books/{uuid}.pdf` على قرص `local`. **ما بيطلعش في أي API** |
| `size_bytes` | unsignedInteger | MySQL في الوضع الصارم: الحد ٥٠ ميجا، يعني أقل من ٢^٣٢ ✔ |
| `is_active` | bool default true | |
| `sort_order` | unsignedSmallInteger | |

فهرس: `school_books_school_year_index (school_id, school_year_id)`.

- **Invariant (SC-007)**: كل صف ليه ملف على القرص، وكل ملف في `school-books/` ليه صف. محدش بيكتب في المجلد ده غير `StoreSchoolBook` و`ReplaceSchoolBookFile` و`DeleteSchoolBook` و`PruneOrphanSchoolBookFiles`.

### `school_suggestions` — صنف (أ)

| العمود | النوع | ملاحظات |
|---|---|---|
| `student_user_id` | unsignedBigInteger index | ده اللي بيخلّي `PersonalDataContractCoverageTest` يلاقي الوحدة |
| `name` | string(120) | زي ما الطالب كتبه |
| `normalized_name` | string(120) index | research R7 |
| `country` | char(2) | |
| `stage_slug` | string(40) | المرحلة وقت الاقتراح |
| `status` | enum(`pending`,`approved`,`merged`,`rejected`) | |
| `pending_student_user_id` | unsignedBigInteger nullable **unique** | `= student_user_id` لما الحالة pending، وNULL بعد القرار، علشان يبقى فيه اقتراح واحد مستني لكل طالب (FR-012) |
| `school_id` | FK nullable → schools | المدرسة اللي اتعملت أو اندمج فيها |
| `reason` | string(500) nullable | سبب الرفض |
| `decided_by_user_id` · `decided_at` | nullable | |

- **الحالات**: من `pending` لواحدة من `approved` أو `merged` أو `rejected`. والقرار ما بيرجعش.
  - اقتراح جديد من نفس الطالب: القديم المستني بيتحذف، والجديد بيتكتب، في نفس الـ transaction.
  - لو الطالب اختار مدرسة من القايمة: اقتراحه المستني بيتحذف (US3-6).
- **المجموعة**: `(normalized_name, stage_slug, country)` + `status = pending`.

### `school_link_reports` — صنف (أ)

| العمود | النوع | ملاحظات |
|---|---|---|
| `school_link_id` | FK → school_links, cascadeOnDelete | |
| `reporter_user_id` | unsignedBigInteger index | |
| `open_key` | unsignedTinyInteger nullable | `1` وهو مفتوح، وNULL بعد الحل |
| `resolved_at` · `resolved_by_user_id` | nullable | |

unique: `school_link_reports_open_unique (school_link_id, reporter_user_id, open_key)`.

### `school_teacher` — صنف (أ)، مالكه المدرس

- `teacher_profile_id` و`school_id`، والاتنين مع بعض primary.
- بيتقرا بـ `withoutWorkspaceScope()` على `TeacherProfile`، ومعاه تعليق واختبار.

## وحدة Marketplace

### `school_year_tracks` — صنف (ب)

| العمود | النوع | ملاحظات |
|---|---|---|
| `school_year_id` | FK → school_years, restrictOnDelete | |
| `name` | json (مترجم) | «علمي»، «أدبي» |
| `slug` | string(40) | مفتاح الـ seed، وunique مع `school_year_id` |
| `is_active` · `sort_order` | | |

- `SchoolYear::tracks()` بيرجّع `hasMany` بترتيب `sort_order`.
- حفظ أي مسار بيعمل `MarketplaceCache::flush()`.

## وحدة Identity

### `student_profiles` (مايجريشن بتضيف أعمدة)

| العمود | النوع | ملاحظات |
|---|---|---|
| `school_id` | unsignedBigInteger nullable index | من غير مفتاح أجنبي (زي `region_id`) |
| `school_year_track_id` | unsignedBigInteger nullable | |

- **`$fillable`**: الاتنين لازم يتضافوا. الحفظ الجماعي بيرمي أي عمود مش فيها من غير ما يقول (`StudentProfile.php:44-56`).
- **مدرسة الطالب الفعلية**: المدرسة بتتحسب للطالب لو:
  - `school_id` مليان.
  - ودولته في `requiredCountries()`.
  - والمدرسة بتخدم المرحلة المحسوبة من صفه. المدرسة المخفية بتتحسب برضه للطالب اللي مرتبط بيها.

  غير كده: مفيش كتب، ويظهر كارت «اختار مدرستك». والعمود نفسه ما بيتمسحش (Edge Case: طالب نقل مدرسة).
- **تغيير الصف**: لو المسار مش تبع الصف الجديد، `school_year_track_id` بيرجع NULL في نفس الكتابة.

## الكتب اللي تظهر لكل واحد (FR-017، FR-024، FR-025)

```
طالب S (مدرسته الفعلية M، صفه Y، مرحلته G، مساره T أو null، دولته C):
  links: school_id = M AND grade_level_id = G
           AND (school_year_id IS NULL
                OR (school_year_id = Y AND (track IS NULL OR track = T)))
       ∪ school_id IS NULL AND country = C              -- العامة، في الآخر
  books: school_id = M AND school_year_id = Y AND is_active
           AND (track IS NULL OR track = T)
  ترتيب العرض: اللينكات على الصف ← اللينكات على المرحلة ← الكتب ← العامة

ولي أمر لابن S بعلاقة active: نفس اللي S بيشوفه.

مدرس P (مدارسه Ms، مراحله Gs، مواده Ss):
  links: school_id ∈ Ms AND grade_level_id ∈ Gs     (بكل المسارات)
  books: school_id ∈ Ms AND stage(school_year_id) ∈ Gs AND is_active
           AND (subject_id IS NULL OR subject_id ∈ Ss)
```

`SchoolBookPolicy::view($user, $book)` بيستخدم نفس الشرط ده على الكتاب الواحد، والأدمن اللي معاه `SCHOOLS_MANAGE` بيعدّي. والشرط ده مكتوب مرة واحدة في `BookShelf`، وبيستخدمه كل من القايمة والسياسة.
