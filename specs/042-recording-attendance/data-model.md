# Data Model: الحضور بمشاهدة التسجيل

## `recording_views` — جديد · Media · **جسر**

يحمل `workspace_id` للسياق، بلا `BelongsToWorkspace`، مثل `playback_grants`: يُكتب ويُقرأ بلا مساحة حالية. لا يظهر في أي مسار للمدرس.

| العمود | النوع | ملاحظة |
|---|---|---|
| `id` | bigint | |
| `workspace_id` | unsignedBigInteger | للسياق؛ بلا فهرس لأن لا أحد يبحث به |
| `media_asset_id` | unsignedBigInteger | unique مع `user_id` |
| `user_id` | unsignedBigInteger, index | |
| `ranges` | json | `[[start,end],…]` ثوانٍ صحيحة، مرتبة ومدموجة، 200 جزء بحد أقصى |
| `covered_seconds` | unsignedInteger, 0 | مجموعها |
| `budget_from` | timestamp, null | من هنا تبدأ ميزانية الزمن التالية (research R2) |
| `created_at` `updated_at` | | |

لا `uuid`: لا يظهر في أي حمولة.

## `class_sessions`

- `recording_published_at` timestamp null — أول نشر. يُكتب مرة واحدة (`whereNull`). خارج `$fillable`.

## `attendances`

- `made_up_at` timestamp null — وقت الحدث الذي رفع العلامة. خارج `$fillable`.
- `source` — قيمتان جديدتان: `recording` · `file`. العمود نصي؛ يُراجع طوله قبل الهجرة.
- `recording_watched_at` — بلا تغيير، وتعريفه صار 25% تشغيلاً فعلياً. يُختم أيضاً لمن حضر ثم شاهد.

## الانتقال الوحيد

```text
status=absent · source=automatic · overridden_at=null · removed_at=null · له مقعد وليس من الطاقم
        │  بلوغ 25%  أو  تنزيل ملف الحصة
        │  الحصة: delivered_at موجود · وقت الحدث ≤ آخر موعد
        ▼
status=present · source=recording|file · made_up_at=وقت الحدث   (auto_status = COALESCE(auto_status,'absent'))
        │  تصحيح المدرس (OverrideAttendance القائم)
        ▼
source=manual  ← نهائي، لا يعود إلى التعويض
```

يُكتب بجملة `UPDATE … WHERE` واحدة تحمل شروط الصف كلها. لا `firstOrCreate`: من لا صف له لا يُنشأ له.

## الأحداث

| الحدث | من | يحمل | يسمعه |
|---|---|---|---|
| `PlaybackSustained` (قائم، + `occurredAt`) | Media | assetId, userId, occurredAt | LiveSessions |
| `AssetDownloaded` (جديد) | Media | assetId, userId, occurredAt | LiveSessions |
| `AttendanceMadeUp` (جديد) | LiveSessions | attendanceId | `SendAttendanceCorrection` |

## البيانات الشخصية

`recording_views` تدخل `MediaPersonalData`: التصدير تحت `class_recording` بإذن `Results` (سجل مشاهدة، مثل المنح). والمحو: المنح أولاً ثم المشاهدات بما بقي من الحد، ويُرد المجموع.

الاحتفاظ: تُحذف مع ملفها في `DeleteMediaAsset`، ومع أرشفة التسجيل في `expire()` باستثناء من عليهم حجز قانوني. و`made_up_at` تدخل تصدير `attendance_record`.
