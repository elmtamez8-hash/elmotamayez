"use client";

import { useParams } from "next/navigation";
import { useCallback, useContext, useEffect, useMemo, useRef, useState } from "react";

import { ChatHeader } from "@/components/community/ChatHeader";
import { Composer, type PendingAttachment } from "@/components/community/Composer";
import { ConversationRowsContext } from "@/components/community/ConversationRowsContext";
import { MessageList } from "@/components/community/MessageList";
import { Alert } from "@/components/ui/Alert";
import { ErrorState } from "@/components/ui/states/ErrorState";
import { RowsSkeleton } from "@/components/ui/states/LoadingSkeleton";
import { useAuth } from "@/lib/auth-context";
import {
  AttachmentRefused,
  CHAT_PRESENCE_CHANGED,
  conversations,
  mergeMessages,
  moderation,
  rooms,
  type ChatMessage,
  type Conversation,
} from "@/lib/conversations";
import { coalesce, holds } from "@/lib/chat-refresh";
import { join, listen } from "@/lib/echo";
import { fieldErrors } from "@/lib/api";
import { userMessage } from "@/lib/errors";
import { throttleWhisper, useTypingIndicator } from "@/lib/typing-indicator";

/**
 * One thread (spec 010 · US2 · `FR-054`).
 *
 * ⚠️ EVERYTHING WORKS WITH THE SOCKET SWITCHED OFF. The page fetches on mount,
 * the send returns the saved message, and `listen()` resolves to a no-op
 * unsubscribe when there is no connection to be had — so a reader with no
 * websocket sees a chat that is one reload behind rather than a blank screen.
 * That is `SC-015`, measured for real on 2026-08-23 by killing `reverb` mid
 * session, and it is why nothing here awaits a connection before rendering.
 *
 * ⚠️ AND THE SOCKET DELIVERS AN IDENTIFIER, NEVER A BODY. The handler re-fetches
 * the newest page through the authenticated route: the payload carries no words,
 * so a reader whose permission was withdrawn mid-connection is refused at that
 * fetch instead of being served the message on a channel nobody can revoke.
 *
 * ⚠️ AND CATCHING UP RE-FETCHES THE NEWEST PAGE rather than asking for everything
 * after a cursor. Commit order is not id order on MySQL, so a row committed late
 * can carry a lower id than one already delivered — an `after=` cursor would step
 * over it and never come back.
 */
