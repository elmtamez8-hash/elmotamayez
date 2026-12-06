# «وضع الملف» على السبورة: خطة التنفيذ

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**الهدف:** ملف PDF يترفع مرّة واحدة وهو كامل، وكل صفحة فيه تبقى صفحة على السبورة. الصفحة بتترسم من الملف ورا الكتابة، والكتابة ملزوقة بيها.

**طريقة البناء:**
- إطار الصفحة بيشيل `customData.pdf = { asset, page, name }`، بنفس طريقة `customData.template` بالظبط.
- **العرض المباشر:** `PageCover` بيرسم صفحة الملف ورا لوحة الرسم.
- **التصدير والصورة المصغّرة:** صفحة الملف بتتحطّ في الرسمة كصورة معرّفها `pdfpage:<asset>:<page>:v1`، وده وقت الرسم بس، والمعرّف ده **ما يتحفظش أبداً**. ده نفس اللي بيحصل مع `withTemplateImages`.
- **السيرفر:**
  - بيقبل ملفات PDF في ملفات السبورة.
  - بيفحص `customData.pdf` على إطار الصفحة.
  - بيضيف كل صفحات الملف في طلب واحد.

**الأدوات:** Laravel 13 و Pest، و Next.js 15 و vitest، و `pdfjs-dist` و `pdf-lib`، والاتنين موجودين في المشروع.

**التصميم:** `docs/superpowers/specs/2026-12-06-whiteboard-pdf-file-mode-design.md`

**بيتنفّذ بعد:** `plans/2026-12-06-whiteboard-open-pdf.md`. الخطة دي بتستخدم `openPicker` و `ImportStatus` اللي الخطة دي بتعملهم.

## قيود عامّة

- **عدد الصفحات:** 100 صفحة في الملف الواحد (`IMPORT_MAX_PAGES`). وحدّ السبورة كلها 300 صفحة (`whiteboard.max_pages_per_board`).
- **حجم الملف:** حدّ المستندات 50 ميجا (`media.max_document_size_bytes`). السيرفر بيرفض الطلب برسالة `too_large` قبل ما أيّ بايت يترفع، والرفض ده هو اللي بيشغّل الرجوع للطريقة القديمة.
- **وضوح العرض:** عرض الرسم `min(2 × PAGE_WIDTH, √(16_000_000 × w / h))`. يعني 3840 بكسل كحدّ أقصى، ومساحة الصفحة ما تعدّيش 16 مليون بكسل.
- **التصدير:** صفحة الملف بتترسم بعرض `PAGE_WIDTH` (1920)، وبصيغة JPEG بجودة 0.85، نفس الاستيراد القديم.
- **الصفحة ما تشيلش قالب وملف PDF مع بعض.** اختيار قالب على صفحة ملف ما بيعملش حاجة.
- **النصوص كلها عربي** ومكانها `WB` في `lib/whiteboard/strings.ts`. أيّ عدد بيعدّ حاجة بيتكتب بـ `counted()`.
- **المعرّف `pdfpage:` ما يتحفظش أبداً جوّه `fileIds`.** `pageDocument` بيقرا العناصر الحيّة بس، وصورة الـ PDF مش منهم.
- **الطريقة القديمة (`pdfPages` + `withPagePicture`) فاضلة** للملف الأكبر من 50 ميجا، وده قرار المالك.
- **حدّ وضع الملف 20 ميجا** (`PDF_FILE_MODE_MAX_BYTES = 20 * 1024 * 1024` في `pdf-import.ts`): الملف بعد القصّ لو أكبر من كده بيرجع للطريقة القديمة من غير ما يترفع، بنفس رسالة `WB.pdf.tooBig`. رفض السيرفر بـ `too_large` بيفضل شغّال كاحتياط.

## نقاط المراجعة

