# Research — 041 مدرسة الطالب وكتبه

كل قرار هنا مبني على كود اتقرا يوم 2026-12-15، والمسار مكتوب جنبه.

## R1. الوحدة المسؤولة: وحدة جديدة `Schools`

- **Decision**: وحدة جديدة في `backend/app/Modules/Schools/`. جواها المدارس ومراحلها، ولينكات الكتب واللينكات العامة، وكتب الـ PDF، واقتراحات المدارس، وبلاغات اللينكات اللي مش شغالة، ومدارس المدرس.
  - مدرسة الطالب ومساره بيتكتبوا عمودين على `student_profiles` في وحدة Identity، زي `region_id` بالظبط: عمود `unsignedBigInteger` بفهرس، من غير مفتاح أجنبي (`2026_08_29_010200_add_region_to_student_profiles.php:29`).
  - مسارات الصفوف بتتحط جنب `school_years` في وحدة Marketplace، لأنها جزء من نفس قايمة الصفوف.
- **Rationale**:
  - Marketplace كبيرة أصلًا، والمدارس ملهاش علاقة بالسوق.
  - و`docs/gotchas/identity.md:18` بيقول: «`users` carries what every account has; anything true of one role gets its own table». و`student_profiles` هو الجدول ده بالظبط للطالب.
- **Alternatives**:
  - كل حاجة في Marketplace: اترفض لأنه بيخلط المدارس بقوايم السوق، وبيكبّر `MarketplaceCache`.
  - جدول `student_schools` منفصل: اترفض لأن الطالب ليه مدرسة واحدة بس، فعمود على ملفه أبسط.
- **Consequence**: الوحدة الجديدة لازم تتضاف لـ `phpstan.neon`، حسب الدستور §III.

## R2. التصنيف حسب الدستور §I

| الكيان | الطبقة | الحارس |
|---|---|---|
| `schools` · `school_stage` · `school_links` · `school_books` · `school_year_tracks` | مملوك للمنصة، صنف (ب): بيانات مرجعية | صلاحية منصة جديدة `Permissions::SCHOOLS_MANAGE`، متحطة في `all()` وغايبة عن كل أدوار المساحات (`RolePermissionMatrix.php:199-203`). واختبار إن صاحب المساحة بيترد بـ 403. |
| `student_profiles.school_id` / `school_year_track_id` · `school_suggestions` · `school_link_reports` | مملوك للمنصة، صنف (أ): هوية الطالب | الحارس هو إن الصف ملك المستخدم. المدرس ما بيقراهمش خالص (FR-021). وبيتغطوا باختبار (أ): مدرس ما يشوفش مدرسة طالب، والطالب ليه مدرسة واحدة. |
| `school_teacher` (مدارس المدرس) | (أ)، والمالك هنا هو المدرس | بتتقرا لصاحبها بس، وما بتطلعش في الملف العام (FR-025أ). |

`TeacherProfile` نفسه بيستخدم `BelongsToWorkspace`. عشان كده `school_teacher` بيشاور على `teacher_profile_id`، وبيتقرا بـ `withoutWorkspaceScope()` مع تعليق واختبار، حسب الدستور.

## R3. قايمة المدارس في التسجيل: قايمة كاملة والتصفية عند المتصفح

- **Decision**: `GET /signup/schools` من غير أي باراميتر. بيرجّع كل المدارس الظاهرة، كل مدرسة بالـ `uuid` والاسم والدولة وأسماء مراحلها. والمتصفح بيصفّيها على الدولة (من مفتاح التليفون، `StudentSignupForm.tsx:124`) وعلى مرحلة الصف (`grade_level_slug` راجع أصلًا مع كل صف في `/signup/school-years`).
  - الكاش تحت `MarketplaceCache::key('signup:schools')`، ونفس عدّاد الإصدار. وحفظ أي `School` أو أي ربط بمرحلة بيعمل `flush()`.
- **Rationale**:
  - `SignupTaxonomyController.php:23-25` بيقول إن مفيش مسار في التسجيل بياخد باراميتر، لأن الباراميتر بيبقى بُعد تاني للكاش.
  - العدد قليل (عشرات، ومش هيوصل لآلاف).
- **Door = screen (FR-003)**: `School::scopeOfferedFor(string $country, string $stageSlug)` هو الشرط الوحيد. الرد بيتبني منه (من غير المرحلة)، والتحقق في التسجيل وفي الإعدادات بيستخدمه بالمرحلة، زي `SchoolYear::scopeActivelyOffered` (`SchoolYear.php:74-92`).
- **Alternative**: `?stage=` على المسار. اترفض علشان قاعدة «من غير باراميتر».

## R4. المسارات (علمي / أدبي)

