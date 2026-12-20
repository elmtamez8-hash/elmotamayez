"use client";

import { useCallback, useEffect, useRef, useState } from "react";

import { userMessage } from "@/lib/errors";
import { media, type MakeUp, type PlaybackGrant } from "@/lib/media";
import { addPlayed, type PlayedRange } from "@/lib/played-ranges";

/**
 * The identifying overlay — and the component that keeps playback alive.
 *
 * Those two jobs are deliberately the same component. FR-018 asks that hiding
 * the watermark stop playback, and every other way of writing that puts the
 * guard somewhere it can be disabled on its own: "check the overlay is visible,
 * then pause" is client logic, and deleting its line leaves the video playing.
 * Here the renewal request lives inside the overlay, so removing the overlay
 * stops the renewal, the grant expires, and the server refuses the next byte
 * range. Whether the loop stopped in good faith or by tampering, the answer is
 * the same one, and it is the server's.
 *
 * The MutationObserver below is a comfort, not a guard: it makes the stop
 * immediate instead of within the grant's lifetime. The guard is expiry.
 *
 * ponytail: a viewer who fakes the renewal call while hiding the overlay keeps
 * watching. True of every web protection short of DRM, and stated in the spec's
 * scope — the deterrent is that the overlay carries their own name.
 */

/** Corners only: the middle of the frame is where the explanation is (FR-020). */
const POSITIONS = [
  "top-3 start-3",
  "top-3 end-3",
  "bottom-14 end-3",
  "bottom-14 start-3",
] as const;

/**
 * Where it may go when the lesson has captions (FR-037).
 *
 * The browser renders captions in a band just above the controls — exactly the
 * `bottom-14` row — and a viewer who needs captions is precisely the one who
 * cannot work around a word being covered. So the rotation loses the bottom two
 * corners rather than the captions losing legibility.
 */
const POSITIONS_ABOVE_CAPTIONS = ["top-3 start-3", "top-3 end-3"] as const;

const ROTATE_SECONDS = 20;

export function Watermark({
  grant,
  videoRef,
  onStopped,
  onMakeUp,
}: {
  grant: PlaybackGrant;
  videoRef: React.RefObject<HTMLVideoElement | null>;
  onStopped: (message: string) => void;
  /** Must be stable (a state setter): it is a dependency of the renewal loop. */
  onMakeUp: (makeUp: MakeUp | null) => void;
}) {
  const hostRef = useRef<HTMLDivElement>(null);
  const playedRef = useRef<PlayedRange[]>([]);
  const [position, setPosition] = useState(0);

  const positions =
    grant.captions.length > 0 ? POSITIONS_ABOVE_CAPTIONS : POSITIONS;

  const stop = useCallback(
    (message: string) => {
      videoRef.current?.pause();
      onStopped(message);
    },
    [videoRef, onStopped],
  );

  // The renewal loop. Without it the grant simply runs out.
  useEffect(() => {
    const timer = window.setInterval(() => {
      void media
        .renew(grant.grant, videoRef.current?.currentTime ?? 0, playedRef.current)
        // Where to play from is the player's own business; what the server has
        // counted towards a missed session is the only news here (042).
        .then((renewed) => onMakeUp(renewed.make_up ?? null))
        .catch((err: unknown) => stop(userMessage(err)));
    }, grant.renew_after_seconds * 1000);

    return () => window.clearInterval(timer);
  }, [grant.grant, grant.renew_after_seconds, videoRef, stop, onMakeUp]);

  /*
    What was really played, collected as it plays — and sent early when the
    viewer stops, hides the tab or leaves, or the last minute is lost (042).
    These sends are extras: a failure is the loop's to report, not theirs.
  */
  useEffect(() => {
    const video = videoRef.current;
    if (video === null) return;

    let unsent = false;
    let position = 0;

    const collect = () => {
      // A reload of the source fires `timeupdate` at zero on an empty element.
      if (video.readyState === 0) return;

      playedRef.current = addPlayed(playedRef.current, video.played);
      position = video.currentTime;
      unsent = true;
    };

    const send = (keepalive: boolean) => {
      if (!unsent) return;
      unsent = false;

      media
        .renew(grant.grant, position, playedRef.current, keepalive)
        .then((renewed) => {
          if (!keepalive) onMakeUp(renewed.make_up ?? null);
        })
        .catch(() => {
          unsent = true;
        });
    };

    const onPause = () => {
      collect();
      send(false);
    };

    const onHidden = () => {
      if (document.visibilityState === "hidden") send(true);
    };

    video.addEventListener("timeupdate", collect);
    // `ended` needs no listener of its own: the element pauses first.
    video.addEventListener("pause", onPause);
    document.addEventListener("visibilitychange", onHidden);

    return () => {
      video.removeEventListener("timeupdate", collect);
      video.removeEventListener("pause", onPause);
      document.removeEventListener("visibilitychange", onHidden);
      send(true);
    };
  }, [grant.grant, videoRef, onMakeUp]);

  // FR-017 — a fixed corner is one a phone camera can be framed to exclude, and
  // one a sticky note covers.
  useEffect(() => {
    const timer = window.setInterval(() => {
      setPosition((current) => (current + 1) % positions.length);

      const host = hostRef.current;
      if (host !== null && isHidden(host)) stop(STOPPED_MESSAGE);
    }, ROTATE_SECONDS * 1000);

    return () => window.clearInterval(timer);
  }, [stop, positions.length]);

  // Removed from the DOM: react now rather than waiting for the grant to lapse.
  // Records queued by our own unmount are dropped by disconnect(), so this does
  // not fire on ordinary navigation.
  useEffect(() => {
    const host = hostRef.current;
    const parent = host?.parentElement;
    if (host == null || parent == null) return;

    const observer = new MutationObserver(() => {
      if (!parent.contains(host) || isHidden(host)) stop(STOPPED_MESSAGE);
    });

    observer.observe(parent, { childList: true, subtree: true });
    observer.observe(host, { attributes: true, attributeFilter: ["style", "class", "hidden"] });

    return () => observer.disconnect();
  }, [stop]);

  return (
    <div
      ref={hostRef}
      // Not focusable and not clickable: it sits over the video and must never
      // take a click meant for the controls (FR-020).
      aria-hidden="true"
      className={`pointer-events-none absolute ${positions[position % positions.length]} select-none rounded-lg bg-surface-raised/70 px-2 py-1 text-xs text-ink-muted transition-all duration-700`}
    >
      <span>{grant.watermark.name}</span>
      {grant.watermark.phone_masked !== null && (
        <span className="ms-2">{grant.watermark.phone_masked}</span>
      )}
    </div>
  );
}

const STOPPED_MESSAGE = "توقّف التشغيل لأن علامة الحماية لم تعد ظاهرة. حدّث الصفحة للمتابعة.";

/** Hidden by any of the three ways a stylesheet can hide something. */
function isHidden(element: HTMLElement): boolean {
  const style = window.getComputedStyle(element);

  return (
    style.display === "none" ||
    style.visibility === "hidden" ||
    Number(style.opacity) < 0.1 ||
    element.offsetParent === null
  );
}
