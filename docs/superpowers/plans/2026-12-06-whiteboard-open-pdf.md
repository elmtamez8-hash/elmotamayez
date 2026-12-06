# فتح PDF على السبورة: خطة التنفيذ

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**الهدف:** ميزة فتح PDF الموجودة تبقى ظاهرة. زرار «فتح PDF» في الشريط، وبند في قايمة ☰، وزرار عربي بدل خانة الملف الأصلية بتاعة المتصفّح.

**طريقة البناء:**
- `BoardCanvas` بيمتلك خانة ملف واحدة مخفية (`<input type="file" hidden>`)، ودالة `openPicker()` بتفتحها.
- الأماكن الثلاثة اللي بتفتح الملف كلها بتنادي `openPicker()`، والخانة بتسلّم الملف لـ `importFile` الموجودة.
- التقدّم بيظهر في سطر حالة اللوحة (`status`)، فبيبان حتى لو صندوق الإعدادات مقفول.

**الأدوات:** Next.js 15، و React، و `@excalidraw/excalidraw` 0.18.1، و vitest + Testing Library.

**التصميم:** `docs/superpowers/specs/2026-12-06-whiteboard-open-pdf-design.md`

## قيود عامّة

- الخانة بتقبل نفس الأنواع: `application/pdf,.pdf,image/png,image/jpeg`.
- النصوص كلها عربي ومكانها `lib/whiteboard/strings.ts` (`WB`)، وممنوع أيّ نص إنجليزي ظاهر.
- ممنوع أيّ زرار ظاهر يستبدل محتوى الصفحة أو يمسحه: `loadScene: false` و `clearCanvas: false`. الإعدادين دول بيقفلوا الأكشن نفسه واختصار Ctrl+O (الشرط في Excalidraw 0.18.1 بيقرأ `UIOptions.canvasActions`)، لكن مش بيقفلوا حوار «مسح اللوحة» اللي بيفتح بـ Ctrl/Cmd+Backspace أو Ctrl/Cmd+Delete، لأن الكود بيفتحه من غير ما يسأل `canvasActions`. الحوار ده بيتصدّ في `BoardCanvas` بمستمع keydown في مرحلة الالتقاط (`swallowsClearShortcut`)، ويسيب الكتابة جوّه حقل نصّ شغّالة.
- `BoardCanvas` بيستورد من المكتبة مكوّن `<Excalidraw>` بس، فقايمة ☰ تتعمل في ملف لوحدها.
- طريقة التحويل، والحدّ الأقصى (100 صفحة)، والسيرفر: من غير أيّ تغيير.

## نقاط المراجعة

1. **حد ماسك السبورة غيرك:** زرار «فتح PDF» وبند القايمة ما يظهروش. الاختبار في المهمة 2 والمهمة 3.
2. **استيراد شغّال ودوست تاني:** الزرار يتعطّل لحد ما الاستيراد يخلص. الاختبار في المهمة 1، ويتنفّذ في المهمة 2 بنفس شرط `busy`.
3. **اخترت نفس الملف مرّتين ورا بعض:** لازم يتضاف تاني، وده بيحصل عن طريق تصفير `value` الخانة. الاختبار في المهمة 2.
4. **ألغيت نافذة اختيار الملف:** ما يحصلش أيّ حاجة، ولا تظهر رسالة. ده بيتغطّى لأن `onChange` بيتجاهل لو مفيش ملف.
5. **ملف تالف:** رسالة الخطأ العربية الموجودة تظهر في سطر الحالة. الاختبار في المهمة 1.

---

### Task 1: `ImportPanel` بزرار عربي بدل خانة الملف

**الملفات:**
- تعديل: `frontend/src/components/whiteboard/ImportPanel.tsx`
- تعديل: `frontend/src/components/whiteboard/ImportPanel.test.tsx`

