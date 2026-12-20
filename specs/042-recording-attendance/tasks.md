# Tasks: الحضور بمشاهدة التسجيل

**Input**: [plan.md](./plan.md) · [spec.md](./spec.md) · [research.md](./research.md) · [data-model.md](./data-model.md) · [contracts/api.md](./contracts/api.md) · [quickstart.md](./quickstart.md)

**Tests**: مطلوبة. الأرقام (ق1…ق20) صفوف جدول quickstart.

**دفعتا نشر** (research R12): **أ** = المرحلتان 1 و2 و3. **ب** = الباقي، ولا تُدمج قبل أن تعمل أ على الإنتاج.

المسارات: `LS` = `backend/app/Modules/LiveSessions` · `MD` = `backend/app/Modules/Media` · `FE` = `frontend/src`.

---

## Phase 1: Setup (الدفعة أ)

- [x] T001 اقرأ `docs/gotchas/{live-sessions,media,database,compliance,frontend,testing}.md` قبل أول تعديل في كل مجال

## Phase 2: Foundational (الدفعة أ)

- [x] T002 هجرة `LS/Database/Migrations/2026_12_20_000100_add_recording_make_up_columns.php`: `attendances.made_up_at` و`class_sessions.recording_published_at` (data-model). كلاهما خارج `$fillable`، ومعهما casts في `LS/Models/{Attendance,ClassSession}.php`
- [x] T003 [P] هجرة `MD/Database/Migrations/2026_12_20_000200_create_recording_views_table.php` (data-model، بلا فهرس على `workspace_id`) و`MD/Models/RecordingView.php` بلا `BelongsToWorkspace` وبتعليق يقول لماذا
- [x] T004 [P] `LS/Enums/AttendanceSource.php`: `Recording` و`File` بنصيهما، و`inPersonValues()` قائمة سماح (R5)
- [x] T005 `Attendance::statusLabel()` و`wasMadeUp()` في `LS/Models/Attendance.php`، ويقرؤهما `LS/Http/Resources/AttendanceResource.php` (+ `made_up_at`) و`LS/Actions/SendSessionReport.php` (R4)

## Phase 3: User Story 2 — لا مال ولا نقاط ولا رقم عام يتحرك (P1) · الدفعة أ

**Goal**: كل قارئ يعرف العلامة الجديدة قبل أن يكتبها أحد.

**Independent Test**: صف `present/recording` يُصنع باليد في الاختبار، ويُقارن كل رقم قبله وبعده.

- [x] T006 [US2] `whereIn('source', AttendanceSource::inPersonValues())` في `attendeeUserIds` و`attendedSessionCountInWorkspace` و`paidSessionIdsFor` بـ`LS/Support/EloquentSessionAttendanceDirectory.php`، وفي `studentsTaught` بـ`LS/Jobs/SyncTeacherCountersJob.php`؛ وتعليق العقد في `backend/app/Shared/Contracts/SessionAttendanceDirectory.php`
- [x] T007 [P] [US2] `made_up` في `LS/Actions/SummariseChildAttendance.php`، باستعلام التجميع نفسه
- [x] T008 [US2] `backend/tests/Feature/LiveSessions/MadeUpAttendanceReadersTest.php`: ق11 (**بطالب اشتراك** للأجر، مع إعادة الوظائف) · ق12 · النقاط · `students_taught` · `paidSessionIdsFor` · النسبة و`made_up`
- [x] T009 [P] [US2] `FE/components/sessions/AttendanceSheet.tsx` و`FE/lib/class-sessions.ts`: الصف المعوَّض يعرض النص ووقت التعويض و«آلياً: غائب»، ويخفي «مدة البقاء 0 دقيقة» و«شاهد التسجيل لاحقاً». وزر «إعادة إلى غائب» بسبب خاص به، و«تحضير يدوي» يبقى متاحاً له. اختبار في `AttendanceSheet.test.tsx`
- [x] T010 [P] [US2] «منها N بالتسجيل أو الملف» في `FE/app/(app)/(shell)/dashboard/cards/AttendanceChartCard.tsx` بـ`counted()`
- [x] T011 [P] [US2] حالة الطالب نفسه في `FE/app/(app)/(shell)/sessions/[uuid]/page.tsx` من `attendance.list`، للطالب صاحب الصف وبعد انتهاء الحصة فقط (R10)