- **Decision**: جدول `school_year_tracks`، فيه `school_year_id` و`uuid` و`name` (مترجم، زي جيرانه) و`sort_order` و`is_active`.
  - `ListSchoolYears` بيضيف `tracks: [{uuid, name}]` لكل صف. ده تغيير بيضيف بس ومش بيكسر حاجة.
  - الطالب ليه `student_profiles.school_year_track_id`.
- **Rationale**: المالك قال إن المسار يتحدد للصف على المنصة كلها.
- **Rules**:
  - المسار لازم يبقى تبع صف الطالب، وده بيتعمل في نفس الـ `Rule` اللي فيها الصف.
  - تغيير الصف بيمسح المسار في نفس الكتابة.
  - المسار مطلوب بس لو الصف ليه مسارات ظاهرة، والطالب من دولة المدرسة فيها إجبارية.
- **Seed**: الحادي عشر بياخد «علمي» و«أدبي»، عن طريق `TaxonomySeeder::seedMissing()` ومايجريشن backfill (`docs/gotchas/database.md:17`).

## R5. الدول اللي فيها المدرسة إجبارية (FR-007)

- **Decision**: إعداد منصة اسمه `schools.required_countries`، قيمته الافتراضية `['QA']`، وبيتقرا من `SchoolsSettings::requiredCountries()`.
  - ده نفس شكل `SettlementSettings::requiredPackageComponents()` (`SettlementSettings.php:39-44`)، ونفس مفتاح `KEYS` في `PlatformSettings.php`.
  - وبيتحط في الإعدادات عن طريق مايجريشن backfill، زي `2026_09_28_000510`.

## R6. فين الطالب بيختار مدرسته

- **التسجيل**: `RegisterStudentRequest` بيضيف ٣ حقول:
  - `school_uuid`: اختياري، ولازم يعدّي `School::offeredFor(country, stageOf(school_year_slug))`.
  - `school_name`: نص، من ٢ لـ ١٢٠ حرف.
  - `school_year_track_uuid`.
  - واحد بالظبط من `school_uuid` و`school_name` مطلوب لما الدولة تكون في `requiredCountries()`. ولو الدولة غير كده، الحقول دي بتتشال قبل الـ DTO.
  - `RegisterStudent` بيكتب `school_id` و`school_year_track_id` في نفس `studentProfile()->create([...])` (`RegisterStudent.php:60-89`)، مع إضافتهم لـ `$fillable`.
  - ولو جه `school_name`، بيستدعي `SchoolDirectory::suggest()`.
- **الإعدادات**: `StudentProfileController::update` (`:45-63`) بيتنقل لـ FormRequest وAction (`UpdateStudentStudies`) بنفس القواعد. ده مطلوب حسب الدستور §II، لأن القاعدة دلوقتي مكتوبة جوه الكنترولر.
- **التواصل بين الوحدات**: Identity ما بتستدعيش Actions من Schools. بتتكلم مع عقد في `App\Shared\Contracts\SchoolDirectory` (`offeredFor`، `suggest`، `isOffered`)، وSchools هي اللي بتنفّذه وتربطه بالتطبيق. ده نفس نمط `GuardianDirectory` (`EloquentGuardianDirectory.php`).
- **Alternative**: حدث `Registered` ومستمع يعمل الاقتراح. اترفض لأن الحدث ما بيحملش الاسم المكتوب، ولأن الاقتراح لازم يتكتب في نفس اللحظة اللي الملف فيها بيقول «بدون مدرسة».

## R7. الاقتراحات ومراجعتها

- **عمود `normalized_name`**: الاسم بعد:
  - شيل المسافات الزيادة.
  - `أ/إ/آ` تبقى `ا`، و`ة` تبقى `ه`، و`ى` تبقى `ي`.
  - شيل كلمة «مدرسة» من أوله، وشيل «الابتدائية/الإعدادية/الثانوية» من آخره.

  التجميع (FR-009) بيبقى على `(normalized_name, stage_slug, country)`.
- **اقتراح واحد مستني لكل طالب**: عمود `pending_student_user_id`، nullable وunique. بيتملى وقت الإنشاء وبيتفضّى وقت القرار. MySQL بيسمح بأكتر من NULL في الـ unique (`docs/gotchas/database.md`: «A unique index carrying a nullable column does not bite»). والاقتراح الجديد بيحل محل القديم المستني في نفس الـ transaction.
- **القرار**: Actions اسمها `ApproveSchoolSuggestion` و`MergeSchoolSuggestion` و`RejectSchoolSuggestion`، وكلهم بيشتغلوا على المجموعة كلها.
  - كل واحد بيتحقق من `SCHOOLS_MANAGE` جوه الـ Action، وبيرفض القرار لو المجموعة اتقررت قبل كده.
  - وبيشتغل جوه `DB::transaction`.
  - الربط بيتم بـ UPDATE واحد على `student_profiles`، فيه `WHERE school_id IS NULL`، عشان اختيار الطالب لمدرسة من القايمة في الوقت ده يفضل زي ما هو (FR-011).
