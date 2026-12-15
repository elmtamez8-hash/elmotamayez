import { act, fireEvent, render, screen } from "@testing-library/react";
import { beforeEach, describe, expect, it, vi } from "vitest";

import type { ChatMessage, Conversation } from "@/lib/conversations";

import MessagesLayout from "../layout";
import ConversationPage from "./page";

/*
 * What one open thread costs the server and the browser.
 *
 * ⚠️ THE FRAME IS TWO IDENTIFIERS AND THE PAGE STILL FETCHES (community.md). What
 * these tests pin is HOW OFTEN: the sender's own echo is a message the page already
 * holds, and a burst of frames during one pending GET needs exactly one more GET
 * after it, not one per frame. And typing a sentence must not redraw every bubble
 * of the thread once per key, and opening a thread must not re-read the list the
 * layout beside it already holds.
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
  list: [] as Array<string | undefined>,
  listRows: [] as unknown[],
  handlers: new Map<string, (payload: { message_uuid: string; conversation_uuid: string }) => void>(),
  formatTime: 0,
  pathname: "/messages/c-1",
}));

vi.mock("@/lib/conversations", async (importOriginal) => {
  const actual = await importOriginal<typeof import("@/lib/conversations")>();

  return {
    ...actual,
    conversations: {
      ...actual.conversations,
      messages: () => {
        const next = deferred<{ data: unknown[] }>();
        calls.messages.push(next);

        return next.promise;
      },
      list: (include?: string) => {
        calls.list.push(include);

        return Promise.resolve({ data: calls.listRows });
      },
      online: () => Promise.resolve({ online: [] }),
    },
  };
});

vi.mock("@/lib/labels", async (importOriginal) => {
  const actual = await importOriginal<typeof import("@/lib/labels")>();

  return {
    ...actual,
    formatTime: (value: string | null) => {
      calls.formatTime++;

      return actual.formatTime(value);
    },
  };
});

vi.mock("@/lib/echo", () => ({
  listen: (channel: string, _event: string, handler: (payload: { message_uuid: string; conversation_uuid: string }) => void) => {
    calls.handlers.set(channel, handler);

    return Promise.resolve(() => undefined);
  },
  join: () => Promise.resolve({ release: () => undefined, whisper: null }),
}));

vi.mock("@/lib/auth-context", () => ({ useAuth: () => ({ user: { uuid: "u-1" } }) }));
vi.mock("next/navigation", () => ({
  useParams: () => ({ uuid: "c-1" }),
  usePathname: () => calls.pathname,
}));

function message(uuid: string, at: string): ChatMessage {
  return {
    uuid,
    body: `رسالة ${uuid}`,
    sender_uuid: "u-2",
    sender_name: "سلمى",
    is_helpful: false,
    sender_rank: null,
    sender_level: null,
    attachment: null,
    created_at: at,
  } as ChatMessage;
}

function row(uuid: string): Conversation {
  return {
    uuid,
    kind: "private",
    student_name: "سلمى",
    student_uuid: null,
    counterparty_name: `الطرف ${uuid}`,
    counterparty_avatar_url: null,
    can_moderate: false,
    last_message: { body: "أهلاً", created_at: "2026-09-28T10:00:00+00:00" },
    updated_at: "2026-09-28T10:00:00+00:00",
  } as unknown as Conversation;
}

const thread = [
  message("m-1", "2026-09-28T10:00:00+00:00"),
  message("m-2", "2026-09-28T10:01:00+00:00"),
  message("m-3", "2026-09-28T10:02:00+00:00"),
];

async function answerMessages(index: number, data: unknown[] = thread): Promise<void> {
  await act(async () => {
    calls.messages[index].resolve({ data });
  });
}

async function frame(messageUuid: string): Promise<void> {
  await act(async () => {
    calls.handlers.get("conversation.c-1")?.({ message_uuid: messageUuid, conversation_uuid: "c-1" });
  });
}

async function settle(): Promise<void> {
  await act(async () => {
    await new Promise((resolve) => setTimeout(resolve, 0));
  });
}

describe("ConversationPage — the socket frame", () => {
  beforeEach(() => {
    calls.messages = [];
    calls.list = [];
    calls.listRows = [row("c-1")];
    calls.handlers = new Map();
  });

  it("does not re-read the thread for a message it already holds — the sender's own echo", async () => {
    render(<ConversationPage />);
    await answerMessages(0);
    await settle();

    expect(calls.messages).toHaveLength(1);

    await frame("m-3");
    await settle();

    expect(calls.messages).toHaveLength(1);
  });

  it("answers a burst of frames during one pending read with exactly one more read", async () => {
    render(<ConversationPage />);
    await answerMessages(0);
    await settle();

    await frame("n-1");
    expect(calls.messages).toHaveLength(2);

    // Two more arrive while that read is still out.
    await frame("n-2");
    await frame("n-3");
    expect(calls.messages).toHaveLength(2);

    await answerMessages(1, [...thread, message("n-1", "2026-09-28T10:03:00+00:00")]);
    await settle();

    // One trailing read for both, and no more.
    expect(calls.messages).toHaveLength(3);

    await answerMessages(2, [
      ...thread,
      message("n-1", "2026-09-28T10:03:00+00:00"),
      message("n-2", "2026-09-28T10:04:00+00:00"),
      message("n-3", "2026-09-28T10:05:00+00:00"),
    ]);
    await settle();

    expect(calls.messages).toHaveLength(3);
    expect(screen.getAllByTestId("chat-message")).toHaveLength(6);
  });
});

describe("ConversationPage — typing", () => {
  beforeEach(() => {
    calls.messages = [];
    calls.list = [];
    calls.listRows = [row("c-1")];
    calls.handlers = new Map();
  });

  it("does not redraw the messages on every key", async () => {
    render(<ConversationPage />);
    await answerMessages(0);
    await settle();

    const before = calls.formatTime;
    const box = screen.getByRole("textbox");

    for (const text of ["م", "مر", "مرح", "مرحب", "مرحبا"]) {
      fireEvent.change(box, { target: { value: text } });
    }

    await settle();

    expect(calls.formatTime - before).toBe(0);
  });
});

describe("ConversationPage — the thread's own row", () => {
  beforeEach(() => {
    calls.messages = [];
    calls.list = [];
    calls.handlers = new Map();
  });

  it("takes the row from the list the layout already holds, with no second read", async () => {
    calls.listRows = [row("c-1"), row("c-2")];

    render(
      <MessagesLayout>
        <ConversationPage />
      </MessagesLayout>,
    );
    await answerMessages(0);
    await settle();

    expect(calls.list).toEqual([undefined]);
    expect(screen.getAllByText("الطرف c-1").length).toBeGreaterThan(0);
  });

  it("asks for the row by name only when the layout's list does not carry it — and once", async () => {
    // A thread with no message yet is left off the list.
    calls.listRows = [row("c-2")];

    render(
      <MessagesLayout>
        <ConversationPage />
      </MessagesLayout>,
    );
    await answerMessages(0);
    await settle();

    expect(calls.list).toEqual([undefined, "c-1"]);

    // The layout re-reads its list on every message; the absent row is not
    // asked for again each time.
    await act(async () => {
      window.dispatchEvent(new CustomEvent("conversations:changed"));
    });
    await settle();

    expect(calls.list.filter((include) => include === "c-1")).toHaveLength(1);
  });

  it("still finds its row on a page with no layout around it", async () => {
    calls.listRows = [row("c-1")];

    render(<ConversationPage />);
    await answerMessages(0);
    await settle();

    expect(calls.list).toEqual(["c-1"]);
  });
});
