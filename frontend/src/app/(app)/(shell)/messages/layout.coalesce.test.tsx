import { act, render } from "@testing-library/react";
import { beforeEach, describe, expect, it, vi } from "vitest";

import type { Conversation } from "@/lib/conversations";

import MessagesLayout from "./MessagesShell";

/*
 * The sidebar re-reads the whole conversation list and the online dots on every
 * `message.posted` frame on `user.{uuid}`. A burst of frames while one read is
 * out used to send one list GET and one online GET per frame, of which only the
 * last answer was used. Now a frame during a read marks it stale and exactly one
 * trailing read follows (`lib/chat-refresh.ts`) — and the frame still only
 * decides WHEN to read: every read goes through the API.
 */

type Deferred<T> = { promise: Promise<T>; resolve: (value: T) => void };

function deferred<T>(): Deferred<T> {
  let resolve!: (value: T) => void;
  const promise = new Promise<T>((res) => {
    resolve = res;
  });

  return { promise, resolve };
}

const calls = vi.hoisted(() => ({
  list: [] as Array<Deferred<{ data: Conversation[] }>>,
  online: [] as Array<Deferred<{ online: string[] }>>,
  frame: null as null | ((payload?: unknown) => void),
}));

vi.mock("@/lib/conversations", async (importOriginal) => {
  const actual = await importOriginal<typeof import("@/lib/conversations")>();

  return {
    ...actual,
    conversations: {
      ...actual.conversations,
      list: () => {
        const next = deferred<{ data: Conversation[] }>();
        calls.list.push(next);

        return next.promise;
      },
      online: () => {
        const next = deferred<{ online: string[] }>();
        calls.online.push(next);

        return next.promise;
      },
    },
  };
});

vi.mock("@/lib/echo", () => ({
  listen: (_channel: string, _event: string, handler: (payload?: unknown) => void) => {
    calls.frame = handler;

    return Promise.resolve(() => undefined);
  },
}));
vi.mock("@/lib/auth-context", () => ({ useAuth: () => ({ user: { uuid: "u-1" } }) }));
vi.mock("next/navigation", () => ({ usePathname: () => "/messages" }));

describe("MessagesLayout — a burst of frames", () => {
  beforeEach(() => {
    calls.list = [];
    calls.online = [];
    calls.frame = null;
  });

  it("re-reads the list and the dots once per burst, not once per frame", async () => {
    render(
      <MessagesLayout>
        <div />
      </MessagesLayout>,
    );

    // Let the subscription settle, then answer the first load and the first dots.
    await act(async () => undefined);
    await act(async () => {
      calls.list[0].resolve({ data: [] });
      calls.online[0].resolve({ online: [] });
    });

    expect(calls.frame).not.toBeNull();
    expect(calls.list).toHaveLength(1);
    expect(calls.online).toHaveLength(1);

    // Five messages arrive inside one round-trip.
    act(() => {
      for (let i = 0; i < 5; i++) calls.frame?.({ conversation_uuid: "c-1", message_uuid: `m-${i}` });
    });

    expect(calls.list).toHaveLength(2);
    expect(calls.online).toHaveLength(2);

    // The read settles: exactly one trailing read for everything that arrived during it.
    await act(async () => {
      calls.list[1].resolve({ data: [] });
      calls.online[1].resolve({ online: [] });
    });

    expect(calls.list).toHaveLength(3);
    expect(calls.online).toHaveLength(3);

    await act(async () => {
      calls.list[2].resolve({ data: [] });
      calls.online[2].resolve({ online: [] });
    });

    // Quiet again: nothing more is asked.
    expect(calls.list).toHaveLength(3);
    expect(calls.online).toHaveLength(3);
  });
});