- **الشاشة**: `SchoolSuggestionResource` بيطبّق `AwaitsDecision`، زي `TeacherApplicationResource`.
  - كل زرار `Action::make()` عليه `->authorize()`، حسب `tenancy.md:29`.
  - والقايمة نفسها عليها `getEloquentQuery()`.
- **الإشعار**: نوع إشعار جديد `SchoolSuggestionDecided`، معاه قالب في `NotificationTemplateSeeder` + backfill، وتصنيف في `NotificationCategory`، واختبار سلوك (`EveryNotificationTypeIsTestedTest`).

## R8. كتب الـ PDF: تخزين خاص بيها، مش `MediaAsset`

- **Decision**: الكتاب بيتخزن على القرص الخاص `local` (`storage/app/private`) في `school-books/{uuid}.pdf`، والجدول `school_books` نفسه شايل `file_path` و`size_bytes`.
  - الرفع بيتم من `FileUpload` في `/admin`، وأقصى حجم ٥٠ ميجا (نفس `media.max_document_size_bytes`).
  - قبل الحفظ بيتأكد إن الملف PDF من البايتات الأولى، بـ `finfo` زي `LocalMediaProvider::detectMimeType`.
- **Rationale**:
  - `MediaAsset` بيستخدم `BelongsToWorkspace` (`MediaAsset.php`)، و`IssuePlaybackGrant` بيرفض أي حاجة مش درس (`:73`). والكتاب مملوك للمنصة، فإدخاله هناك يعني `workspace_id` فاضي، واستثناءات جوه نظام الصلاحيات.
  - أقرب نمط لينا هو `BoardFileController::show` (`:59-88`): قراءة بالتوكن، وبعدها `$disk->response(..., 'inline')`، مع `nosniff` و`CSP: sandbox`.
- **الحد الأقصى**: الرفع من `/admin` بيمشي عن طريق الرفع المؤقت بتاع Livewire، وده multipart، فحدود PHP بتنطبق عليه. فعلشان ٥٠ ميجا:
  - `config/livewire.php` يتعمل، و`temporary_file_upload.rules = 'file|max:51200'`. الافتراضي ١٢ ميجا، حسب توثيق Livewire 4.
  - `upload_max_filesize=55M` و`post_max_size=56M` في `docker/backend.Dockerfile:78-80`. الحالي ٢٠ و٢١ ميجا.
  - ده بيرفع الحد العام، بس كل حقل بيفضل له `maxSize` بتاعه. والسبب متسجّل في `docs/gotchas/deploy-ops.md`.
- **الاستبدال من غير ملفات زايدة (FR-015أ)**: Action اسمها `ReplaceSchoolBookFile`:
  1. الملف الجديد بيتكتب على مسار جديد.
  2. الصف بيتحدّث جوه transaction.
  3. بعد الـ commit، `DB::afterCommit` بيمسح الملف القديم.
  4. لو الـ transaction فشل، الملف الجديد بيتمسح.

  ده نفس نمط `RecordBoardExport.php:98-115` و`SaveStoreCover.php:34-71`. و`DeleteSchoolBook` بيمسح الصف، وبعدها الملف بعد الـ commit.
  - **الضمان (SC-007)**: مسح الملف بعد الـ commit ممكن يفشل. علشان كده فيه شغل ليلي `PruneOrphanSchoolBookFiles` بيقارن محتوى `school-books/` بالجدول، ويمسح أي ملف عدّى عليه أكتر من ساعة ومالوش صف. ده بيقفل الفجوة اللي `DeleteMediaAsset` ساببها مفتوحة.
  - وعلى طلب المالك: محدش بيكتب في `school-books/` غير الـ Actions دي. `FileUpload` بيرفع على مجلد مؤقت، والـ Action هي اللي بتنقل الملف لمكانه.
- **العرض**: `GET /api/v1/books/{book}/file`، وبيتحقق بـ `SchoolBookPolicy::view`. الواجهة بتجيبه بـ `api.blob()` (نفس `boards.fileBytes`)، وبتعرضه في `<iframe>` من `URL.createObjectURL`، وفيه زرار «فتح في نافذة جديدة».

## R9. ولي الأمر

- **Decision**: أي علاقة `active` فيها `student_user_id` بتفتح كتب الابن، من غير صلاحية جديدة في `GuardianPermission`.
- **Rationale**:
  - الكتب مراجعات مدرسية عامة، مش بيانات حساسة.
  - صلاحية جديدة مش هتبقى موجودة في العلاقات القديمة، لأن الصلاحيات بتتنسخ وقت الدعوة (`GuardianInvitation::permissionsFor()`). فكل ولي أمر موجود ما كانش هيشوف حاجة.
  - ولي الأمر شايف صف ابنه أصلًا (`ParentStudentRelationResource:65-70`).