**Checkpoint**: PR الدفعة أ. لا كاتب للقيم الجديدة. دمج بموافقة صاحب المنتج، ثم التحقق من الإنتاج.

---

## Phase 4: User Story 1 — التعويض بالمشاهدة (P1) · الدفعة ب

**Goal**: 25% تشغيلاً فعلياً يرفع «غائب» الآلي.

**Independent Test**: مسارا `playback` و`renew` الحقيقيان، ثم صف الكشف.

- [x] T012 [US1] الإعدادان (R8): `config/media.php` · `config/sessions.php` · `backend/app/Modules/Tenancy/Support/PlatformSettings.php` · `Tenancy/Filament/Pages/{ManagePlatformSettings,ManageSessionSettings}.php` · `LS/Support/SessionSettings.php`؛ وهجرة تحويل الصف 0.5 في `backend/app/Modules/Tenancy/Database/Migrations/` تفك JSON في PHP وتمسح الكاش
- [x] T013 [US1] ختم `recording_published_at` مرة واحدة في `LS/Listeners/PublishRecordingAsLesson.php` (`whereNull`)
- [x] T014 [US1] `MD/Actions/RecordPlayedRanges.php`: تنقية ودمج وميزانية الزمن والكتابة المشروطة (R2 · R3)
- [x] T015 [US1] `MD/Events/PlaybackSustained.php` + `occurredAt` قابل للفراغ · `MD/Events/AssetDownloaded.php`
- [x] T016 [US1] `LS/Actions/MakeUpAttendance.php`: جملة UPDATE واحدة بشروط data-model و`excludingHost()` وآخر الموعد، ثم `LS/Events/AttendanceMadeUp.php`
- [x] T017 [US1] `makeUpFor()` في العقد و`EloquentSessionAttendanceDirectory`، و`backend/app/Shared/Data/MakeUpOffer.php`. القاعدة نفسها التي في T016، لا نسخة منها
- [x] T018 [US1] `MD/Actions/RenewPlaybackGrant.php` و`MD/Http/Controllers/PlaybackController.php`: حذف `announceIfSustained`، واستقبال `played`، والإطلاق عند العبور أو فوقه ما دام `open`، و`make_up` في الردين، والكل داخل عازل أعطال (R2)
- [x] T019 [US1] `LS/Listeners/RecordWatchedOnSustainedPlayback.php` ينادي `MakeUpAttendance` حين يوجد `occurredAt`
- [x] T020 [US1] `FE/components/player/Watermark.tsx` و`FE/lib/{media,api}.ts`: الجمع عند `timeupdate`/`pause`، والإرسال الإضافي عند التوقف والمغادرة بـ`keepalive` (R2). اختبار vitest لدمج الأجزاء بعد تصفير `played`
- [x] T021 [US1] إعادة كتابة `backend/tests/Feature/LiveSessions/RecordingWatchedWiringTest.php` على القياس الجديد، وفيه القياس والتعويض والتنزيل والإشعار والخصوصية كلها (ملف واحد بدل أربعة، فالتجهيز واحد): ق1–ق8 · ق14–ق17

## Phase 5: User Story 3 — كلمة المدرس تغلب (P1) · الدفعة ب

**Independent Test**: تصحيح يدوي ثم مشاهدة، والعكس.

- [x] T022 [US3] `LS/Actions/OverrideAttendance.php`: قراءة الصف من جديد داخل المعاملة، ومهلة 48 ساعة من التعويض لإعادته إلى «غائب» وحدها (R11)
- [x] T023 [US3] `backend/tests/Feature/LiveSessions/MakeUpAttendanceTest.php`: ق9 · ق18 · ق19

## Phase 6: User Story 5 — الطالبة تعرف ما يلزمها (P2) · الدفعة ب

**Independent Test**: الحالات الأربع في صفحة التسجيل.

