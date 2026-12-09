import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";

import { ApiError } from "@/lib/api";
import { createAutosave, KEEPALIVE_LIMIT, SERVER_DEBOUNCE_MS, type AutosaveDeps, type ScenePut } from "@/lib/whiteboard/autosave";
import type { DraftStore, PageDraft } from "@/lib/whiteboard/draft-store";

/*
| Spec 039 · US2 — the autosave's rules, with fake timers and every dependency
| injected (T057). Each test names the rule; a test that would stay green with the
| rule removed is no test.
*/

type Pending = { body: ScenePut; resolve: (v: { version: number; client_rev: number }) => void; reject: (e: unknown) => void };

function harness(options: { drafts?: DraftStore; idleMs?: number } = {}) {
  const calls: Pending[] = [];
  const drafts = new Map<string, PageDraft>();
  const store: DraftStore = options.drafts ?? {
    get: async (k) => drafts.get(k) ?? null,
    put: async (k, d) => {
      drafts.set(k, d);
      return "ok";
    },
    remove: async (k) => {
      drafts.delete(k);
      return "ok";
    },
  };
  const deps: AutosaveDeps = {
    boardUuid: "b",
    userUuid: "u",
    tab: "tab-1",
    put: vi.fn((_page: string, body: ScenePut) => new Promise<{ version: number; client_rev: number }>((resolve, reject) => calls.push({ body, resolve, reject }))),
    putKeepalive: vi.fn(),
    drafts: store,
    idle: (fn) => {
      const t = setTimeout(fn, options.idleMs ?? 0);
      return () => clearTimeout(t);
    },
    onState: vi.fn(),
    onConflict: vi.fn(),
    onLockLost: vi.fn(),
    onRefused: vi.fn(),
  };
  const save = createAutosave(deps);
  save.track("p1", 1, 0);
  save.setHolding(true);

  return { save, deps, calls, drafts };
}

const lastState = (deps: AutosaveDeps) => (deps.onState as ReturnType<typeof vi.fn>).mock.calls.at(-1)?.[0];
const conflict = (version: number, scene: string) =>
  new ApiError("x", 409, { code: "version_conflict", version, scene });

beforeEach(() => vi.useFakeTimers());
afterEach(() => vi.useRealTimers());