1. **الملف ما اتحمّلش وقت فتح السبورة** (الشبكة وقعت): صفحة الملف ما تفضلش فاضية في سكوت. يظهر سطر «تعذّر تحميل ملف PDF» وزرار «إعادة المحاولة». الاختبار في المهمة 5.
2. **المدرّس بيقلّب بسرعة:** رسمة صفحة 3 لو خلصت متأخّرة ما تظهرش على صفحة 5. الاختبار في المهمة 5.
3. **ملف فيه صفحات طولية وعرضية:** كل صفحة ليها ارتفاعها، والإطار بيطول لحدّ ما الصفحة تكفّي جوّاه. الاختبار في المهمة 3 (السيرفر) والمهمة 4 (`pdfFrameScreens`).
4. **ملف PDF تالف أو عليه باسورد:** رسالة `WB.errors.corrupt`، ومفيش أيّ حاجة بتترفع. الاختبار في المهمة 6.
5. **صفحة فيها PDF واتعمل لها «نسخ الصفحة»:** النسخة بتشاور على نفس الملف، و `AddBoardPage` بينسخ المشهد زي ما هو. الاختبار في المهمة 3.

---

### Task 1: السيرفر يقبل ملف PDF في ملفات السبورة

**الملفات:**
- تعديل: `backend/app/Modules/Whiteboard/Actions/CompleteBoardFile.php`
  - `MIMES` تفضل صور بس.
  - نضيف `public const DOCUMENT_MIMES = ['image/png', 'image/jpeg', 'application/pdf']`، وده اللي بيتمرّر لـ `complete->handle`.
- تعديل: `backend/app/Modules/Whiteboard/Http/Controllers/BoardFileController.php` سطر 68: `show` يقبل `DOCUMENT_MIMES`.
- اختبار: `backend/tests/Feature/Whiteboard/BoardFilesTest.php`

**الواجهة:**
- بتقدّم: `CompleteBoardFile::DOCUMENT_MIMES`.
- `SceneValidator::FILE_MIMES` يفضل صور بس، فملف PDF ما ينفعش يتحطّ كصورة عادية في الصفحة.

- [ ] **الخطوة 1: الاختبارات (لازم تفشل)**
  - `it('completes a PDF upload and serves it to the editor')`: نرفع بايتات PDF حقيقية (`%PDF-1.4 …` صغير)، و `complete` يرجّع `ready`، و `GET /boards/{b}/files/{f}` يرجّع 200 و `Content-Type: application/pdf`.
  - `it('refuses a PDF as a picture in the scene')`: مشهد فيه `image` بـ `fileId` بتاع ملف PDF جاهز يترفض بـ `unknown_file`.
  - `it('never serves the PDF to a student')`: طالب مسجّل ياخد 403 أو 404، نفس اللي بيحصل في الصور.
- [ ] **الخطوة 2:** `php vendor/bin/pest tests/Feature/Whiteboard/BoardFilesTest.php`. المتوقَّع: أوّل اختبار يفشل.
- [ ] **الخطوة 3:** ننفّذ.
- [ ] **الخطوة 4:** نفس الأمر. المتوقَّع: الكل ينجح.

### Task 2: `SceneValidator` يفحص `customData.pdf` على الإطار

**الملفات:**
- تعديل: `backend/app/Modules/Whiteboard/Support/SceneValidator.php`
- اختبار: `backend/tests/Feature/Whiteboard/SaveBoardSceneTest.php`

**الواجهة:**
- بتقدّم: شكل البيانات `customData.pdf` على عنصر `type: "frame"`: `{ asset: string(uuid), page: int, name: string }`.

- [ ] **الخطوة 1: الاختبارات (لازم تفشل)**
  - **مشهد بيتقبل:** إطاره فيه `pdf` بيشاور على ملف PDF جاهز بتاع نفس السبورة، و `page = 3`.
  - **مشاهد بتترفض بـ `unknown_file`:**
    - ملف PDF بتاع سبورة تانية.
    - ملف PDF لسه `pending`.
    - ملف صورة مش PDF.
  - **مشاهد بتترفض بـ `bad_element`:**
    - `page` بتساوي 0، أو 101، أو نص مش رقم.
    - `name` أطول من 255 حرف.
