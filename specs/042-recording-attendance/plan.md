# Implementation Plan: الحضور بمشاهدة التسجيل

**Branch**: `042-recording-attendance` | **Date**: 2026-12-20 | **Spec**: [spec.md](./spec.md)

## Summary

الطالب الغائب يصير «حاضر — شاهد التسجيل» حين يشاهد فعلياً 25% من التسجيل أو ينزّل ملف الحصة خلال 7 أيام. نمد مسار «شاهد التسجيل لاحقاً» القائم: قياسه يصير تشغيلاً فعلياً (`video.played`) يحكم فيه الخادم بالزمن، وأثره يرفع «غائب» الآلي وحده بجملة شرطية واحدة. المال والنقاط والأرقام العامة تقرأ الحضور المباشر بقائمة سماح.

## Technical Context

**Language/Version**: PHP 8.5 / Laravel 13 · TypeScript / Next.js 15

**Primary Dependencies**: لا جديد. `HTMLMediaElement.played` أصلية في المتصفح.

**Storage**: MySQL 8.0.46 في الإنتاج، SQLite محلياً. جدول جديد واحد وعمودان.

**Testing**: Pest · vitest. الجناح الكامل على GitHub، والليلي على MySQL.

**Target Platform**: متصفحات الجوال والحاسوب، ومنها Safari على iOS (HLS أصلي).

**Project Type**: web (backend + frontend)

**Performance Goals**: التجديد (مرة كل دقيقة لكل مشاهد) يزيد 4 استعلامات بحد أقصى، ولتسجيلات الحصص وحدها.

**Constraints**: فشل القياس لا يفشل التجديد. لا مسار جديد. لا نسخ محلية لقاعدة الأهلية.

**Scale/Scope**: 3 وحدات باك إند (Media · LiveSessions · Tenancy للإعدادات) و4 ملفات واجهة.

## Constitution Check

| المبدأ | الحكم |
|---|---|
| I. العزل | ✅ `recording_views` **جسر** بلا `BelongsToWorkspace`، مثل `playback_grants`، ولا يقرؤه مدرس. كل `withoutWorkspaceScope()` بمفتاح الطالب والحصة، وله اختبار (quickstart 14) |
| II. Actions | ✅ `RecordPlayedRanges` (Media) · `MakeUpAttendance` (LiveSessions) |
| III. الأحداث | ✅ Media تطلق ولا تعرف الحضور. وما تقرؤه عنه يمر بعقد `SessionAttendanceDirectory` |
| IV. البوابات | ✅ بلا استثناءات جديدة |
| V. التفويض | ✅ لا صلاحية جديدة. تصحيح المدرس بقواعده |
| VI. العقود | ✅ زيادات فقط، بلا معرّفات تسلسلية |

**بعد التصميم**: بلا مخالفات. راجع الخطة أربعة وكلاء في 2026-12-20 (المال والنقاط · القياس والتحايل · قاعدة البيانات والخصوصية · المشغّل والشاشات)، وما وجدوه مدموج في research R2–R12.

## Project Structure

### Documentation (this feature)

```text
specs/042-recording-attendance/
├── spec.md  plan.md  research.md  data-model.md  quickstart.md
├── contracts/api.md
└── checklists/requirements.md
```

### Source Code

```text
backend/app/Modules/Media/
├── Database/Migrations/*_create_recording_views_table.php          جديد
├── Models/RecordingView.php                                        جديد
├── Actions/RecordPlayedRanges.php                                  جديد: الدمج والميزانية وعبور النسبة
├── Actions/RenewPlaybackGrant.php                                  يُحذف announceIfSustained
├── Events/PlaybackSustained.php (+occurredAt) · AssetDownloaded.php
├── Http/Controllers/PlaybackController.php                         renew · issue · stream
├── Actions/DeleteMediaAsset.php                                   حذف المشاهدات مع الملف
└── Support/MediaPersonalData.php

backend/app/Modules/LiveSessions/
├── Database/Migrations/*_add_recording_make_up_columns.php         جديد
├── Enums/AttendanceSource.php                                      + Recording · File · inPersonValues()
├── Models/Attendance.php                                           statusLabel()
├── Actions/MakeUpAttendance.php                                    جديد
├── Actions/SummariseChildAttendance.php                            + made_up
├── Listeners/RecordWatchedOnSustainedPlayback.php · MakeUpOnFileDownload.php (جديد)
├── Actions/OverrideAttendance.php · SendSessionReport.php · Jobs/SendSessionReportsJob.php
├── Http/Resources/AttendanceResource.php
├── Listeners/SendAttendanceCorrection.php · PublishRecordingAsLesson.php
├── Events/AttendanceMadeUp.php                                     جديد
├── Jobs/SyncTeacherCountersJob.php
└── Support/EloquentSessionAttendanceDirectory.php · SessionSettings.php

backend/app/Shared/{Contracts/SessionAttendanceDirectory.php, Data/MakeUpOffer.php}
backend/app/Modules/Tenancy/                                        الإعدادان والهجرة (R8)

frontend/src/
├── components/player/Watermark.tsx · VideoPlayer.tsx               جمع played وإرسالها، وحالة make_up
├── components/player/MakeUpNotice.tsx                              جديد
├── components/sessions/AttendanceSheet.tsx                         النص، وزر «إعادة إلى غائب» للمعوَّض
├── app/(app)/(shell)/dashboard/cards/AttendanceChartCard.tsx       «منها N بالتسجيل»
├── components/player/AttachmentList.tsx · DocumentViewer.tsx     ?download=1
├── app/(app)/(shell)/sessions/[uuid]/page.tsx                     حالة الطالب نفسه
└── lib/media.ts · class-sessions.ts
```

**Structure Decision**: لا وحدة جديدة. القياس في Media لأنها تملك المنحة، والحكم في LiveSessions لأنها تملك الكشف.

## مراحل التنفيذ (لـ `/speckit-tasks`)

1. **الأساس**: الهجرات، والمصدران، و`statusLabel()`، والإعدادات، وعرض الصف المعوَّض في الكشف.
2. **US2 قبل US1**: `AttendanceSource::inPersonValues()` عند قرائها الأربعة واختباراتها. **نهاية الدفعة أ، وتُنشر وحدها** (research R12).
3. **US1 + US3**: القياس، و`MakeUpAttendance`، وزر المدرس.
4. **US5 · US4**: سطر الطالبة، والإشعار، وملخص ولي الأمر.
5. **US6**: التنزيل.
6. **الإنهاء**: البيانات الشخصية، و`docs/gotchas/{media,live-sessions}.md`، و`docs/erd.md`، وتعديل 005 و027 للإشارة إلى هذه المواصفة.

## Complexity Tracking

لا مخالفات.
