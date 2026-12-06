/**
 * Ctrl/Cmd+Backspace and Ctrl/Cmd+Delete open Excalidraw's «مسح اللوحة» dialog
 * (0.18.1 opens it without asking `canvasActions.clearCanvas`), and confirming it
 * wipes the page. The board swallows the shortcut — except inside a text field,
 * where it deletes a word (Excalidraw's text editor is a textarea).
 *
 * Pure: takes the facts of the event, imports nothing from the library.
 */
export interface ShortcutFacts {
  key: string;
  ctrlKey: boolean;
  metaKey: boolean;
  target: EventTarget | null;
}

export function inWritableField(target: EventTarget | null): boolean {
  return target instanceof Element && target.closest("input, textarea, select, [contenteditable]:not([contenteditable='false'])") !== null;
}

export function swallowsClearShortcut(event: ShortcutFacts): boolean {
  if (event.key !== "Backspace" && event.key !== "Delete") return false;
  if (!event.ctrlKey && !event.metaKey) return false;
  return !inWritableField(event.target);
}