- **Shape**: `GET /books/child?student={uuid}`. بيتحقق بنفس طريقة `GuardianChild::named` (`GuardianChild.php:39-54`)، لكن على أي علاقة `active` من غير صلاحية. يعني 422 لو `student` مش موجود، و403 بنفس الرد للابن اللي مش ابنك وللحساب اللي مش موجود.
- **ابن بالاسم بس**: مالوش `student_user_id`، فما بيظهرش في المبدّل بتاع الكتب. وده نفس شرط `selectableChildren()`.

## R10. المدرس

- **Decision**:
  - `GET /teacher/schools` و`PUT /teacher/schools` منفصلين عن `PUT /teacher/profile`. السبب إن الـ PUT ده بيستبدل الملف كله وبيتقفل وهو تحت المراجعة (`settings/profile/page.tsx:468-470`، `abortIfUnderReview`).
  - الكتب بتتحسب من `TeacherProfile::subjects()` و`gradeLevels()`.
  - الصف بيتقبل لو مرحلته من مراحل المدرس. والكتاب بيتقبل لو مالوش مادة، أو مادته من مواد المدرس.
  - الحق ده بيتحسب على المدارس اللي المدرس ربطها بنفسه وبس.
- **مين يشوف**: صاحب `teacher_profile_uuid`، وده `needsTeacherProfile` في `panel-nav.tsx:105`. أما المساعد أو صاحب المساحة اللي مالوش ملف مدرس، فمالوش «كتبي».

## R11. اللينكات (FR-014، FR-014أ، FR-014ب)

- **Decision**: جدول `school_links`، وفيه:
  - `school_id`: nullable، والفاضي معناه لينك عام لكل طلاب الدولة.
  - `country`.
  - `grade_level_id`: المرحلة.
  - `school_year_id`: nullable، والمليان معناه اللينك تبع صف.
  - `school_year_track_id`: nullable.
  - `title`: nullable.
  - `original_url`، و`resolved_url` (nullable)، و`shows`: إما `original` أو `resolved`.
  - `sort_order`.
- **Validation**: اللينك لازم يبدأ بـ `https://`. وأي `lpmkr=` في آخر اللينك بيتشال في الـ seed بس.
- **Admin**: `RelationManager` جوه شاشة المدرسة، والتعديل في السطر نفسه. وشاشة «لينكات عامة» لوحدها، فيها اللينكات اللي `school_id IS NULL`.
- **Broken link (FR-018)**: جدول `school_link_reports`، والرابط مفتوح لما `resolved_at IS NULL`. فيه unique على `(school_link_id, reporter_user_id, open_key)`، و`open_key` فيه `1` وهو مفتوح وNULL بعد الحل. والعدد بيظهر جنب اللينك.

## R12. البيانات الأولى (FR-022)

- **Decision**: `SchoolsSeeder` بوضعين:
  - `run()`: بيعمل overwrite.
  - `seedMissing()`: بيستخدم `firstOrCreate`، على `schools.slug` (مفتاح داخلي ما بيظهرش) وعلى `(school, stage, year, track, original_url)` للينكات.

  ومعاه مايجريشن backfill في وحدة Schools بتستدعي `seedMissing()`، والداتا من `seed-source.md`. والـ seeder ده بيتستدعى من `DatabaseSeeder` كمان.
- **رابط جميع المدارس 2027**: بيتسجّل للأندلس بنين الابتدائي بس (Assumption في spec).
- **الـ ٤ لينكات اللي رجّعت 403**: `resolved_url = null` و`shows = original`.

## R13. البيانات الشخصية (FR-019، FR-025أ)

- **Identity**:
  - `IdentityPersonalData::describe/export` بتضيف فئة `student_school`، فيها اسم المدرسة والمسار.
  - و`erase()` بيمسح العمودين.
- **Schools**: `SchoolsPersonalData`، مربوطة بالتاج `compliance.personal_data`، وفيها فئات:
  - `school_suggestion`: الاسم المكتوب.
  - `broken_link_report`.
  - `teacher_school`.

  وكل فئة ليها `export` و`erase` (حذف) و`expire`، ومعاها صف في `DataCategorySeeder` ومايجريشن backfill. ده لازم يتعمل بإيدنا، لأن `PersonalDataContractCoverageTest` مش هيلاحظ جدول جديد جوه وحدة مسجّلة (`compliance.md:15`).

## R14. `/auth/me`

