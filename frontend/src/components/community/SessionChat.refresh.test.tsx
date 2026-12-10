import { act, render, screen } from "@testing-library/react";
import { beforeEach, describe, expect, it, vi } from "vitest";

import { SessionChat } from "./SessionChat";
import type { ChatMessage, Conversation } from "@/lib/conversations";

/*
 * Every attendee of a live room holds this listener, so each frame is one GET
 * per open tab. The frame stays two identifiers and the room still re-reads
 * through the authenticated route (community.md) — what is pinned here is that
 * the sender's own echo costs nothing, and a burst during one pending read costs
 * one more read rather than one per frame.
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
  messages: [] as Array<{ resolve: (value: { data: unknown[] }) => void }>,
  handler: null as null | ((payload: { message_uuid: string; conversation_uuid: string }) => void),
}));

const room = {
  uuid: "r-1",
  kind: "session",
  can_moderate: false,
  is_locked: false,
} as unknown as Conversation;

vi.mock("@/lib/conversations", async (importOriginal) => ({
  ...(await importOriginal<typeof import("@/lib/conversations")>()),
  rooms: { open: () => Promise.resolve(room), report: vi.fn(), markHelpful: vi.fn(), setLock: vi.fn() },
  conversations: {
    messages: () => {
      const next = deferred<{ data: unknown[] }>();
      calls.messages.push(next);

      return next.promise;
    },
    send: vi.fn(),
  },
}));

vi.mock("@/lib/echo", () => ({
  listen: (_channel: string, _event: string, handler: (payload: { message_uuid: string; conversation_uuid: string }) => void) => {
    calls.handler = handler;

    return Promise.resolve(() => undefined);
  },
}));

vi.mock("@/lib/auth-context", () => ({ useAuth: () => ({ user: { uuid: "u-1" } }) }));

function message(uuid: string, minute: number): ChatMessage {
  return {
    uuid,
    body: `سؤال ${uuid}`,
    sender_uuid: "u-2",
    sender_name: "سلمى",
    is_helpful: false,
    sender_rank: null,
    sender_level: null,
    attachment: null,
    created_at: `2026-09-28T10:0${minute}:00+00:00`,
  } as ChatMessage;
}

async function answer(index: number, data: unknown[]): Promise<void> {
  await act(async () => {
    calls.messages[index].resolve({ data });
  });
}

async function frame(messageUuid: string): Promise<void> {
  await act(async () => {
    calls.handler?.({ message_uuid: messageUuid, conversation_uuid: "r-1" });
  });
}

async function settle(): Promise<void> {
  await act(async () => {
    await new Promise((resolve) => setTimeout(resolve, 0));
  });
}

describe("SessionChat — the socket frame", () => {
  beforeEach(() => {
    calls.messages = [];
    calls.handler = null;
  });

  it("does not re-read the room for a message it already holds", async () => {
    render(<SessionChat kind="session" uuid="s-1" />);
    await settle();
    await answer(0, [message("m-1", 0)]);
    await settle();

    await frame("m-1");
    await settle();

    expect(calls.messages).toHaveLength(1);
  });

  it("answers a burst of frames during one pending read with exactly one more read", async () => {
    render(<SessionChat kind="session" uuid="s-1" />);
    await settle();
    await answer(0, [message("m-1", 0)]);
    await settle();

    await frame("n-1");
    await frame("n-2");
    await frame("n-3");
    expect(calls.messages).toHaveLength(2);

    await answer(1, [message("m-1", 0), message("n-1", 1)]);
    await settle();
    expect(calls.messages).toHaveLength(3);

    await answer(2, [message("m-1", 0), message("n-1", 1), message("n-2", 2), message("n-3", 3)]);
    await settle();

    expect(calls.messages).toHaveLength(3);
    expect(screen.getAllByTestId("chat-message")).toHaveLength(4);
  });
});