- [x] T024 [US5] `FE/components/player/MakeUpNotice.tsx` وحالته في `FE/components/player/VideoPlayer.tsx`، تُمرر دالة الضبط نفسها إلى `Watermark`. آخر موعد بـ`useViewerTimeZone()`. اختبار: `open` · «جارٍ الاحتساب» · `counted` · `null`

## Phase 7: User Story 4 — ولي الأمر يفهم (P2) · الدفعة ب

**Independent Test**: تعويض قبل خروج التقرير وبعده، وتُعد الإشعارات.

- [x] T025 [US4] `LS/Listeners/SendAttendanceCorrection.php` (أو مستمع بجانبه) لـ`AttendanceMadeUp` بشرط `report_sent_at` وداخل `forWorkspace()`، ونص `note()` في `LS/Actions/SendSessionReport.php`، وإعادة قراءة الصف في `LS/Jobs/SendSessionReportsJob.php` (R9)
- [x] T026 [US4] `backend/tests/Feature/LiveSessions/MakeUpNoticeTest.php`: ق13، وولي أمر بلا إذن الحضور
- [x] T027 [US4] رابط الإشعارين إلى `/sessions/{uuid}` بدل `/schedule` **إن** كان ولي الأمر يفتحها؛ وإلا يبقى ويُكتب السبب هنا. `frontend/src/lib/notification-links.test.ts`. **بقي `/schedule`**: `ClassSessionPolicy::view()` يسأل عن مقعد أو تسجيل، ولا يملك ولي الأمر أيهما، فالرابط كان سيفتح له رفضاً

## Phase 8: User Story 6 — التنزيل (P3) · الدفعة ب

**Independent Test**: ملف مسموح، وملف عرض، وملف درس آخر، وفتح الصفحة دون ضغط.

- [x] T028 [US6] `?download=1` من الأزرار في `FE/components/player/{AttachmentList,DocumentViewer}.tsx`، وإطلاق `AssetDownloaded` في `PlaybackController::stream()` (R6)
- [x] T029 [US6] `LS/Listeners/MakeUpOnFileDownload.php` وتسجيله في `LS/LiveSessionsServiceProvider.php`
- [x] T030 [US6] `backend/tests/Feature/LiveSessions/MakeUpByFileTest.php`: ق10 · ق16 · ق20 · حصة بلا تسجيل · ملف متجر

## Phase 9: Polish · الدفعة ب

- [x] T031 [P] `MD/Support/MediaPersonalData.php` (تصدير · محو بمجموع الجدولين · `expire`) و`MD/Actions/DeleteMediaAsset.php` و`made_up_at` في `LS/Support/LiveSessionsPersonalData.php`، باختباراتها
- [ ] T032 تجربة على نسخة إنتاج في المتصفح: الرقم بعد القفز، وبعد إعادة تحميل المصدر. ⚠️ وتأكد هل إعادة التحميل توقف الفيديو وتعيد السرعة إلى 1× (ملاحظة المراجعة، عطل قائم إن ثبت، ويُصلح)
- [x] T033 [P] التوثيق: `docs/gotchas/{live-sessions,media}.md` و`CLAUDE.md` · `docs/erd.md` · إشارة النسخ في `specs/005*/spec.md` و`specs/027*/tasks.md` · تعليقات FR-021د/SC-023 القديمة في الكود والاختبار
- [ ] T034 Pint و`phpstan` و`tsc` والاختبارات المتأثرة محلياً مرة واحدة، والجناح كله على GitHub

---

## Dependencies

- T002–T005 قبل كل شيء. المرحلة 3 بعدها. **الدفعة ب كلها بعد نشر أ.**
- T014 ← T018 ← T020/T024. T016 ← T017 · T019 · T025 · T029.
- US3 وUS4 وUS6 مستقلة عن بعضها بعد T016.

## Parallel

- الدفعة أ: T003 وT004 معاً، ثم T007 وT009 وT010 وT011 معاً.
- الدفعة ب: بعد T016 تُفتح T022 وT025 وT028 معاً.

## Strategy

الدفعة أ بلا أثر ظاهر. أقل ما ينفع في ب: US1 + US3. لكنها تُنشر كاملة: بلا US4 وUS5 يرى ولي الأمر تغيراً بلا تفسير، ولا تعرف الطالبة بالميزة.
