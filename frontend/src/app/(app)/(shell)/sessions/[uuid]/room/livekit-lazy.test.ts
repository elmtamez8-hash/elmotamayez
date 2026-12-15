import { readFileSync } from "node:fs";
import { join } from "node:path";
import { describe, expect, it } from "vitest";

/*
| The room page must not pull the broadcast SDK in with its first chunk.
|
| `BroadcastStage` is the only door to `livekit-client` and
| `@livekit/components-react` (its children `LivePoll` and `ParticipantsPanel`
| are reached through it), and it renders only once a ticket exists. A static
| import put the whole WebRTC SDK into the page chunk (190 kB page / 346 kB first
| load on 2026-12-10), parsed before the page could show its waiting or
| eligibility state — on a phone, competing with the ticket request itself.
|
| Comments are stripped first, so this explanation does not trip the guard.
*/
const PAGE = join(__dirname, "page.tsx");

function source(): string {
  return readFileSync(PAGE, "utf8")
    .replace(/\/\*[\s\S]*?\*\//g, "")
    .replace(/^\s*\/\/.*$/gm, "");
}

describe("the room page loads LiveKit lazily", () => {
  it("never imports BroadcastStage statically", () => {
    expect(source()).not.toMatch(/^\s*import\s[^;]*["']@\/components\/sessions\/BroadcastStage["']/m);
  });

  it("never imports a livekit package directly", () => {
    expect(source()).not.toMatch(/from\s+["'](livekit-client|@livekit\/[^"']+)["']/);
  });

  it("reaches the stage through a dynamic import with ssr off", () => {
    const text = source();
    expect(text).toMatch(/import\(\s*["']@\/components\/sessions\/BroadcastStage["']\s*\)/);
    expect(text).toMatch(/ssr:\s*false/);
  });
});