- **Decision**: `student_profile` بيزيد عليه:
  - `school`: `{uuid, name}` أو null.
  - `school_year_track`: `{uuid, name}` أو null.
  - `school_required`: bool، والسيرفر بيحسبه من الدولة والإعداد. كده الدولة نفسها مش لازم تتكشف.
  - `school_suggestion`: `{name, status}` أو null.

  `UserResource.php:85-104`. الأوصاف بتتقرا من `SchoolDirectory`، بقراية واحدة لكل طلب.

---

# مراجعة الجولة الأولى (2026-12-15): ٤ وكلاء، والقرارات اللي بتلغي اللي فوق

راجع الخطة ٤ وكلاء: الصلاحيات، والملفات، والواجهة، وقاعدة البيانات. لو بند هنا بيخالف بند فوق، **اللي هنا هو الصح**.

## A1. عرض الـ PDF: pdf.js، مش iframe من blob (بيلغي جزء العرض في R8)
- سياسة الأمان في الإنتاج (`docker/nginx.prod.conf:126`) فيها `frame-src`، ومفيهاش `blob:`. فالـ iframe من blob هيطلع فاضي على الإنتاج بس. وكمان Chrome على Android ما بيعرضش PDF جوه iframe.
- **القرار**: الصفحة بترسم الكتاب بـ `pdfjs-dist`، وده موجود أصلًا (`frontend/package.json:37`، والسبورة بتستخدمه في `lib/whiteboard/pdf-pages.ts`). بنستدعي `getDocument({ url, httpHeaders: { Authorization } })`، والرسم صفحة بصفحة وقت التمرير، ومعاه مؤشر تحميل.
- زرار «تنزيل» بيجيب الملف بـ `api.blob()` ويحفظه، من غير ما يفتح نافذة جديدة.
- **الرد** (`/books/{book}/file`):
  - `application/pdf`، و`nosniff`، و`Cache-Control: private, no-cache`، و`ETag` من اسم الملف.
  - **من غير** `CSP: sandbox`، لأن pdf.js بيقرا البايتات بـ fetch.
- **قبل الدمج**: لازم يتجرّب يدوي على Android Chrome وiOS Safari بنسخة الإنتاج.

## A2. ملف الكتاب: Filament ما بيكتبش أي ملف (بيلغي R8 «FileUpload بيرفع على incoming»)
- `FileUpload` بيحفظ الملف بنفسه جوه `getState()` (`BaseFileUpload.php:1002-1048`).
- **القرار**: الحقل بيبقى `->storeFiles(false)->disk('local')->acceptedFileTypes(['application/pdf'])->maxSize(51200)`، واسمه `pdf`، مش عمود في الموديل. ده نفس نمط `GrantCreditSubscription.php:581`.
  - الـ Action بتاخد `TemporaryUploadedFile` وبترفض أي نص.
  - بتتأكد إن البايتات بتبدأ بـ `%PDF-`، وإن الحجم ٥٠ ميجا أو أقل. والرقم ده **ثابت**، مش من `media.max_document_size_bytes`.
  - وبتكتب **نسخة جديدة** (`putFileAs`، من غير rename) في `school-books/{ulid}.pdf`. الاسم جديد مع كل استبدال.
- **الاستبدال**: الـ Action بتقرا `$old` وتكتب الملف الجديد. وبعدين `UPDATE … WHERE id=? AND file_path=$old`:
  - لو العدد ١: الملف القديم بيتمسح بعد الـ commit.
  - لو العدد صفر (حد استبدله أو مسحه في نفس الوقت): الملف الجديد بيتمسح، ورسالة «الكتاب اتغيّر، أعد المحاولة».
  - ونمط الـ UPDATE المشروط ده من `RecordBoardExport.php:104-112`.
  - وفيه `try/catch` حوالين الـ transaction: لو حصل استثناء، الملف الجديد بيتمسح.
  - ولو `delete()` رجّعت false، بنسجّل الحالة من غير `getMessage()`، والتنضيف الليلي هيقفلها.
- **الحذف**: `DeleteSchoolBook` بس. مفيش `DeleteBulkAction`، والأزرار بتستخدم `CreateAction/EditAction/DeleteAction::make()->using(...)` (الـ RelationManager مالوش `handleRecordCreation`).
- **التنضيف الليلي**: بيجيب قايمة الملفات **الأول**، وبعدين يقرا كل الصفوف (بما فيها المخفية)، ويمسح أي ملف مالوش صف وعمره أكتر من ساعة. وكمان بيمسح ملفات `livewire-tmp` اللي عدّى عليها أكتر من ٢٤ ساعة.
- **Livewire** (`config/livewire.php`):
  - `temporary_file_upload.disk = 'local'`، لأن `FILESYSTEM_DISK=public` بيحط الملفات المؤقتة تحت `/storage` اللي أي حد يقدر يفتحه.
  - `rules = 'file|max:51200'`.
  - `max_upload_time = 20`.
  - ونوثّق إن ده حد عام على كل رفع في `/admin`.

