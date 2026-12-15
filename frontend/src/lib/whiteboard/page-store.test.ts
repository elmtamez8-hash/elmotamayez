import { describe, expect, it, vi } from "vitest";

import { PageStore } from "@/lib/whiteboard/page-store";

const page = (uuid: string, elements: unknown[]) => ({ uuid, position: 0, version: 3, scene: JSON.stringify({ v: 1, elements }), background_file: null });

describe("PageStore", () => {
  it("names a page's PDF page without restoring it", () => {
    const restore = vi.fn((elements: readonly unknown[]) => elements);
    const pdf = { asset: "a-1", page: 2, name: "book" };
    const store = PageStore.of([page("a", [{ type: "frame", customData: { kind: "frame", v: 1, pdf } }]), page("b", [{ type: "frame" }])], restore);

    expect(store.pdfOf("a")).toEqual(pdf);
    expect(store.pdfOf("b")).toBeNull();
    expect(store.pdfOf("gone")).toBeNull();
    expect(restore).not.toHaveBeenCalled();
  });

  it("names every PDF the arrived pages use, each once, without restoring a page — and none for a page not arrived", () => {
    const restore = vi.fn((elements: readonly unknown[]) => elements);
    const frame = (asset: string, n: number) => [{ type: "frame", customData: { kind: "frame", v: 1, pdf: { asset, page: n, name: "f" } } }];
    const store = PageStore.of(
      [page("a", frame("x", 1)), page("b", [{ type: "frame" }]), page("c", frame("x", 30)), page("d", frame("y", 1)), { ...page("e", []), scene: null }],
      restore,
    );
    store.get("d"); // one restored already still counts

    expect(store.pdfAssets()).toEqual(["x", "y"]);
    expect(store.pdfAssets(["c", "b"])).toEqual(["x"]);
    expect(store.pdfAssets(["e"])).toEqual([]);
    expect(restore).toHaveBeenCalledTimes(1);

    store.fill([page("e", frame("z", 40))]);
    expect(store.pdfAssets(["e"])).toEqual(["z"]);
  });

  it("restores a page the first time it is read, and only that page", () => {
    const restore = vi.fn((elements: readonly unknown[]) => elements.map((e) => ({ ...(e as object), restored: true })));
    const store = PageStore.of([page("a", [{ id: "1" }]), page("b", [{ id: "2" }])], restore);

    expect(restore).not.toHaveBeenCalled();
    expect(store.has("b")).toBe(true);
    expect(store.isRestored("a")).toBe(false);

    expect(store.get("a")).toEqual([{ id: "1", restored: true }]);
    expect(store.get("a")).toBe(store.get("a")); // once
    expect(restore).toHaveBeenCalledTimes(1);
    expect(store.isRestored("a")).toBe(true);
    expect(store.isRestored("b")).toBe(false);
  });

  it("lets a write replace a page not read yet, and a delete remove it", () => {
    const restore = vi.fn((elements: readonly unknown[]) => elements);
    const store = PageStore.of([page("a", [{ id: "old" }]), page("b", [])], restore);

    store.set("a", [{ id: "new" }]);
    expect(store.get("a")).toEqual([{ id: "new" }]);
    expect(store.delete("b")).toBe(true);
    expect(store.has("b")).toBe(false);
    expect(restore).not.toHaveBeenCalled();
  });

  it("restores every page before anything walks it — a copy for the PDF has no blank pages", () => {
    const restore = vi.fn((elements: readonly unknown[]) => elements);
    const store = PageStore.of([page("a", [{ id: "1" }]), page("b", [{ id: "2" }])], restore);
    store.get("a");

    const copy = new Map(store);
    expect(copy.get("b")).toEqual([{ id: "2" }]);
    expect(store.size).toBe(2);
    expect(restore).toHaveBeenCalledTimes(2);
  });

  it("names every page's pictures without restoring any, templates aside", () => {
    const restore = vi.fn((elements: readonly unknown[]) => elements);
    const store = PageStore.of(
      [
        page("a", [{ type: "image", fileId: "p1" }, { type: "image", fileId: "template:grid:v1" }]),
        page("b", [{ type: "image", fileId: "p2", isDeleted: true }, { type: "image", fileId: "p3" }]),
      ],
      restore,
    );
    expect(store.pictureIds().sort()).toEqual(["p1", "p3"]);
    expect(store.pictureIds(["b"])).toEqual(["p3"]); // the pages named only: the first screen's go first
    expect(restore).not.toHaveBeenCalled();
    store.get("a");
    expect(store.pictureIds(["a", "missing"])).toEqual(["p1"]); // a restored page still counts
  });

  it("holds a page that has not arrived as absent, refuses to be walked, and takes it once it comes", () => {
    const pending = (uuid: string) => ({ ...page(uuid, []), scene: null });
    const store = PageStore.of([page("a", [{ id: 1 }]), pending("b"), pending("c")], (elements) => elements);

    expect(store.get("b")).toBeUndefined();
    expect(store.has("b")).toBe(false);
    expect(store.pending()).toBe(2);
    expect(() => new Map(store)).toThrow(/have not arrived/); // the PDF waits, never prints a blank page

    // A page the teacher wrote meanwhile (or deleted) is not overwritten by the late copy.
    store.set("c", [{ id: "mine" }]);
    const filled = store.fill([page("b", [{ id: 2 }]), page("c", [{ id: "late" }])]);
    expect(filled.map((p) => p.uuid)).toEqual(["b"]);
    expect(store.get("b")).toEqual([{ id: 2 }]);
    expect(store.get("c")).toEqual([{ id: "mine" }]);
    expect(store.pending()).toBe(0);
    expect(new Map(store).size).toBe(3);
  });

  it("parses an arrived page only when it is read, and names its pictures one page per task", async () => {
    const pending = (uuid: string) => ({ ...page(uuid, []), scene: null });
    const store = PageStore.of([page("a", []), pending("b"), pending("c")], (elements) => elements);
    const parse = vi.spyOn(JSON, "parse");
    store.fill([page("b", [{ type: "image", fileId: "p1" }]), page("c", [{ type: "image", fileId: "p2" }])]);
    expect(parse).not.toHaveBeenCalled(); // arriving costs nothing

    const soon = store.pictureIdsSoon(["b", "c", "gone"]);
    expect(parse).toHaveBeenCalledTimes(1); // the first page now, the next after a pause
    expect(await soon).toEqual(["p1", "p2"]);
    expect(store.get("c")).toEqual([{ type: "image", fileId: "p2" }]); // parsed once, kept
    expect(parse).toHaveBeenCalledTimes(2);
    parse.mockRestore();
  });

  it("names the pages it already holds, never one still on its way", () => {
    const store = PageStore.of([page("a", []), { ...page("b", []), scene: null }, page("c", []), { ...page("d", []), scene: null }], (e) => e);

    expect(store.held()).toEqual(["a", "c"]); // while pages are pending: no throw
    store.get("a");
    store.set("new", []);
    store.fill([page("b", [])]);
    expect(store.held().sort()).toEqual(["a", "b", "c", "new"]);
  });
});