- [ ] **الخطوة 2:** `php vendor/bin/pest tests/Feature/Whiteboard/SaveBoardSceneTest.php`. المتوقَّع: يفشل.
- [ ] **الخطوة 3:** ننفّذ.
  - أثناء اللفّ على العناصر، نجمع الـ uuid من أيّ إطار عليه `customData.pdf`.
  - نعمل استعلام واحد شبه استعلام `$owned`، بس شرطه `mime_type = application/pdf`.
- [ ] **الخطوة 4:** نفس الأمر. المتوقَّع: ينجح.

### Task 3: إضافة كل صفحات الملف في طلب واحد

**الملفات:**
- إنشاء: `backend/app/Modules/Whiteboard/Actions/AddPdfPages.php`
- تعديل: `backend/app/Modules/Whiteboard/Support/BoardScene.php`، ونضيف `pdfPage()`.
- تعديل: `backend/app/Modules/Whiteboard/Http/Controllers/BoardPageController.php`، ونضيف method اسمها `pdf`، وطلب Form Request جديد `AddPdfPagesRequest`.
- تعديل: `backend/app/Modules/Whiteboard/routes/api.php`، ونضيف `Route::post('/boards/{board}/pages/pdf', …)` جنب `pages`.
- تعديل: `BoardResource`، ونضيف `'max_pages' => WhiteboardSettings::maxPagesPerBoard()`. الواجهة محتاجاه عشان تعرف تقبل الملف ولا لأ قبل ما ترفعه.
- اختبار: `backend/tests/Feature/Whiteboard/BoardPagesTest.php` و `BoardDuplicateTest.php`.

**الواجهة:**
- بتقدّم: `POST /boards/{board}/pages/pdf`.
  - **البيانات اللي بياخدها:** `{ tab: uuid, after: page-uuid|null, file: asset-uuid, name: string≤255, screens: int[] }`. حجم `screens` من 1 لـ 100، وكل قيمة فيها من 1 لـ 20.
  - **اللي بيرجّعه:** `{ data: PageResource[] }` بالترتيب.
- `BoardScene::pdfPage(string $pageUuid, string $background, string $asset, int $page, string $name, int $screens): string`: نفس `blank()`، بس الإطار ارتفاعه `$screens × PAGE_HEIGHT`، و `customData` بتاعه `{kind: "frame", v: 1, pdf: {…}}`.
- `AddPdfPages::handle(Board $board, User $actor, string $tab, ?BoardPage $after, MediaAsset $pdf, string $name, array $screens): list<BoardPage>`.

- [ ] **الخطوة 1: الاختبارات (لازم تفشل)**
  - `it('adds one page per PDF page in one request, in order, after the page named')`: بنبعت `screens: [1, 2, 1]`. بيرجع 3 صفحات، وارتفاع الإطار التاني 2160، و `customData.pdf.page` بالترتيب 1 و 2 و 3، وكلّهم بعد `after`.
  - `it('refuses the whole file when the board has no room')`: سبورة فيها 299 صفحة، و `screens` فيها 2 قيمة. بيترفض بـ `too_many_pages`، وما بيتضافش ولا صفحة.
  - **بيترفض:**
    - من غير القفل (`BoardLock`).
    - بملف PDF بتاع سبورة تانية، والرفض يكون 422 أو 404.
    - بملف صورة مش PDF.
  - **في `BoardDuplicateTest`:** نسخة سبورة فيها صفحة PDF. ملف الـ PDF اتنسخ، و `customData.pdf.asset` في النسخة بقى الـ uuid الجديد.
  - **«نسخ الصفحة» لصفحة PDF:** `AddBoardPage` مع `copyOf`، والنسخة بتشاور على نفس الـ `asset` ونفس رقم الصفحة.
- [ ] **الخطوة 2:** `php vendor/bin/pest tests/Feature/Whiteboard/BoardPagesTest.php tests/Feature/Whiteboard/BoardDuplicateTest.php`. المتوقَّع: يفشل.
- [ ] **الخطوة 3:** ننفّذ.
  - على نفس طريقة `AddBoardPage`:
    - transaction واحدة.
    - `gate->open($board, count($screens), $ceiling)`، وده بيرفض الطلب كله لو مفيش مكان.
    - `lock->assertHeldBy`.
    - حدّ البايتات بيتحسب على مجموع المشاهد.
    - `gate->place` مرّة واحدة في الآخر.
  - الملف بيتجاب بـ `WorkspaceRules::exists` على `media_assets`، وبشرط إن `owner` هو السبورة دي.
