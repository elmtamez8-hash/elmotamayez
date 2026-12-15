# Quickstart — التحقق من 041

## Prerequisites
- `cd backend && php artisan migrate`. استخدم `migrate` بس، من غير `fresh`، علشان بيانات الجهاز المحلي تفضل زي ما هي. والـ backfill بيضيف المدارس الـ ١٥ ومسارات الحادي عشر.
- السيرفرات: `php artisan serve` و`npm run dev`.
  - ⚠️ `php artisan serve` بيستخدم `php.ini` بتاع الجهاز نفسه، مش اللي في `docker/backend.Dockerfile`. فعلشان ترفع كتاب PDF أكبر من ٢ ميغا (أو أي حد مكتوب في ملف الجهاز) محليًا، لازم `upload_max_filesize` يبقى `55M` و`post_max_size` يبقى `56M` في `php.ini` بتاع الجهاز (`php --ini` بيقولك هو فين). غير كده الرفع هيفشل قبل ما يوصل لـ Livewire.

## الاختبارات (مش الحزمة كلها؛ الحزمة الكاملة بتشتغل على GitHub)
- `php vendor/bin/pest tests/Feature/Schools`
- `php vendor/bin/pest tests/Feature/Identity` (التسجيل، والإعدادات، و`/auth/me`، والبيانات الشخصية)
- `php vendor/bin/pest tests/Feature/Compliance tests/Feature/Notifications tests/Feature/Analytics/PlatformReferenceAccessTest.php`
- `npx vitest run src/components/marketplace src/app/(app)/(shell)/books src/app/(app)/(shell)/dashboard`
- `./vendor/bin/pint --test`، و`./vendor/bin/phpstan analyse`، و`npx tsc --noEmit`

## سيناريوهات يدوية

| # | الخطوات | المتوقع |
|---|---|---|
| 1 | حساب طالب جديد بمفتاح قطر، و«الصف الثامن» | خانة «مدرستك» تظهر، وفيها مدارس الإعدادي بس. والتسجيل ما يكملش من غير مدرسة |
| 2 | نفس الخطوات، بمفتاح مصر | مفيش خانة مدرسة |
| 3 | «الحادي عشر»، وقطر | خانة المسار تظهر (علمي/أدبي) وإجبارية |
| 4 | طالب في الحادي عشر علمي بالفرقان يفتح `/books` | لينك «علمي» بس، ومفيش «أدبي». واللينك العام في الآخر |
| 5 | «مدرستي مش في القايمة»، ويكتب «مدرسة الوكرة» | التسجيل يكمل، و«كتبي» تقول «تحت المراجعة» |
| 6 | الأدمن في `/admin`، «مدارس مقترحة»، يوافق ويحدد إعدادي | المدرسة تظهر في `/signup/schools`، والطالب يشوف كتبها، ويوصله إشعار |
| 7 | الأدمن يرفع PDF للفرقان للحادي عشر أدبي | طالب العلمي ما يشوفهوش، ولو طلبه بلينكه المباشر يرجعله 403. وطالب الأدبي يفتحه |
| 8 | الأدمن يستبدل ملف الكتاب | الملف القديم يختفي من `storage/app/private/school-books/`، وعدد الملفات يساوي عدد الصفوف |
| 9 | ولي أمر علاقته active يختار ابنه في «كتبي» | نفس اللي الابن بيشوفه. ولو العلاقة revoked يرجع 403 |
| 10 | مدرس رياضيات إعدادي يختار مدرسة من «مدارسي» | لينكات الإعدادي، وكتب الرياضيات أو اللي ملهاش مادة بس |
| 11 | صاحب مساحة يفتح `/admin/schools` | 403 |

## تحقق إن مفيش ملفات زايدة (SC-007)
```bash
php artisan tinker --execute="echo count(Storage::disk('local')->files('school-books')) - App\Modules\Schools\Models\SchoolBook::count();"   # 0
```
