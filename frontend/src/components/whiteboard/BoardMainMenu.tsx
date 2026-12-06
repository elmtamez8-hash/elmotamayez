"use client";

import { MainMenu } from "@excalidraw/excalidraw";

import { WB } from "@/lib/whiteboard/strings";

/*
| OUR ☰ MENU, in place of Excalidraw's default one.
|
| The default menu carries «فتح» (replaces the whole scene from a file) and «مسح
| اللوحة», both of which destroy the page; `UIOptions` switches those two actions
| off, and this menu simply never lists them (nor the social links, the JSON
| export or the background picker, which the toolbar already owns). The one item
| added is «فتح ملف PDF أو صورة», which ADDS pages after the current one.
|
| ⚠️ This is the second file allowed to value-import the library
| (single-excalidraw-door.test.ts): `<MainMenu>` must be a child of `<Excalidraw>`.
*/
/*
| «بحث» is left out too: Excalidraw's Arabic pack has no text for it, so it showed
| English (Ctrl+F still works from the keyboard).
*/
export function BoardMainMenu({ onOpenPdf }: { onOpenPdf?: () => void }) {
  return (
    <MainMenu>
      {onOpenPdf && <MainMenu.Item onSelect={onOpenPdf}>{WB.importing.menu}</MainMenu.Item>}
      <MainMenu.DefaultItems.SaveAsImage />
      <MainMenu.DefaultItems.Help />
      <MainMenu.DefaultItems.ToggleTheme />
    </MainMenu>
  );
}