**الواجهة:**
- بيقدّم: `ImportPanel({ view, onChoose }: { view: ImportView; onChoose: () => void })`. الـ prop القديم `onFile` بيتشال.
- بيقدّم: `ImportStatus({ view }: { view: ImportView })`، وده سطر الحالة والخطأ اللي بيترسم دلوقتي جوّه اللوحة، بس بقى مكوّن لوحده عشان المهمة 2 تستخدمه.

- [ ] **الخطوة 1: نكتب الاختبار الأول (لازم يفشل)**
  - الزرار `getByRole("button", { name: WB.importing.choose })` بينادي `onChoose` لما تدوس عليه.
  - الزرار بيكون `disabled` في حالة `converting`، ومش معطّل في حالة `done`.
  - مفيش `input[type=file]` في الصفحة (`container.querySelector('input[type="file"]')` يرجّع `null`).
  - `ImportStatus` بيعرض نفس نصوص الحالة (`converting` و `done` و `capped`)، ونص الخطأ في `role="alert"`.
- [ ] **الخطوة 2:** نشغّل `npx vitest run src/components/whiteboard/ImportPanel.test.tsx`. المتوقَّع: يفشل.
- [ ] **الخطوة 3:** ننفّذ التعديل.
  - الزرار من نوع `Button` من `components/ui`، والنص اللي عليه `WB.importing.choose`.
  - نسيب التلميح `WB.importing.hint` زي ما هو.
- [ ] **الخطوة 4:** نشغّل نفس الأمر. المتوقَّع: ينجح.

### Task 2: خانة واحدة مخفية في `BoardCanvas`، وزرار «فتح PDF» في الشريط

**الملفات:**
- تعديل: `frontend/src/components/whiteboard/BoardToolbar.tsx`، ونضيف prop اسمه `onOpenPdf?: () => void`.
- تعديل: `frontend/src/components/whiteboard/BoardCanvas.tsx`.
- تعديل: `frontend/src/lib/whiteboard/strings.ts`، ونضيف `WB.importing.open = "فتح PDF"`.
- اختبار: `frontend/src/components/whiteboard/BoardToolbar.test.tsx`.

**الواجهة:**
- بتستخدم: `ImportPanel({ view, onChoose })` و `ImportStatus({ view })` من المهمة 1.
- بتقدّم: `openPicker: () => void` جوّه `BoardCanvas`، والمهمة 3 بتمرّرها.

- [ ] **الخطوة 1: نكتب الاختبار (لازم يفشل)**
  - `BoardToolbar` لمّا ياخد `onOpenPdf` بيعرض `getByRole("button", { name: WB.importing.open })`، ولمّا تدوس عليه بينادي `onOpenPdf`.
  - من غير `onOpenPdf` الزرار ما يظهرش.
  - الزرار بيظهر سواء اللوحة مفتوحة أو مطويّة، جنب «عرض».
- [ ] **الخطوة 2:** نشغّل `npx vitest run src/components/whiteboard/BoardToolbar.test.tsx`. المتوقَّع: يفشل.
- [ ] **الخطوة 3:** ننفّذ.
  - **في `BoardToolbar`:** `IconButton` بأيقونة الاستيراد الموجودة في `MENU_ICONS.import` لو موجودة، والنص اللي عليه `WB.importing.open`، ونحطّه قبل «عرض».
  - **في `BoardCanvas`:**
    - `const picker = useRef<HTMLInputElement>(null)`.
    - `<input ref={picker} type="file" hidden accept=…>`، و `onChange` بياخد أوّل ملف، وبيصفّر `value`، وبينادي `importFile`.
    - `openPicker = () => { if (session.held && !busy) picker.current?.click(); }`.
    - نمرّر `onOpenPdf={session.held ? openPicker : undefined}`، و `ImportPanel` ياخد `onChoose={openPicker}`.
    - نحطّ `<ImportStatus view={importView} />` جوّه `status`، تحت `SaveIndicator`/`LockBanner`.
    - `busy` معناها: `importView.phase` بتساوي `"reading"` أو `"converting"`.
