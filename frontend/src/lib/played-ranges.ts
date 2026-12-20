export type PlayedRange = [number, number];

/**
 * Adds what the element has rendered to what was already collected.
 *
 * `video.played` is emptied every time the source is reloaded, which this player
 * does on a timer — so the set is kept outside the element (spec 042).
 */
export function addPlayed(collected: PlayedRange[], played: TimeRanges): PlayedRange[] {
  const all: PlayedRange[] = [...collected];

  for (let i = 0; i < played.length; i += 1) all.push([played.start(i), played.end(i)]);

  all.sort((a, b) => a[0] - b[0]);

  const merged: PlayedRange[] = [];

  for (const [start, end] of all) {
    const last = merged.at(-1);

    if (last !== undefined && start <= last[1]) last[1] = Math.max(last[1], end);
    else merged.push([start, end]);
  }

  return merged;
}
