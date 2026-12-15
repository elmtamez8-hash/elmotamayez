# API Contracts — 041

كل المسارات دي تحت `/api/v1`. أي رفض بيرجع بالعربي، والـ 422 بيرجع أخطاء الحقول، والـ `uuid` هو بس اللي بيتكشف.

## عام (التسجيل) — `throttle:public`، من غير توكن، ومن غير باراميترات

### `GET /signup/schools`  *(جديد)*
```json
{ "data": [ { "uuid": "…", "name": "أسامة بن زيد", "country": "QA", "stages": ["preparatory"] } ] }
```
- بيرجّع بس المدارس `is_active` اللي مرحلتها ظاهرة. والكاش هو `signup:schools`.

### `GET /signup/school-years`  *(إضافة بس)*
- كل صف بيزيد عليه `"tracks": [ { "uuid": "…", "name": "علمي" } ]`، وده بيبقى `[]` لو الصف مالوش مسارات.

## الطالب

### `POST /register/student`  *(حقول جديدة)*

| الحقل | القاعدة |
|---|---|
| `school_uuid` | `nullable`. لو موجود، لازم يبقى من `School::offeredFor(country, stage(school_year_slug))` |
| `school_name` | `nullable|string|min:2|max:120`. ما ينفعش يتبعت مع `school_uuid` |
| `school_year_track_uuid` | مطلوب لو الصف ليه مسارات والدولة إجبارية، ولازم يبقى تبع الصف |

- لو الدولة في `schools.required_countries`، لازم يتبعت `school_uuid` أو `school_name`. الرسالة: «اختر مدرستك أو اكتب اسمها.»
- لو الدولة غير كده، الحقول التلاتة بتتشال وما بتتخزنش.

### `PATCH /me/student-profile`  *(نفس الحقول ونفس القواعد)*
- ولو الطالب بعت `school_uuid`، اقتراحه المستني بيتحذف.

### `GET /auth/me` → `student_profile` *(إضافة بس)*
```json
"school": { "uuid": "…", "name": "…" } | null,
"school_year_track": { "uuid": "…", "name": "علمي" } | null,
"school_required": true,
"school_suggestion": { "name": "مدرسة الوكرة", "status": "pending" } | null
```

## الكتب

### `GET /books`  *(لطالب أو لمدرس)*
```json
{
  "data": {
    "audience": "student" | "teacher",
    "state": "ready" | "needs_school" | "needs_track" | "suggestion_pending" | "not_offered",
    "schools": [ { "uuid": "…", "name": "…",
                   "links": [ { "uuid": "…", "title": "علمي", "scope": "year" | "stage", "url": "https://…", "school_year_name": "…" } ],
                   "books": [ { "uuid": "…", "title": "…", "subject_name": "…" | null, "school_year_name": "…", "size_bytes": 1234 } ] } ],
    "general_links": [ { "uuid": "…", "title": "…", "url": "https://…" } ]
  }
}
```
- الطالب بيرجعله مدرسة واحدة بالكتير، والمدرس ممكن يرجعله أكتر من مدرسة.
- `not_offered`: المستخدم مش من دولة المدرسة فيها إجبارية، أو مدرس مالوش ملف مدرس. والرد هنا 200 مع بيانات فاضية، مش 403. ده علشان الكارت في الصفحة الرئيسية ما يكسرش الصفحة (`frontend.md:21`).
- `file_path` ما بيطلعش هنا خالص.

### `GET /books/child?student={uuid}`  *(ولي أمر)*
- نفس شكل الرد، و`audience` بيبقى `"student"`.
- 422 لو `student` مش موجود.
- 403 لو مفيش علاقة `active` بحساب الابن ده، وبنفس الرد لو الحساب مش موجود.

### `GET /books/{book}/file`
- 200: `Content-Type: application/pdf`، و`Content-Disposition: inline`، و`X-Content-Type-Options: nosniff`، و`Content-Security-Policy: sandbox; default-src 'none'`، و`Cache-Control: private, no-store`.
- 403 لو `SchoolBookPolicy::view` رفض، و404 لو الكتاب مخفي ومش أدمن.
- `throttle`: حد بالاسم `books-files`.

### `POST /books/links/{link}/report`
- 201 لو البلاغ اتعمل، و200 لو للطالب ده بلاغ مفتوح على نفس اللينك (من غير تكرار).
- 403 لو اللينك مش من اللي بيتعرضوا للي باعت الطلب (نفس شرط `/books`).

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