## A3. الصلاحيات في `/admin` (بيكمّل R2)
- Filament v5: أي سياسة مش موجودة أو دالة ناقصة بتتعامل كـ «مسموح» (`filament/src/helpers.php:60-91`). وأي حد بيدخل اللوحة (موظف مالية أو امتثال) كان هيعدّي.
- **القرار**: كل موديل في Schools ليه سياسة بكل الدوال، وكلها بترجع `SCHOOLS_MANAGE`، ومسجّلة بـ `Gate::policy()` صريح. وكل Resource فيه `canViewAny()`، وكل Action بتكتب بتسأل الصلاحية تاني جواها.
- **الحذف**:
  - مفيش حذف لـ `School` ولا `SchoolYearTrack`. عن طريق override لـ `getDeleteAuthorizationResponse` و`getDeleteAnyAuthorizationResponse` اللي بيرجعوا deny، و`getHeaderActions(): []`، ومن غير أي زرار حذف.
  - السبب إن `Gate::before` بيعدّي السوبر أدمن، و`TaxonomyPolicy` مفيهاش `deleteAny`.
- **التعديل في السطر**: كل عمود بيتعدّل في السطر عليه `->updateStateUsing(fn … => app(SaveSchoolLink::class)->handle(...))`. لأن `updateTableColumnState` بيكتب من غير ما يسأل أي سياسة (`HasColumns.php:124-160`).
- **عرض اللينك في الواجهة**: بيترفض أي لينك مش `https:`، وعليه `rel="noopener noreferrer"`.
- **الاختبارات**: القارئ اللي بيتجرّب عليه هو موظف منصة مش أدمن (`makePlatformStaff(Roles::FINANCE_ADMIN, $owner)`) في مساحتين. صاحب المساحة اللي مش موظف بيترد من باب اللوحة نفسه، فاختباره ما بيثبتش حاجة.
- **`SchoolSuggestionResource`**: بيطبّق `decisionQueueVisible()` → `canViewAny()`.

## A4. المدرس: لازم يكون متوافق عليه (بيلغي R10 في النقطة دي)
- أي حد يقدر يسجّل كمدرس، و`TeacherProfile` بيتعمل وهو `pending`.
- **القرار**: فرع المدرس في `BookShelf` والسياسة بيطلب `approval_status = approved`. أي حالة تانية بترجع `not_offered`.
- ملف المدرس بيتجاب بطريقة واحدة بس، `BookShelf::teacherProfileOf(User)`، وفيها `withoutWorkspaceScope()` مع تعليق. والطرق التلاتة بيستخدموها.
- `/auth/me` بيرجّع `books_available` (bool) محسوب من `BookShelf`. وده اللي بيقرر يظهر «كتبي» في القايمة الجانبية أو لأ، مش `teacher_profile_uuid` المقيّد بالمساحة.
- ملحوظة: الطالب هو اللي بيختار مدرسته وصفه. فالتصفية دي عشان يشوف كتبه، **مش حماية أمنية**. والكتب مراجعات عامة.
- المساعد المحصور في كورسات معيّنة: القاعدة دي مش منطبقة عليه هنا. «كتبي» ما فيهاش بيانات طلاب، ومش مربوطة بكورس.

## A5. ولي الأمر: صلاحية جديدة `GuardianPermission::Books` (قرار المالك 2026-12-15، بيلغي R9)
- `books` بتتضاف للـ enum، و`values()` بيدّيها لكل علاقة جديدة.
- مايجريشن بيضيفها لكل علاقة `active` موجودة، زي `2026_09_28_000600_grant_messages_to_accepted_guardians.php`.
- الطالب يقدر يقفلها زي أي صلاحية تانية.
- `GuardianDirectory` مش محتاج أي دالة جديدة: `childrenOf($guardian, GuardianPermission::Books)` كفاية.
- والكارت بيتحط في `ChildCards` بمفتاح `books`، فيدخل في نفس نظام الحجب الموجود (`PermissionMissingNote`).

## A6. التسجيل والإعدادات
- **`/signup/schools`** بيرجّع `{ "required_countries": ["QA"], "schools": [...] }`، وده object صريح. تغيير الإعداد بيمسح الكاش. والواجهة بتاخد الإجبار من هنا، مش من قيمة مكتوبة في الكود.
- **الصفحة ما بتقعش**: لو مسار المدارس فشل، الصفحة بتتعامل معاه على إنه قايمة فاضية، والطالب يقدر يكتب اسم مدرسته.
- **المسارات** بتتبعت بالـ `slug` (`school_year_track_slug`)، علشان `SignupTaxonomyExposureTest` ممنوع فيه `uuid`، والمفاتيح لازم تكون في `PublicFieldAllowlist::SIGNUP_TAXONOMY`.
  - `/signup/schools` بيتضاف للاختبار ده.
  - والمدرسة بتتبعت بالـ `uuid` في جسم الطلب بس.
  - لكن رد `/signup/schools` لازم يمشي على قاعدة الاختبار. فالمدرسة بتطلع في الرد بـ `uuid` مع استثناء مكتوب في الـ allowlist بسببه.
