# API Contracts — 041

كل المسارات دي تحت `/api/v1`. أي رفض بيرجع بالعربي، والـ 422 بيرجع أخطاء الحقول، والـ `uuid` هو بس اللي بيتكشف.

## عام (التسجيل) — `throttle:public`، من غير توكن، ومن غير باراميترات

### `GET /signup/schools`  *(جديد)*
```json
{ "required_countries": ["QA"], "schools": [ { "uuid": "…", "name": "أسامة بن زيد", "country": "QA", "stages": ["preparatory"] } ] }
```
- object صريح مش `{data}` (A6). `required_countries` هو مصدر الإجبار للواجهة.
- بيرجّع بس المدارس `is_active` اللي مرحلتها ظاهرة. والكاش هو `signup:schools`.
- `uuid` المدرسة مستثنى في `PublicFieldAllowlist` وسببه مكتوب جنبه.

### `GET /signup/school-years`  *(إضافة بس)*
- كل صف بيزيد عليه `"tracks": [ { "slug": "science", "name": "علمي" } ]`، وده بيبقى `[]` لو الصف مالوش مسارات. المسار بيتبعت بالـ `slug` مش `uuid` (A6).

## الطالب

### `POST /register/student`  *(حقول جديدة)*

| الحقل | القاعدة |
|---|---|
| `school_uuid` | `nullable`. لو موجود، لازم يبقى من `School::offeredFor(country, stage(school_year_slug))` |
| `school_name` | `nullable|string|min:2|max:120`. ما ينفعش يتبعت مع `school_uuid` |
| `school_year_track_slug` | مطلوب لو الصف ليه مسارات والدولة إجبارية، ولازم يبقى تبع الصف (A6: بالـ slug) |

- لو الدولة في `schools.required_countries`، لازم يتبعت `school_uuid` أو `school_name`. الرسالة: «اختر مدرستك أو اكتب اسمها.»
- لو الدولة غير كده، الحقول التلاتة بتتشال وما بتتخزنش.

### `PATCH /me/student-profile`  *(نفس الحقول ونفس القواعد)*
- ولو الطالب بعت `school_uuid`، اقتراحه المستني بيتحذف.

### `GET /auth/me` → `student_profile` *(إضافة بس)*
```json
"school": { "uuid": "…", "name": "…" } | null,
"school_year_track": { "slug": "science", "name": "علمي" } | null,
"school_required": true,
"school_country": "QA" | null,
"school_suggestion": { "name": "مدرسة الوكرة", "status": "pending" } | null
```
- وعلى مستوى المستخدم نفسه: `"books_available": true|false` من `BookShelf::available()` (A4).

## الكتب

### `GET /books`  *(لطالب أو لمدرس)*
```json
{
  "data": {
    "audience": "student" | "teacher",
    "state": "ready" | "needs_school" | "needs_year" | "needs_track" | "suggestion_pending" | "not_offered",
    "schools": [ { "uuid": "…", "name": "…",
                   "links": [ { "uuid": "…", "title": "…" | null, "scope": "year" | "stage", "url": "https://…",
                                "school_year_name": "…" | null, "track_name": "علمي" | null } ],
                   "books": [ { "uuid": "…", "title": "…", "subject_name": "…" | null, "school_year_name": "…",
                                "track_name": "…" | null, "size_bytes": 1234 } ] } ],
    "general_links": [ { "uuid": "…", "title": "…" | null, "url": "https://…" } ]
  }
}
```
- الشرط كله في `BookShelf` (data-model). الترتيب: لينكات الصف ← لينكات المرحلة (جوه `links`)، والكتب، والعامة في الآخر.
- الطالب بيرجعله مدرسة واحدة بالكتير، والمدرس ممكن يرجعله أكتر من مدرسة.
- الحالات:
  - `not_offered`: مش طالب في دولة المدرسة فيها إجبارية (أو لسه ولي أمر/مدرس قبل US6/US7). 200 مع بيانات فاضية، مش 403، علشان الكارت ما يكسرش الصفحة.
  - `needs_school`: مفيش مدرسة، أو مدرسته ما بتخدمش مرحلته الحالية. اللينكات العامة بتظهر.
  - `suggestion_pending`: مفيش مدرسة واقتراحه لسه مستني.
  - `needs_year` *(جديدة في التنفيذ)*: طالب قديم ليه مرحلة من غير صف. بيشوف لينكات المرحلة بس، ومن غير كتب.
  - `needs_track`: صفه ليه مسارات وهو ما اختارش. بيشوف الحاجات اللي ملهاش مسار بس (FR-023ب).
- `file_path` ما بيطلعش هنا خالص.

### `GET /books/child?student={uuid}`  *(ولي أمر — US6)*
- نفس شكل الرد، و`audience` بيبقى `"student"`.
- 422 لو `student` مش موجود.
- **404 واحد** لو مفيش علاقة `active` فيها صلاحية «الكتب» بحساب الابن ده، أو الحساب مش موجود (A11). و422 لو `student` ناقص.

### `GET /books/{book}/file`
- 200: `Content-Type: application/pdf`، و`Content-Disposition: inline`، و`X-Content-Type-Options: nosniff`، و`Cache-Control: private, no-cache`، و`ETag` = اسم الملف (A1). **من غير** `Content-Security-Policy: sandbox`.
- `BinaryFileResponse`، فـ`Range: bytes=…` بيرجع 206 (PDF.js بيقرا الكتاب على أجزاء).
- **404 واحد** لكل رفض: مش موجود، مش ليك، مخفي، أو الملف مش على القرص (A11). الأدمن (`schools.manage`) بيفتح أي كتاب حتى المخفي.
- `throttle:books-files` (600 في الدقيقة لكل مستخدم)، ومن غير `throttle:api`.

### `POST /books/links/{link}/report`
- 201 لو البلاغ اتعمل، و200 لو للقارئ ده بلاغ مفتوح على نفس اللينك (من غير تكرار). الرد `{ "reported": true }`.
- **404 واحد** لو اللينك مش من اللي بيتعرضوا للي باعت الطلب (نفس شرط `/books`)، أو مش موجود (A11).

## المدرس

### `GET /teacher/schools` · `PUT /teacher/schools`
```json
{ "school_uuids": ["…", "…"] }
```
- لازم يكون معاه `teacher_profile_uuid`، غير كده 403.
- كل `uuid` لازم يكون مدرسة ظاهرة.
- القايمة بتتبدل كلها (sync)، والقايمة الفاضية معناها «شيل كل مدارسي».
- ما بيتقفلش وهو تحت المراجعة، وما بيعملش `MarketplaceCache::flush()`.

## `/admin` (Filament) — `SCHOOLS_MANAGE` بس

- **SchoolResource**: فيه ٣ أجزاء جوه شاشة المدرسة:
  - **المراحل.**
  - **اللينكات**: تعديل في السطر نفسه، والعمود بيعرض عدد البلاغات المفتوحة.
  - **الكتب**: رفع واستبدال وإخفاء ومسح.

  ومفيش حذف للمدرسة نفسها.
- **GeneralLinkResource**: اللينكات اللي `school_id IS NULL`.
- **SchoolSuggestionResource** (`AwaitsDecision`): قايمة مجمّعة، فيها أزرار يوافق ويدمج ويرفض، وكل زرار عليه `->authorize()`.
- **SchoolYearResource**: بيتضاف عليه جزء «المسارات».