describe("autosave", () => {
  it("works out a tracked page's hash only when it first changes — a page never shown is never read", () => {
    const { save, deps } = harness();
    const lazy = vi.fn(() => 7);
    save.track("p2", 1, lazy);
    expect(lazy).not.toHaveBeenCalled();

    const reports = () => (deps.onState as ReturnType<typeof vi.fn>).mock.calls.length;
    const before = reports();
    save.change("p2", 7, () => "same"); // what it held: nothing to save
    expect(lazy).toHaveBeenCalledTimes(1);
    expect(reports()).toBe(before);

    save.change("p2", 8, () => "new");
    expect(lazy).toHaveBeenCalledTimes(1);
    expect(reports()).toBeGreaterThan(before);
    expect(lastState(deps)).not.toBe("saved");
  });

  it("sends one request 1.5 s after drawing stops, and marks dirty only on a real change", async () => {
    const { save, calls } = harness();

    save.change("p1", 0, () => "same"); // the hash it already had
    await vi.advanceTimersByTimeAsync(SERVER_DEBOUNCE_MS);
    expect(calls).toHaveLength(0);

    save.change("p1", 1, () => "a");
    await vi.advanceTimersByTimeAsync(SERVER_DEBOUNCE_MS - 1);
    expect(calls).toHaveLength(0);
    await vi.advanceTimersByTimeAsync(1);
    expect(calls).toHaveLength(1);
    expect(calls[0].body).toEqual({ tab: "tab-1", version: 1, client_rev: 1, scene: "a" });
  });

  it("queues three changes made during one unanswered PUT as ONE more request, carrying the last", async () => {
    const { save, calls, deps } = harness();
    save.change("p1", 1, () => "a");
    await vi.advanceTimersByTimeAsync(SERVER_DEBOUNCE_MS);
    expect(lastState(deps)).toBe("saving");

    for (const [hash, scene] of [[2, "b"], [3, "c"], [4, "d"]] as const) {
      save.change("p1", hash, () => scene);
      await vi.advanceTimersByTimeAsync(SERVER_DEBOUNCE_MS);
    }
    expect(calls).toHaveLength(1);

    calls[0].resolve({ version: 2, client_rev: 1 });
    await vi.advanceTimersByTimeAsync(0);
    expect(calls).toHaveLength(2);
    expect(calls[1].body).toMatchObject({ version: 2, client_rev: 2, scene: "d" });

    calls[1].resolve({ version: 3, client_rev: 2 });
    await vi.advanceTimersByTimeAsync(0);
    expect(calls).toHaveLength(2);
    expect(lastState(deps)).toBe("saved");
  });

  it("retries a lost answer with the SAME rev and scene, and sends newer work only after it", async () => {
    const { save, calls, deps } = harness();
    save.change("p1", 1, () => "a");
    await vi.advanceTimersByTimeAsync(SERVER_DEBOUNCE_MS);
    calls[0].reject(new TypeError("Failed to fetch"));
    await vi.advanceTimersByTimeAsync(0);
    expect(lastState(deps)).toBe("offline");

    save.change("p1", 2, () => "b");
    await vi.advanceTimersByTimeAsync(SERVER_DEBOUNCE_MS);
    expect(calls).toHaveLength(2);
    expect(calls[1].body).toMatchObject({ client_rev: 1, scene: "a" });

    calls[1].resolve({ version: 2, client_rev: 1 });
    await vi.advanceTimersByTimeAsync(0);
    expect(calls[2].body).toMatchObject({ version: 2, client_rev: 2, scene: "b" });
  });

  it("stops the page on a version conflict — later changes do not resume saving", async () => {
    const { save, calls, deps } = harness();
    save.change("p1", 1, () => "a");
    await vi.advanceTimersByTimeAsync(SERVER_DEBOUNCE_MS);
    calls[0].reject(conflict(5, "server"));
    await vi.advanceTimersByTimeAsync(0);
    expect(deps.onConflict).toHaveBeenCalledWith("p1", { version: 5, scene: "server" });

    save.change("p1", 2, () => "b");
    await vi.advanceTimersByTimeAsync(60_000);
    expect(calls).toHaveLength(1);
  });

  it("keeps drafting a conflicted page on this device, and says it is not saved", async () => {
    const { save, calls, deps, drafts } = harness();
    save.change("p1", 1, () => "a");
    await vi.advanceTimersByTimeAsync(SERVER_DEBOUNCE_MS);
    calls[0].reject(conflict(5, "server"));
    await vi.advanceTimersByTimeAsync(0);

    // «إلغاء»: the dialog closes, the teacher draws on.
    save.change("p1", 2, () => "after cancel");
    await vi.advanceTimersByTimeAsync(SERVER_DEBOUNCE_MS);
    expect(calls).toHaveLength(1);
    expect(drafts.get("board:b:page:p1:user:u")).toMatchObject({ scene: "after cancel", dirty: true });
    expect(lastState(deps)).toBe("failed");
  });

  it("holds only the page too large to save, and saves it again once it is smaller", async () => {
    const { save, calls, deps, drafts } = harness();
    save.track("p2", 1, 0);
    save.change("p1", 1, () => "x".repeat(100));
    await vi.advanceTimersByTimeAsync(SERVER_DEBOUNCE_MS);
    calls[0].reject(new ApiError("x", 422, { code: "scene_too_large" }));
    await vi.advanceTimersByTimeAsync(0);
    expect(deps.onRefused).toHaveBeenCalledWith("scene_too_large");

    save.change("p2", 1, () => "other page");
    save.change("p1", 2, () => "x".repeat(150)); // bigger still: not sent, but drafted
    await vi.advanceTimersByTimeAsync(SERVER_DEBOUNCE_MS);
    expect(calls.map((c) => c.body.scene)).toEqual(["x".repeat(100), "other page"]);
    expect(drafts.get("board:b:page:p1:user:u")).toMatchObject({ scene: "x".repeat(150) });

    save.change("p1", 3, () => "x".repeat(40)); // split onto another page
    await vi.advanceTimersByTimeAsync(SERVER_DEBOUNCE_MS);
    expect(calls[2].body.scene).toBe("x".repeat(40));
    calls[2].resolve({ version: 2, client_rev: calls[2].body.client_rev });
    await vi.advanceTimersByTimeAsync(0);
    expect(deps.onRefused).toHaveBeenLastCalledWith(null);
  });

  it("on lock_lost writes the draft and stops everything", async () => {
    const { save, calls, deps, drafts } = harness();
    save.change("p1", 1, () => "a");
    await vi.advanceTimersByTimeAsync(SERVER_DEBOUNCE_MS);
    save.change("p1", 2, () => "b");
    calls[0].reject(new ApiError("x", 409, { code: "lock_lost" }));
    await vi.advanceTimersByTimeAsync(0);

    expect(deps.onLockLost).toHaveBeenCalled();
    expect(drafts.get("board:b:page:p1:user:u")).toMatchObject({ scene: "b", dirty: true });
    await vi.advanceTimersByTimeAsync(60_000);
    expect(calls).toHaveLength(1);
  });

  it("does not retry a permanent refusal", async () => {
    const { save, calls, deps } = harness();
    save.change("p1", 1, () => "a");
    await vi.advanceTimersByTimeAsync(SERVER_DEBOUNCE_MS);
    calls[0].reject(new ApiError("x", 422, { code: "bad_link" }));
    await vi.advanceTimersByTimeAsync(60_000);

    expect(calls).toHaveLength(1);
    expect(deps.onRefused).toHaveBeenCalledWith("bad_link");
    expect(lastState(deps)).toBe("failed");
  });

  it("finishes the PUT in flight before a handover releases the lock", async () => {
    const { save, calls } = harness();
    save.change("p1", 1, () => "a");
    await vi.advanceTimersByTimeAsync(SERVER_DEBOUNCE_MS);

    let drained = false;
    void save.drain().then(() => (drained = true));
    await vi.advanceTimersByTimeAsync(0);
    expect(drained).toBe(false);

    calls[0].resolve({ version: 2, client_rev: 1 });
    await vi.advanceTimersByTimeAsync(0);
    expect(drained).toBe(true);
  });

  it("cancels a deleted page's timer and its draft", async () => {
    const { save, calls, drafts } = harness();
    save.change("p1", 1, () => "a");
    await vi.advanceTimersByTimeAsync(0); // the idle draft
    expect(drafts.size).toBe(1);

    save.remove("p1");
    await vi.advanceTimersByTimeAsync(SERVER_DEBOUNCE_MS);
    expect(calls).toHaveLength(0);
    expect(drafts.size).toBe(0);
  });

  it("flushes on pagehide only with no PUT in flight and under 64 KB", async () => {
    const { save, deps } = harness();
    save.change("p1", 1, () => "a");
    expect(save.flush().unsaved).toBe(true);
    expect(deps.putKeepalive).toHaveBeenCalledTimes(1);

    const big = harness();
    big.save.change("p1", 1, () => "ع".repeat(KEEPALIVE_LIMIT / 2)); // 64 KB of BYTES, but only 32 K characters
    expect(big.save.flush().unsaved).toBe(true);
    expect(big.deps.putKeepalive).not.toHaveBeenCalled();

    const busy = harness();
    busy.save.change("p1", 1, () => "a");
    await vi.advanceTimersByTimeAsync(SERVER_DEBOUNCE_MS);
    busy.save.change("p1", 2, () => "b");
    expect(busy.save.flush().unsaved).toBe(true);
    expect(busy.deps.putKeepalive).not.toHaveBeenCalled();

    const clean = harness();
    expect(clean.save.flush().unsaved).toBe(false);
  });

  it("keeps the keepalive bodies of all pages under one 64 KB budget", () => {
    const { save, deps } = harness();
    save.track("p2", 1, 0);
    save.change("p1", 1, () => "x".repeat(40 * 1024));
    save.change("p2", 1, () => "y".repeat(40 * 1024)); // each fits alone, not both
    expect(save.flush().unsaved).toBe(true);
    expect(deps.putKeepalive).toHaveBeenCalledTimes(1);
  });

  it("on leaving the board sends what waits and drafts what cannot go, instead of dropping it", async () => {
    const { save, calls, drafts } = harness();
    save.track("p2", 1, 0);
    save.change("p1", 1, () => "a");
    await vi.advanceTimersByTimeAsync(SERVER_DEBOUNCE_MS);
    save.change("p1", 2, () => "behind the PUT"); // waits for calls[0]
    save.change("p2", 1, () => "p2 within 1.5 s");

    save.leave();
    await vi.advanceTimersByTimeAsync(0);
    expect(calls.map((c) => c.body.scene)).toEqual(["a", "p2 within 1.5 s"]);
    expect(drafts.get("board:b:page:p1:user:u")).toMatchObject({ scene: "behind the PUT", dirty: true });

    await vi.advanceTimersByTimeAsync(60_000);
    expect(calls).toHaveLength(2); // saving has ended
  });

  it("writes no draft and sends nothing from a read-only tab", async () => {
    const { save, calls, drafts } = harness();
    save.setHolding(false);
    save.change("p1", 1, () => "a");
    await vi.advanceTimersByTimeAsync(SERVER_DEBOUNCE_MS);

    expect(calls).toHaveLength(0);
    expect(drafts.size).toBe(0);
  });

  it("says the protection is off when the device refuses to store drafts", async () => {
    const refusing: DraftStore = { get: async () => "unavailable", put: async () => "unavailable", remove: async () => "unavailable" };
    const { save, calls, deps } = harness({ drafts: refusing });
    save.change("p1", 1, () => "a");
    await vi.advanceTimersByTimeAsync(SERVER_DEBOUNCE_MS);
    calls[0].resolve({ version: 2, client_rev: 1 });
    await vi.advanceTimersByTimeAsync(0);

    expect(lastState(deps)).toBe("unprotected");
  });

  it("leaves no «unsaved» draft when the idle write runs after the server acknowledged", async () => {
    // The browser was busy: the idle callback fires at its 2-second timeout, after the PUT.
    const { save, calls, drafts } = harness({ idleMs: 2000 });
    save.change("p1", 1, () => "a");
    await vi.advanceTimersByTimeAsync(SERVER_DEBOUNCE_MS);
    calls[0].resolve({ version: 2, client_rev: 1 });
    await vi.advanceTimersByTimeAsync(2000);

    expect(drafts.size).toBe(0);
  });

  it("resumes saving when the lock comes back after it was lost", async () => {
    const { save, calls, deps } = harness();
    save.change("p1", 1, () => "a");
    await vi.advanceTimersByTimeAsync(SERVER_DEBOUNCE_MS);
    calls[0].reject(new ApiError("x", 409, { code: "lock_lost" }));
    await vi.advanceTimersByTimeAsync(0);
    expect(deps.onLockLost).toHaveBeenCalled();

    // The board comes back to this tab: its pages are tracked again, and drawing saves.
    save.track("p1", 3, 0);
    save.setHolding(true);
    save.change("p1", 9, () => "after");
    await vi.advanceTimersByTimeAsync(SERVER_DEBOUNCE_MS);

    expect(calls).toHaveLength(2);
    expect(calls[1].body).toMatchObject({ version: 3, scene: "after" });
  });

  it("stops only the page the server no longer has", async () => {
    const { save, calls, deps } = harness();
    save.track("p2", 1, 0);
    save.change("p1", 1, () => "gone");
    save.change("p2", 1, () => "kept");
    await vi.advanceTimersByTimeAsync(SERVER_DEBOUNCE_MS);
    calls[0].reject(new ApiError("x", 404, null));
    calls[1].resolve({ version: 2, client_rev: 2 });
    await vi.advanceTimersByTimeAsync(0);

    expect(deps.onRefused).not.toHaveBeenCalled();
    save.change("p2", 2, () => "more");
    await vi.advanceTimersByTimeAsync(SERVER_DEBOUNCE_MS);
    expect(calls[2].body).toMatchObject({ scene: "more" });
  });
});