- **`PATCH /me/student-profile` جزئي**: أي مفتاح ما اتبعتش بيفضل زي ما هو.
  - قاعدة «واحد من الاتنين، المدرسة أو اسمها» بتطبق لما الطلب يبعت مفاتيح المدرسة، أو يغيّر الصف لمرحلة تانية.
  - `school_uuid` اللي بيساوي المدرسة الحالية بيتقبل حتى لو المدرسة اتخفت.
  - والكارت بيبعت مفاتيح المدرسة بس.
- **دولة الطالب**: `student_profile.school_country` بيتحسب على السيرفر وبيرجع في `/auth/me`، علشان `SchoolField` يصفّي بيه في الإعدادات والكارت.
- **التسجيل كله في `DB::transaction`**: إنشاء الحساب، والملف، والاقتراح.

## A7. الاقتراحات
- **إنشاء الاقتراح**: `SuggestSchool` بيفضّي `school_id` في نفس الـ transaction، لأن الطالب بيقول إن مدرسته مش في القايمة.
- **الربط وقت القرار**: الطلاب اللي بيترتبطوا هم اللي لسه ليهم اقتراح مستني بس:
  `UPDATE student_profiles SET school_id=? WHERE user_id IN (SELECT student_user_id FROM school_suggestions WHERE id IN (…) AND pending_student_user_id IS NOT NULL)`
- **منع القرار المكرر**: أول جملة في الـ transaction هي:
  `UPDATE school_suggestions SET status=?, pending_student_user_id=NULL … WHERE id IN (…) AND status='pending'`
  - وعدد الصفوف اللي اتغيّرت لازم يساوي عدد المجموعة، غير كده القرار بيترفض.
  - الترتيب هنا مهم: الربط بيحصل الأول، وبعده المسح. والاتنين جوه نفس الـ transaction.
- **المراحل**: المراحل اللي الأدمن بيختارها لازم يكون فيها مرحلة المجموعة.
  - الموافقة بترفض لو فيه مدرسة بنفس الاسم بعد التوحيد في نفس الدولة، وبتقترح «دمج».
  - الإشعار بيروح بس للي اترتبطوا فعلًا.
- **شاشة المجموعات**:
  - الاستعلام: `selectRaw('MIN(id) id, normalized_name, stage_slug, country, MIN(name) name, COUNT(*) students_count, MIN(created_at) oldest_at')->groupBy(...)`، لأن MySQL بيرفض أي حاجة تانية مع `ONLY_FULL_GROUP_BY`.
  - الفهرس: `school_suggestions_queue_index (status, country, stage_slug, normalized_name)`.
- **`SchoolNameNormalizer`** بيشيل التشكيل كمان.

## A8. قاعدة البيانات
- **المفاتيح الأجنبية** (بتلغي جملة «مفيش FK بين الوحدات»):
  - `school_stage.school_id` و`school_teacher` (الاتنين): cascade.
  - `school_books.subject_id`: nullOnDelete.
  - `school_suggestions.student_user_id` و`school_link_reports.reporter_user_id`: `constrained('users')->cascadeOnDelete()`.
  - `school_suggestions.school_id`: nullOnDelete.
- **`string` مع backed enum** بدل `->enum()`، في `shows` و`status`.
- **`schools.slug`**: nullable unique، والمدارس اللي بيعملها الأدمن قيمته فيها null.
- **`school_links.seed_key`**: string(120)، nullable، unique.
- **العناوين**: `school_books.title` بقى `string(160)` عادي، والاسم المترجم فضل على `schools.name` و`school_year_tracks.name` بس.
  - شاشات تعديلهم لازم تستخدم `EditsTranslatableRecord`، أو أي حاجة شبهها في الـ RelationManager.
  - والترتيب بـ `sort_order`.
- **`sort_order`**: `default(0)`.
- **`school_link_reports`**: من غير `uuid`. بيتكتب بـ `insertOrIgnore`، وفيه `created_at` صريح.
- **`SchoolYearDirectory`**: الخريطة بتزيد عليها `id` و`grade_level_id`، علشان `BookShelf` يوصل من slug الطالب لأرقام اللينكات من غير استعلامات زيادة.
- **`ListSchoolYears` و`ListSignupSchools`**: لازم يختاروا `id`، علشان الـ eager load يشتغل.
- **الكاش**:
  - `MarketplaceCache::flush()` بيتعمل في `afterSave` و`afterCreate` بتوع `SchoolResource`، وجوه `ApproveSchoolSuggestion`.
  - السبب إن `sync()` على المراحل ما بيطلّعش `saved`.