- [ ] **الخطوة 4:** نشغّل نفس الأمر، وبعده `npx tsc --noEmit`. المتوقَّع: الاتنين ينجحوا.

### Task 3: قايمة ☰ بتاعتنا

**الملفات:**
- إنشاء: `frontend/src/components/whiteboard/BoardMainMenu.tsx`
- إنشاء: `frontend/src/components/whiteboard/BoardMainMenu.test.tsx`
- تعديل: `frontend/src/components/whiteboard/BoardCanvas.tsx`، ونحطّ `<BoardMainMenu onOpenPdf={session.held ? openPicker : undefined} />` جوّه `<Excalidraw>`، ونعدّل `UI_OPTIONS`.
- تعديل: `frontend/src/lib/whiteboard/strings.ts`، ونضيف `WB.importing.menu = "فتح ملف PDF أو صورة"`.

**الواجهة:**
- بتستخدم: `openPicker` من المهمة 2.
- بتقدّم: `BoardMainMenu({ onOpenPdf }: { onOpenPdf?: () => void })`.

- [ ] **الخطوة 1: نكتب الاختبار (لازم يفشل)**
  - الاختبار بيزيّف `@excalidraw/excalidraw` بـ `vi.mock`: كل مكوّن من `MainMenu` و `MainMenu.Item` و `MainMenu.DefaultItems.*` بيترسم `<div data-item="<اسمه>">` وجوّاه محتواه.
  - مع `onOpenPdf`: أوّل بند نصّه `WB.importing.menu`، ولمّا تدوس عليه بينادي `onOpenPdf`.
  - بنود القايمة الجاهزة بالظبط بالترتيب ده: `SaveAsImage` و `Help` و `ToggleTheme`. (`SearchMenu` اتشال: Excalidraw 0.18.1 ما فيهوش نص عربي ليه، وCtrl+F لسه شغّال.)
  - البنود دي ما تظهرش أبداً: `LoadScene` و `ClearCanvas` و `Socials` و `Export` و `ChangeCanvasBackground`.
  - من غير `onOpenPdf` بند الـ PDF ما يظهرش.
- [ ] **الخطوة 2:** نشغّل `npx vitest run src/components/whiteboard/BoardMainMenu.test.tsx`. المتوقَّع: يفشل.
- [ ] **الخطوة 3:** ننفّذ.
  - `BoardMainMenu` بيرسم `<MainMenu>` وجوّاه البنود، وبيستورد `MainMenu` من `@excalidraw/excalidraw`.
  - `UI_OPTIONS = { canvasActions: { changeViewBackgroundColor: false, loadScene: false, clearCanvas: false } }`.
- [ ] **الخطوة 4:** نشغّل نفس الأمر، وبعده `npx tsc --noEmit`. المتوقَّع: الاتنين ينجحوا.

### Task 4: التحقّق في المتصفّح، والدمج

- [ ] نعمل تحديث كامل للصفحة (Ctrl+Shift+R) ونفتح سبورة بحساب `wb-pdf-teacher@example.test`، ونتأكّد من الحاجات دي:
  - زرار «فتح PDF» بيفتح نافذة اختيار الملف، والملف بيتضاف، والتقدّم بيظهر واللوحة مطويّة.
  - قايمة ☰ أوّل بند فيها «فتح ملف PDF أو صورة»، ومفيهاش «فتح» القديم، ولا «إعادة تعيين اللوحة»، ولا روابط GitHub أو Discord.
  - الضغط على Ctrl+O ما بيفتحش نافذة استبدال المحتوى.
- [ ] نشغّل اختبارات الواجهة اللي اتغيّرت مرّة واحدة: `npx vitest run src/components/whiteboard`، وبعدها `npx tsc --noEmit`.
- [ ] نعمل فرع جديد، ونعمل commit، ونفتح طلب دمج.
