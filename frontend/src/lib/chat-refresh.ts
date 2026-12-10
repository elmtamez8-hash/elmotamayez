/**
 * One re-read at a time, and exactly one more for whatever arrived during it.
 *
 * Every open copy of a chat re-reads the newest page on each `message.posted`
 * frame. Without this, a burst of N frames inside one round-trip was N identical
 * GETs from every tab in the room. With it, a frame that lands while a read is out
 * marks the result stale, and one trailing read runs when the first settles —
 * settles, not succeeds: a failed read that never cleared the flag would leave the
 * chat deaf to every later frame.
 *
 * ⚠️ IT DECIDES WHEN TO FETCH, NEVER WHAT TO SHOW. The frame is still two
 * identifiers and the read still goes through the authenticated route
 * (community.md «The broadcast payload is two identifiers»), so a withdrawn
 * permission is refused at the next read exactly as before.
 */
export function coalesce(run: () => Promise<unknown>): () => void {
  let inFlight = false;
  let dirty = false;

  const go = (): void => {
    inFlight = true;
    dirty = false;

    run()
      .catch(() => undefined)
      .finally(() => {
        inFlight = false;

        if (dirty) go();
      });
  };

  return () => {
    if (inFlight) {
      dirty = true;

      return;
    }

    go();
  };
}

/**
 * Whether a frame names a message this screen already holds — which is the
 * sender's own echo: the POST answered with the message and it was merged then.
 */
export function holds(messages: ReadonlyArray<{ uuid: string }>, messageUuid: string | undefined): boolean {
  return messageUuid !== undefined && messages.some((message) => message.uuid === messageUuid);
}