- [ ] **الخطوة 4:** نفس الأمر، وبعده `./vendor/bin/pint` و `./vendor/bin/phpstan analyse`. المتوقَّع: كله ينجح وما يطلعش أيّ خطأ.
- [ ] **الخطوة 5:** commit للمهام 1 و 2 و 3.

### Task 4: الواجهة تقرا الملف وترسمه

**الملفات:**
- إنشاء: `frontend/src/lib/whiteboard/pdf-file.ts`
- إنشاء: `frontend/src/lib/whiteboard/pdf-file.test.ts`
- تعديل: `frontend/src/lib/whiteboard/custom-data.ts`. نوع `frame` يزيد عليه `pdf?: PdfRef`، و `PdfRef = { asset: string; page: number; name: string }`.
- تعديل: `frontend/src/lib/whiteboard/page-model.ts`، ونضيف `pdfOnFrame()`.
- تعديل: `frontend/src/lib/whiteboard/excalidraw-api.ts`، ونضيف `withPdfImages` جنب `withTemplateImages`.
- تعديل: `frontend/src/lib/whiteboard/api.ts`
  - نضيف `boards.addPdfPages(uuid, body): Promise<PageData[]>`.
  - `Board` بيزيد عليه `max_pages: number`.

**الواجهة (بتقدّم):**
- `pdfOnFrame(elements: readonly Element[]): PdfRef | null`
- `pdfPageId(ref: { asset: string; page: number }): string` بيرجّع `pdfpage:<asset>:<page>:v1`، و `pdfPageOf(id: string): { asset: string; page: number } | null`.
- `renderWidth(width: number, height: number): number` بيطبّق قاعدة الوضوح المكتوبة في «قيود عامّة».
- `pdfFrameScreens(width: number, height: number): number` بيحسب عدد الشاشات اللي الصفحة محتاجاها على عرض `PAGE_WIDTH`، بنفس حساب `withPagePicture`.
- `loadPdf(fetch: () => Promise<Blob | null>): { page(n: number, width: number): Promise<Blob>; size(n: number): Promise<{ width: number; height: number }>; pages(): Promise<number> }`: بيفتح الملف مرّة واحدة لكل `asset`، وبيستخدم نفس الـ worker اللي في `pdf-pages.ts`.
- `trimPdf(file: File, max: number): Promise<File>`: بيقصّ أوّل `max` صفحة بـ `pdf-lib` (`copyPages`). لو الملف أقصر من كده، بيرجّعه زي ما هو.
- `withPdfImages(elements)`: لو الإطار فيه `pdf`، بيضيف صورة واحدة تحت كل العناصر، بنفس مكان الإطار وعرضه، ومعرّفها `pdfPageId`.

- [ ] **الخطوة 1: الاختبارات (لازم تفشل)**
  - `pdfPageOf(pdfPageId({asset: "a-b", page: 7}))` بيرجّع `{asset: "a-b", page: 7}`، و `pdfPageOf("template:grid:v1")` بيرجّع `null`.
  - `renderWidth(1920, 1080)` بيرجّع 3840. و `renderWidth(595, 842)`، وهو A4 بالطول، نتيجته مضروبة في نسبة الصفحة ما تعدّيش 16 مليون.
  - `pdfFrameScreens(595, 842)` بيرجّع 3 (لأن `1920 × 842 / 595 ≈ 2717`)، و `pdfFrameScreens(1920, 1080)` بيرجّع 1.
  - `withPdfImages`:
    - على إطار من غير `pdf` بيرجّع نفس العناصر.
    - على إطار فيه `pdf` بيرجّع العنصر الأوّل `image` و `fileId` بتاعه `pdfPageId`.
    - `pageDocument(elements)` بعد كده ما فيهوش `pdfpage:`.