- **ترتيب المايجريشن** (بالتواريخ):
  1. `school_year_tracks`
  2. backfill المسارات
  3. جداول Schools
  4. backfill المدارس
  5. أعمدة `student_profiles`
  6. صلاحية ولي الأمر
  7. الإعداد، وفئات البيانات، والقالب
- **حدود الوحدات**: `StudentProfile` ما عندوش علاقة `school()`. الوصف بيتقرا من `SchoolDirectory::describe()`. والربط الجماعي في `ApproveSchoolSuggestion` بيكتب في `student_profiles`، وده استثناء موثّق لأنه UPDATE واحد على عمود بتاع الوحدة دي.

## A9. البيانات الشخصية
- **`student_school`**: `owning_module=identity`، و`erasure_mode=Anonymise` زي كل فئات Identity. والسبب إن `ExecuteDataErasure::modeFor()` بيرجع `Retain` لو الأوضاع في الوحدة مختلفة، فلو غلطنا هنا مسح الطلاب كله هيقف.
- **`school_suggestion`، و`broken_link_report`، و`teacher_school`**: `Delete`.
  - `retain_days = 365`، و`expiry_behaviour = Delete` للاقتراحات المقفولة والبلاغات اللي اتحلّت.
  - `expire()` بيحترم `$exemptUserIds`، وما بيلمسش أي اقتراح مستني.
- **`decided_by_user_id` و`resolved_by_user_id`**: بيتفضّوا لما الأدمن يتمسح، زي `WhiteboardPersonalData.php:86-89`.
- **`teacher_school`**: بيتقرا بـ `DB::table` مع join على `teacher_profiles.user_id`، وبيوصل كمان للملفات المحذوفة soft delete.
- **الـ backfill**: بيستدعي `DataCategorySeeder::run()`، وده أصلًا `firstOrCreate`.

## A10. الواجهة
- **كارت الكتب**: في الفرعين، الطالب الجديد والقديم، في `StudentDashboard`. وكمان في `/enrollments`، لأن «لوحتي» بتودّي الطالب هناك.
- **«كتبي» في القايمة الجانبية**:
  - بيظهر بـ `books_available` من `/auth/me` (A4).
  - في الجروب «دراستي»، مع `labels` لكل جمهور: «كتب أبنائي» و«كتب مدارسي».
  - ومش في `QUICK_ACCESS` (الحد ٥).
- **`ChildCards`**: بمفتاح `books` (A5).
- **`SchoolField`**:
  - مكانه `components/schools/`.
  - بيدوّر بـ `matchesSearch` من `lib/search-text.ts`.
  - فيه `aria-invalid` و`id`.
  - أي خطأ في `school_*` بيفتح الحقل، وأي خطأ في حقل مش ظاهر بيروح للشريط.
- **«مدارسي»**:
  - `GET /teacher/schools` بيرجّع `{uuid, name, is_active}`.
  - الـ PUT بيقبل المدارس اللي كانت مربوطة قبل كده حتى لو اتخفت.
  - الكارت بيجيب بياناته لوحده، وليه رسالة نجاح خاصة بيه.
- **`/books`**: بيتضاف لـ `hidesFloatingChrome()`.
- **الأعداد**: بتمشي على `counted()`، والأحجام بأرقام لاتينية (`numerals.ts`).
- **رد `/books`**: كل لينك وكتاب فيه `title` (nullable) و`track_name`. والمدرس اللي ما اختارش مدارس بياخد `needs_school`.
- **زرار البلاغ**: للطالب، ولولي الأمر عن ابنه.

## A11. البلاغ والملف: رد واحد
- `/books/{book}/file` و`/books/links/{link}/report` بيردّوا 404 واحد لكل حالة رفض: مش موجود، أو مش ليك، أو مخفي. زي `BoardFileController.php:65-70`.

- **الدمج بيضيف المرحلة** (قرار المالك 2026-12-15): لو المدرسة اللي بيندمج فيها الاقتراح ما بتقدّمش مرحلة الطلاب، المرحلة بتتضاف لها في نفس الـ transaction. الهدف: مدرسة ظاهرة في نفس الدولة، وأي مرحلة. المخفية أو اللي في دولة تانية بتترفض. من غير كده كانت «الوكرة» الإعدادي + اقتراح ثانوي ملهاش غير «رفض».
- **2026-12-16 (المالك):** مادة الكتاب إجبارية عند الرفع والتعديل (`StoreSchoolBook::details()`)، والكتب القديمة اللي من غير مادة بتظهر «كل المواد» لحد ما الأدمن يحدد مادتها. وصفحة إنشاء الحساب في لوحة الأدمن بتفضل من غير سؤال المدرسة.