export default function ConversationPage() {
  const params = useParams<{ uuid: string }>();
  const uuid = params.uuid;

  const { user } = useAuth();

  const [messages, setMessages] = useState<ChatMessage[]>([]);
  const [state, setState] = useState<"loading" | "ready" | "error">("loading");
  const [problem, setProblem] = useState<string | null>(null);
  const [notice, setNotice] = useState<string | null>(null);
  const [bodyError, setBodyError] = useState<string | undefined>(undefined);
  const [draft, setDraft] = useState("");
  const [sending, setSending] = useState(false);
  const [banned, setBanned] = useState(false);
  /** How many OTHER people have this thread open right now. Never stored. */
  const [present, setPresent] = useState(0);
  const { typing, heard, settle } = useTypingIndicator();
  const [pending, setPending] = useState<PendingAttachment | null>(null);
  const [moderating, setModerating] = useState(false);
  const [olderExhausted, setOlderExhausted] = useState(false);

  /*
   * ⚠️ AT MOST ONE WHISPER EVERY TWO SECONDS (`throttleWhisper`). One per
   * keystroke is one FRAME per keystroke — Reverb's own rate limiter would begin
   * dropping them mid-sentence and the indicator on the other side would flicker
   * rather than hold. A ref, not state: the throttle has to survive re-renders and
   * the channel's `whisper` arrives after the first one.
   */
  const whisper = useRef<(() => void) | null>(null);
  const announceTyping = useMemo(() => throttleWhisper(() => whisper.current?.()), []);

  /*
   * Their message arrived, so they have stopped typing — cleared at once rather
   * than after the three-second expiry, which read as «still typing» under the
   * very message they had just sent.
   */
  const newest = messages[messages.length - 1];

  useEffect(() => {
    if (newest !== undefined) settle(newest.sender_uuid);
  }, [newest, settle]);

  // Tell the list beside this thread whether the other end is here (the dot).
  useEffect(() => {
    const announce = (isPresent: boolean): void => {
      window.dispatchEvent(
        new CustomEvent(CHAT_PRESENCE_CHANGED, { detail: { uuid, present: isPresent } }),
      );
    };

    announce(present > 0);

    return () => announce(false);
  }, [uuid, present]);

  const refresh = useCallback(
    (mode: "initial" | "catch-up") => {
      if (mode === "initial") setState("loading");

      return conversations
        .messages(uuid)
        .then((response) => {
          setMessages((current) => mergeMessages(current, response.data ?? []));
          setState("ready");
          setProblem(null);
        })
        .catch((error: unknown) => {
          setProblem(userMessage(error));

          // A failed catch-up leaves what is already on screen: the thread is
          // still true, it is merely not the newest. Only the first load has
          // nothing to fall back on.
          if (mode === "initial") setState("error");
        });
    },
    [uuid],
  );

  useEffect(() => {
    refresh("initial");
  }, [refresh]);

  /*
   * What the frame handler and «older» read without re-subscribing or re-creating
   * a callback on every message (a new callback would redraw every bubble).
   */
  const held = useRef(messages);

  useEffect(() => {
    held.current = messages;
  }, [messages]);

  /*
   * ⚠️ ONLY THE CATCH-UP IS COALESCED. The first load and its retry stay direct:
   * folded into a trailing catch-up that failed, they would leave the skeleton up.
   */
  const catchUp = useMemo(() => coalesce(() => refresh("catch-up")), [refresh]);

  /*
   * The thread's own row, for the title and the moderation control.
   *
   * ⚠️ TAKEN FROM THE LIST RATHER THAN FROM A SECOND ENDPOINT. `GET /conversations`
   * already answers who the counterpart is and whether this reader may moderate,
   * and the layout above has just fetched it — a `GET /conversations/{uuid}` built
   * for this heading would be a second place for «who am I talking to» to be
   * answered, and the two would disagree the first time one of them changed.
   *
   * ⚠️ AND TAKEN FROM THE LAYOUT'S OWN ROWS, NOT A SECOND READ OF THE SAME LIST.
   * The page asks by name only when there is no list to take it from: no layout
   * around it, a first read that failed, or a list that leaves this row out. A
   * list still loading is waited for, not raced.
   */
  const listed = useContext(ConversationRowsContext);
  const listedRow = listed?.rows?.find((row) => row.uuid === uuid) ?? null;
  const askByName = listed === null || (listed.rows === null ? listed.failed : listedRow === null);
  const [namedRow, setNamedRow] = useState<{ uuid: string; row: Conversation | null } | null>(null);

  useEffect(() => {
    if (!askByName) return;

    let cancelled = false;

    conversations
      // `include`: a thread with no message yet is left off the list (2026-09-28),
      // and this is the one screen that must still find it.
      .list(uuid)
      .then((response) => {
        if (cancelled) return;

        setNamedRow({ uuid, row: (response.data ?? []).find((row) => row.uuid === uuid) ?? null });
      })
      .catch(() => {
        // The heading falls back to a neutral word; the thread itself is already
        // readable and a refusal banner over a working chat helps nobody.
        if (!cancelled) setNamedRow({ uuid, row: null });
      });

    return () => {
      cancelled = true;
    };
  }, [uuid, askByName]);

  const thread = listedRow ?? (namedRow?.uuid === uuid ? namedRow.row : null);

  useEffect(() => {
    let cancelled = false;
    let unsubscribe: (() => void) | null = null;

    // ⚠️ THE FRAME STILL ONLY DECIDES WHETHER TO FETCH: a uuid already on screen
    // is the sender's own echo, merged from the POST; anything else is re-read
    // through the authenticated route, never taken from the payload.
    listen(`conversation.${uuid}`, "message.posted", (payload) => {
      if (holds(held.current, payload?.message_uuid)) return;

      catchUp();
    })
      .then((off) => {
        if (cancelled) {
          off();

          return;
        }

        unsubscribe = off;
      })
      // ⚠️ A socket that cannot be opened is not an error a person can act on,
      // and it changes nothing about what the page can do. Reported to the
      // console for the developer who forgot `reverb:start`, and no further.
      .catch(() => undefined);

    return () => {
      cancelled = true;
      unsubscribe?.();
    };
  }, [uuid, catchUp]);

  /*
   * Who else is here, and who is typing (`FR-058` · `FR-059`).
   *
   * ⚠️ THE OTHER SIDE IS «ANYONE WHO IS NOT ME», NOT A NAMED PERSON. A private
   * thread has two ends, but the teacher's end may be answered by an assistant —
   * so a presence check written against the counterpart's uuid would show
   * «غير متصل» while the person actually replying is right there.
   *
   * ⚠️ AND THE TYPING FLAG EXPIRES ON A TIMER, because a whisper has no «stopped»
   * event and no delivery guarantee. Somebody who types one letter and closes the
   * tab would otherwise be typing for ever on the other person's screen.
   */
  useEffect(() => {
    let cancelled = false;
    let release: (() => void) | null = null;

    join(`chat-presence.${uuid}`, {
      here: (members) => setPresent(members.filter((m) => m.uuid !== user?.uuid).length),
      joining: (member) => {
        if (member.uuid !== user?.uuid) setPresent((n) => n + 1);
      },
      leaving: (member) => {
        if (member.uuid !== user?.uuid) setPresent((n) => Math.max(0, n - 1));
      },
      typing: (member) => {
        if (member.uuid === user?.uuid) return;

        heard(member);
      },
    })
      .then((room) => {
        if (cancelled) {
          room.release();

          return;
        }

        release = room.release;
        whisper.current = room.whisper;
      })
      .catch(() => undefined);

    return () => {
      cancelled = true;
      whisper.current = null;
      release?.();
    };
  }, [uuid, user?.uuid, heard]);

  const send = () => {
    const body = draft.trim();
    const attachment = pending;

    // ⚠️ EITHER IS ENOUGH NOW. A voice note has no words, and refusing to send
    // one because the box is empty was the shape of the first `422` the server
    // answered about a file that had already finished uploading.
    if (body === "" && attachment === null) return;

    setSending(true);
    setProblem(null);
    setBodyError(undefined);

    /*
     * ⚠️ THE UPLOAD RUNS FIRST AND ITS FAILURE IS THE SEND'S FAILURE. Posting the
     * message first would put an empty bubble in the thread while the bytes were
     * still moving, and nothing could remove it if they never arrived.
     */
    const uploaded = attachment === null
      ? Promise.resolve(undefined)
      : conversations.upload(
          uuid,
          attachment.file,
          attachment.kind,
          attachment.kind === "voice" ? "voice-note" : "photo",
          attachment.kind === "voice" ? attachment.seconds : undefined,
        );

    uploaded
      .then((assetUuid) => conversations.send(uuid, body, assetUuid))
      .then((message) => {
        // Merged rather than appended: the same message arrives again through
        // the socket a moment later.
        setMessages((current) => mergeMessages(current, [message]));
        setDraft("");
        // Frees the blob URL the preview was holding.
        if (attachment !== null) URL.revokeObjectURL(attachment.preview);
        setPending(null);

        // ⚠️ THE SENDER IS NOT A RECIPIENT OF THEIR OWN MESSAGE, so no frame
        // reaches `user.{uuid}` here and the sidebar preview would stay on the
        // previous sentence until a reload. See the layout's own note.
        window.dispatchEvent(new CustomEvent("conversations:changed"));
      })
      .catch((error: unknown) => {
        const fields = fieldErrors(error);

        if (error instanceof AttachmentRefused) {
          // Our own sentence about the file, never the server's reason text.
          setProblem(error.message);
        } else if (fields.body) {
          setBodyError(fields.body);
        } else {
          setProblem(userMessage(error));
        }
      })
      .finally(() => setSending(false));
  };

  const loadOlder = useCallback(() => {
    const oldest = held.current[0];

    if (!oldest) return;

    conversations
      .messages(uuid, oldest.uuid)
      .then((response) => {
        const older = response.data ?? [];

        setOlderExhausted(older.length === 0);
        setMessages((current) => mergeMessages(older, current));
      })
      .catch((error: unknown) => setProblem(userMessage(error)));
  }, [uuid]);

  /*
   * ⚠️ THE BUTTON TRACKS LOCAL STATE, AND `banned` IS NOT READ BACK FROM THE
   * SERVER. There is no endpoint that answers «is this person banned» — the ban
   * is consulted inside `ConversationPolicy::post()` and nowhere else — so this
   * flag reflects what THIS reader has just done, which is what the label needs
   * to say next. Building a status endpoint for it would be a second answer to a
   * question the door already answers; a moderator who wants the history has the
   * append-only record.
   */
  const toggleBan = () => {
    const studentUuid = thread?.student_uuid;

    if (studentUuid === null || studentUuid === undefined) return;

    setModerating(true);
    setProblem(null);
    setNotice(null);

    const call = banned ? moderation.unban(studentUuid) : moderation.ban(studentUuid);

    call
      .then(() => {
        setBanned((was) => !was);
        setNotice(banned ? "رُفع الحظر، وعاد بإمكانه الكتابة." : "حُظرت الكتابة عن حسابه عندك.");
      })
      .catch((error: unknown) => setProblem(userMessage(error)))
      .finally(() => setModerating(false));
  };

  /*
   * ⚠️ STABLE, ALL FOUR OF THE LIST'S CALLBACKS. `MessageList` is memoised, and a
   * fresh closure per render redrew every bubble of the thread on every key typed
   * in the composer below it.
   */
  const report = useCallback((messageUuid: string) => {
    setProblem(null);

    rooms
      .report(messageUuid)
      .then((response) => setNotice(response.message))
      .catch((error: unknown) => setProblem(userMessage(error)));
  }, []);

  const hide = useCallback((messageUuid: string) => {
    conversations
      .hide(messageUuid)
      .then(() => setMessages((current) => current.filter((m) => m.uuid !== messageUuid)))
      .catch((error: unknown) => setProblem(userMessage(error)));
  }, []);

  if (state === "loading") return <RowsSkeleton count={5} />;
  if (state === "error") {
    return <ErrorState onRetry={() => refresh("initial")} description={problem ?? undefined} />;
  }

  return (
    /*
     * ⚠️ ONE SCROLL BOX, AND THE PAGE DOES NOT SCROLL BEHIND IT. This column is
     * exactly the pane's height (`h-full min-h-0`); the header, the alerts and the
     * composer keep their own height (`shrink-0`) and the message list takes what
     * is left and scrolls inside itself. The list used to sit in an
     * `overflow-y-auto` of this page while carrying one of its own, and a flex
     * child without `min-h-0` grew to its content — so an alert above it pushed
     * the composer down and a second scrollbar appeared beside the first.
     */
    <div className="flex h-full min-h-0 min-w-0 flex-1 flex-col">
      <div className="shrink-0">
        <ChatHeader
          title={thread?.counterparty_name ?? "المحادثة"}
          // ⚠️ «يكتب…» OUTRANKS «متصل الآن», because it implies it and says more.
          // Showing both stacks two lines of status under a two-word name.
          subtitle={typing !== null ? "يكتب…" : present > 0 ? "متصل الآن" : null}
          avatarUrl={thread?.counterparty_avatar_url ?? null}
          online={present > 0}
          canModerate={thread?.can_moderate ?? false}
          banned={banned}
          onBanToggle={toggleBan}
          busy={moderating}
        />
      </div>

      {problem !== null && (
        <div className="shrink-0 p-3">
          <Alert tone="danger" title="تعذّر إتمام الطلب">
            {problem}
          </Alert>
        </div>
      )}

      {notice !== null && (
        <div className="shrink-0 p-3">
          <Alert tone="info" title="تمّ">
            {notice}
          </Alert>
        </div>
      )}

      <MessageList
        size="fill"
        showAvatars
        messages={messages}
        currentUserUuid={user?.uuid ?? null}
        onLoadOlder={olderExhausted ? undefined : loadOlder}
        onRefreshLinks={catchUp}
        onReport={report}
        onHide={hide}
      />

      <div className="shrink-0">
      <Composer
        value={draft}
        onChange={(next) => {
          setDraft(next);
          announceTyping();
        }}
        onSend={send}
        disabled={sending}
        error={bodyError}
        pending={pending}
        onAttachmentChange={setPending}
      />
      </div>
    </div>
  );
}