- [ ] **الخطوة 2:** `npx vitest run src/lib/whiteboard/pdf-file.test.ts`. المتوقَّع: يفشل.
- [ ] **الخطوة 3:** ننفّذ.
  - في `BoardCanvas`، الدالة اللي بتجيب الصور لـ `createPictureCache` بتتعامل مع `pdfPageOf(id)` كده: `loadPdf(asset).page(n, PAGE_WIDTH)`.
  - `pagePictureIds` و `pageImage` و `exportPage` بيلفّوا العناصر بـ `withPdfImages` جنب `withTemplateImages`.
  - `pageThumbnail` بيلفّ بـ `withPdfImages` بس.
- [ ] **الخطوة 4:** نفس الأمر، وبعده `npx tsc --noEmit`. المتوقَّع: الاتنين ينجحوا.

### Task 5: `PageCover` بيرسم صفحة الملف ورا الكتابة

**الملفات:**
- تعديل: `frontend/src/components/whiteboard/PageCover.tsx`. بياخد prop جديد `pdf: { ref: PdfRef; source: PdfSource } | null`، والقالب بيتجاهَل لو فيه `pdf`.
- تعديل: `frontend/src/components/whiteboard/BoardCanvas.tsx`
  - بيمرّر `pdfOnFrame` للصفحة المعروضة.
  - بيرسم الصفحتين قبلها والصفحتين بعدها مقدّماً في `Map` حجمها 5 بالظبط. الرسمة الأقدم بتتشال، و `URL.revokeObjectURL` بيتنادى عليها.
- إنشاء: `frontend/src/components/whiteboard/PageCover.test.tsx`
- تعديل: `frontend/src/lib/whiteboard/strings.ts`، ونضيف `WB.pdf.failed = "تعذّر تحميل ملف PDF."` و `WB.pdf.retry = "إعادة المحاولة"`.

**الواجهة:**
- بتستخدم: `PdfRef` و `loadPdf` و `renderWidth` من المهمة 4.
- `type PdfSource = { page(n: number, width: number): Promise<Blob> }`، وده بيتمرّر جاهز عشان الاختبار يقدر يزيّفه.

- [ ] **الخطوة 1: الاختبارات (لازم تفشل)**
  - **صفحة PDF:** `background-image` في `<style>` بيبقى `blob:` URL، و `background-size` عرضه `var(--wb-w)`.
  - **التقليب بسرعة:** `PdfSource` بيرسم صفحة 3 ويتأخّر، وبعدين الـ prop بيتغيّر لصفحة 5 اللي بتخلص الأوّل. لما رسمة صفحة 3 تخلص متأخّرة، الصورة لازم تفضل صفحة 5.
  - **الرسم فشل:** `role="alert"` نصّه `WB.pdf.failed`، وفيه زرار `WB.pdf.retry`، ولما تدوس عليه بيطلب الرسم تاني.
- [ ] **الخطوة 2:** `npx vitest run src/components/whiteboard/PageCover.test.tsx`. المتوقَّع: يفشل.
- [ ] **الخطوة 3:** ننفّذ.
  - `background-size` للـ PDF: `var(--wb-w) auto`، و `background-repeat: no-repeat`.
- [ ] **الخطوة 4:** نفس الأمر، وبعده `npx tsc --noEmit`. المتوقَّع: الاتنين ينجحوا.

### Task 6: الاستيراد الجديد، والرجوع للطريقة القديمة، وقايمة الصفحات

**الملفات:**
- تعديل: `frontend/src/components/whiteboard/BoardCanvas.tsx`، وفيه `importFile`: فرع جديد للـ PDF.
- إنشاء: `frontend/src/lib/whiteboard/pdf-import.ts`، وفيه `importPdfFile`. المنطق ده بيتحطّ في ملف لوحده عشان يتختبر من غير `BoardCanvas`.
- إنشاء: `frontend/src/lib/whiteboard/pdf-import.test.ts`
- تعديل: `frontend/src/components/whiteboard/PagesSidebar.tsx`
- تعديل: `frontend/src/lib/whiteboard/strings.ts`
  - `WB.pdf.tooBig = "الملف كبير، فاتفتح كصور."`
  - `WB.pdf.noRoom = (left: number) => …`، والرسالة بتستخدم `counted()`، مثلاً «فاضل في السبورة ٣ صفحات بس».

