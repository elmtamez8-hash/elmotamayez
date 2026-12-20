import { fireEvent, render, screen, waitFor } from "@testing-library/react";
import { beforeEach, expect, it, vi } from "vitest";

import type { MakeUp, PlaybackGrant } from "@/lib/media";
import { addPlayed } from "@/lib/played-ranges";

/*
| Spec 042 — the player reports what it really rendered, and the page says where
| a student who missed the session stands.
*/

const renew = vi.hoisted(() => vi.fn());

vi.mock("@/lib/media", () => ({ media: { renew } }));

const open: MakeUp = {
  state: "open",
  deadline_at: "2026-12-27T18:00:00Z",
  watched_seconds: 130,
  required_seconds: 900,
};

const grant: PlaybackGrant = {
  grant: "g1",
  expires_at: "2026-12-20T12:00:00Z",
  manifest_url: "/api/v1/playback/g1/stream",
  format: "progressive",
  watermark: { name: "طالب", phone_masked: null },
  renew_after_seconds: 60,
  reload_after_seconds: null,
  duration_seconds: 3600,
  resume_at_seconds: 0,
  renditions: [],
  captions: [],
  make_up: open,
};

const ranges = (...pairs: Array<[number, number]>): TimeRanges => ({
  length: pairs.length,
  start: (i) => pairs[i]![0],
  end: (i) => pairs[i]![1],
});

beforeEach(() => renew.mockReset());

it("keeps what was played across a reload that empties the element", () => {
  const before = addPlayed([], ranges([0, 30], [100, 120]));

  expect(addPlayed(before, ranges([25, 40]))).toEqual([[0, 40], [100, 120]]);
  expect(before).toEqual([[0, 30], [100, 120]]);
});

it("shows the condition, then sends what was played on pause and confirms", async () => {
  const { VideoPlayer } = await import("./VideoPlayer");
  renew.mockResolvedValue({ make_up: { ...open, state: "counted", deadline_at: null } });

  const { container, unmount } = render(<VideoPlayer grant={grant} />);

  expect(screen.getByText(/شاهد 15 دقيقة/)).toBeTruthy();
  expect(screen.getByText(/شاهدت حتى الآن دقيقتين/)).toBeTruthy();

  const video = container.querySelector("video")!;
  Object.defineProperty(video, "readyState", { value: 4 });
  Object.defineProperty(video, "played", { value: ranges([0, 42]) });

  fireEvent.timeUpdate(video);
  fireEvent.pause(video);

  expect(renew).toHaveBeenCalledWith("g1", 0, [[0, 42]], false);
  await waitFor(() => expect(screen.getByText("تم احتساب حضورك")).toBeTruthy());

  // Nothing new since the last send, so leaving sends nothing; more ⇒ a last one.
  fireEvent.timeUpdate(video);
  unmount();
  expect(renew).toHaveBeenLastCalledWith("g1", 0, [[0, 42]], true);
});

it("says nothing to a student with nothing to make up", async () => {
  const { VideoPlayer } = await import("./VideoPlayer");
  render(<VideoPlayer grant={{ ...grant, make_up: null }} />);

  expect(screen.queryByText(/تعويضها/)).toBeNull();
});

it("goes on playing when the source is reloaded, and stays paused if it was", async () => {
  vi.useFakeTimers();
  const play = vi.spyOn(HTMLMediaElement.prototype, "play").mockResolvedValue(undefined);

  try {
    const { VideoPlayerCore } = await import("./VideoPlayer");
    const { container } = render(<VideoPlayerCore source={{ ...grant, reload_after_seconds: 10 }} />);
    const video = container.querySelector("video")!;

    vi.advanceTimersByTime(10_000);
    fireEvent.loadedMetadata(video);
    expect(play).not.toHaveBeenCalled();

    Object.defineProperty(video, "paused", { value: false });
    vi.advanceTimersByTime(10_000);
    fireEvent.loadedMetadata(video);
    expect(play).toHaveBeenCalledTimes(1);
  } finally {
    play.mockRestore();
    vi.useRealTimers();
  }
});
