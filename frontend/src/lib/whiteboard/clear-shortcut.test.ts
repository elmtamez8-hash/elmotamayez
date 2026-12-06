import { describe, expect, it } from "vitest";

import { swallowsClearShortcut } from "./clear-shortcut";

const canvas = document.createElement("canvas");
const textarea = document.createElement("textarea");
const editable = document.createElement("div");
editable.setAttribute("contenteditable", "true");

describe("the clear-board shortcut", () => {
  it("is swallowed with Ctrl+Backspace on the canvas", () => {
    expect(swallowsClearShortcut({ key: "Backspace", ctrlKey: true, metaKey: false, target: canvas })).toBe(true);
  });

  it("is swallowed with Cmd+Delete on the canvas", () => {
    expect(swallowsClearShortcut({ key: "Delete", ctrlKey: false, metaKey: true, target: canvas })).toBe(true);
  });

  it("is left alone in a textarea or an editable field (deleting a word)", () => {
    expect(swallowsClearShortcut({ key: "Backspace", ctrlKey: true, metaKey: false, target: textarea })).toBe(false);
    expect(swallowsClearShortcut({ key: "Delete", ctrlKey: false, metaKey: true, target: editable })).toBe(false);
  });

  it("is left alone without a modifier (deletes the selected element)", () => {
    expect(swallowsClearShortcut({ key: "Backspace", ctrlKey: false, metaKey: false, target: canvas })).toBe(false);
    expect(swallowsClearShortcut({ key: "Delete", ctrlKey: false, metaKey: false, target: canvas })).toBe(false);
  });
});
