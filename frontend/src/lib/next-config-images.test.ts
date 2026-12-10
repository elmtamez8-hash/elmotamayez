import { describe, expect, it } from "vitest";

import nextConfig from "../../next.config";

/*
  `/_next/image` went out `public, max-age=60, must-revalidate` on production
  (measured 2026-12-10): Next's default `minimumCacheTTL` is 60 seconds and the
  upstream /public file says `max-age=0`, so every visitor's browser re-asked for
  each marketplace picture a minute later. The sources are fixed files under
  /public, so a day is safe — the same day nginx gives the files themselves.
*/
describe("next/image cache lifetime", () => {
  it("keeps an optimised picture for a day, not Next's 60 seconds", () => {
    expect(nextConfig.images?.minimumCacheTTL).toBe(86400);
  });

  /*
    The optimised copies live on a volume that survives every deploy, so the
    optimiser may only write what the code asks for: /marketplace pictures with
    no query string, at the one quality no caller overrides, under a fixed cap.
  */
  it("accepts only the /marketplace pictures, at quality 75, with no query string", () => {
    expect(nextConfig.images?.qualities).toEqual([75]);
    expect(nextConfig.images?.localPatterns).toEqual([{ pathname: "/marketplace/**", search: "" }]);
  });

  it("caps the persisted image cache instead of taking half the free disk", () => {
    expect(nextConfig.images?.maximumDiskCacheSize).toBe(200_000_000);
  });
});