**الواجهة:**
- `importPdfFile(file: File, deps: { roomLeft: number; upload(file: File): Promise<{ asset: string } | "too_large">; addPages(asset: string, name: string, screens: number[]): Promise<PageData[]>; onProgress(view: ImportView): void }): Promise<{ pages: PageData[] } | { fallback: true }>`
  - `roomLeft` بيتحسب كده: `board.max_pages - board.pages.length`.
- `upload` هو `uploadBoardImage` بعد ما يتعمّم، أو دالة شبهه للـ PDF. لو `RequestBoardFile` رفض بـ `too_large`، بترجّع `"too_large"`.

- [ ] **الخطوة 1: الاختبارات (لازم تفشل)**
  - **ملف 3 صفحات:** `upload` بيتنادى مرّة واحدة، و `addPages` بيتنادى مرّة واحدة وفيه `screens` حجمها 3.
  - **ملف 120 صفحة:** اللي بيترفع ملف 100 صفحة بس، وده عن طريق `trimPdf`.
  - **`roomLeft = 2` وملف 3 صفحات:** ما فيش رفع خالص، وبيرجّع خطأ نصّه `WB.pdf.noRoom(2)`.
  - **ملف حجمه بعد القصّ 21 ميجا:** `upload` ما يتناداش، ويرجّع `{ fallback: true }`.
  - **`upload` رجّع `"too_large"`:** بيرجّع `{ fallback: true }`، و `onProgress` اتنادى بـ `WB.pdf.tooBig`.
  - **بايتات مش PDF:** بيرجّع `WB.errors.corrupt`، وما فيش رفع.
- [ ] **الخطوة 2:** `npx vitest run src/lib/whiteboard/pdf-import.test.ts`. المتوقَّع: يفشل.
- [ ] **الخطوة 3:** ننفّذ.
  - **في `importFile`:** PDF بيروح لـ `importPdfFile`. لو رجع `fallback`، بنشغّل الطريقة القديمة (`pdfPages`) زي ما هي. الصفحات الجديدة بتدخل `list` و `session.track` بنفس طريقة `addPage` الموجودة.
  - **في `PagesSidebar`:** تحت الصورة المصغّرة لصفحة PDF بيتكتب `{name} · {page}`، والأرقام لاتيني (قرار المالك 2026-10-29).
- [ ] **الخطوة 4:** `npx vitest run src/lib/whiteboard src/components/whiteboard`، وبعده `npx tsc --noEmit`. المتوقَّع: الاتنين ينجحوا.
- [ ] **الخطوة 5:** commit للمهام 4 و 5 و 6.

### Task 7: التجربة في المتصفّح، والدمج

- [ ] نعمل تحديث كامل للصفحة (Ctrl+Shift+R) ونفتح السبورة بحساب `wb-pdf-teacher@example.test`، ونتأكّد من الحاجات دي:
  - **ملف 20 صفحة:** بيترفع مرّة واحدة. في شبكة المتصفّح يبان طلب `files` واحد وطلب `pages/pdf` واحد.
  - **التقليب والكتابة:** بنقلّب ونكتب على صفحة 3، ونرجع نلاقي الكتابة. بعد تحديث الصفحة الكتابة لسه موجودة.
  - **الوضوح:** بنكبّر الصفحة، والكلام لازم يفضل واضح.
  - **تصدير PDF:** فيه صفحة الملف وعليها الكتابة.
  - **ملف أكبر من 50 ميجا:** بيظهر «الملف كبير، فاتفتح كصور»، والصفحات بتتضاف كصور.
  - **نسخ السبورة:** النسخة بتفتح صفحات الملف.
- [ ] نشغّل اختبارات السبورة على الجهاز مرّة واحدة: `php vendor/bin/pest tests/Feature/Whiteboard` و `npx vitest run src/lib/whiteboard src/components/whiteboard`. الباقي بيشتغل على GitHub.
- [ ] نعمل فرع، ونفتح طلب دمج. الدمج بيعمل نشر لوحده، فما ندمجش غير بعد موافقة المالك.
