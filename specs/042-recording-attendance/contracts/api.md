# Contracts: الحضور بمشاهدة التسجيل

لا مسارات جديدة. أربع حمولات قائمة تزيد، ولا حقل يُحذف.

## `POST /api/v1/playback/{grant}/renew`

الطلب: `position_seconds` كما هو، و`played` اختياري:

```json
{ "position_seconds": 240, "played": [[0, 180], [200, 240]] }
```

- أزواج أرقام ≥ 0، `end > start`. تُقرّب في الخادم، وما زاد على 200 زوج يُقص ولا يُسقط الباقي.
- **شكل خاطئ يُتجاهل ولا يُرفض الطلب**: التجديد هو ما يُبقي الفيديو يعمل (SC-007).
- ما بعد مدة الملف يُقص.

الرد: الحقول القائمة + `make_up`.

## `make_up` — في رد `renew` ورد `POST /lessons/{lesson}/playback`

للملف الأساسي وحده. `null` حين لا شيء يقال، أو تعطّل الحساب: ليس تسجيل حصة · ليس للقارئ صف · حضر · كتب المدرس حالته · أُخرج · انتهت المهلة ولم يعوّض.

```json
{ "state": "open", "deadline_at": "2026-12-27T18:00:00+00:00", "watched_seconds": 420, "required_seconds": 900 }
{ "state": "counted", "deadline_at": null, "watched_seconds": 900, "required_seconds": 900 }
```

`counted` يُقرأ من صف الحضور (`source` = recording أو file).

## `GET /api/v1/playback/{grant}/stream`

`?download=1` جديد، يضيفه زر فتح الملف وحده. لا يغيّر ما يُرسل؛ يقول إن الطالب طلبه بيده.

## `GET /api/v1/class-sessions/{session}/attendance`

- `status_label`: «حاضر — شاهد التسجيل» · «حاضر — نزّل ملف الحصة».
- `source`: + `recording` · `file`.
- `made_up_at`: جديد.

## `GET /api/v1/attendance/children/summary`

- `made_up`: جديد، وهو جزء من `present` لا زيادة عليه.

## العقود الداخلية — `SessionAttendanceDirectory`

- `makeUpFor(User $user, int $classSessionId): ?MakeUpOffer` — جديد. Media تزيد عليه المشاهَد والمطلوب.
- الدوال الأربع في research R5 يضيق جوابها، ويُكتب ذلك في تعليق العقد.
