import { render, screen, waitFor } from "@testing-library/react";
import { beforeEach, describe, expect, it, vi } from "vitest";

import { SignedInRedirect } from "./SignedInRedirect";

const replace = vi.fn();
let params = new URLSearchParams();
const logout = vi.fn(() => Promise.resolve());
let auth: { user: unknown; loading: boolean; logout: typeof logout } = { user: null, loading: false, logout };

vi.mock("next/navigation", () => ({
  useRouter: () => ({ replace }),
  useSearchParams: () => params,
}));

vi.mock("sonner", () => ({ toast: { info: vi.fn() } }));

const panelSignOut = vi.fn((code: string) => (code === "good" ? Promise.resolve() : Promise.reject(new Error("422"))));
vi.mock("@/lib/api", () => ({ auth: { panelSignOut: (code: string) => panelSignOut(code) } }));

vi.mock("@/lib/auth-context", () => ({
  useAuth: () => auth,
  homePathFor: () => "/dashboard",
}));

function draw() {
  return render(
    <SignedInRedirect>
      <p>النموذج</p>
    </SignedInRedirect>,
  );
}

beforeEach(() => {
  replace.mockClear();
  params = new URLSearchParams();
  logout.mockClear();
  auth = { user: null, loading: false, logout };
});

describe("SignedInRedirect", () => {
  it("shows the form to a guest and moves nobody", () => {
    draw();

    expect(screen.getByText("النموذج")).toBeTruthy();
    expect(replace).not.toHaveBeenCalled();
  });

  it("sends somebody who arrives signed in home, without drawing the form", () => {
    auth = { user: { uuid: "u-1" }, loading: false, logout };

    draw();

    expect(screen.queryByText("النموذج")).toBeNull();
    expect(replace).toHaveBeenCalledWith("/dashboard");
  });

  it("honours a safe next, and an invitation before it", () => {
    auth = { user: { uuid: "u-1" }, loading: false, logout };
    params = new URLSearchParams("next=/teachers/abc");

    draw();
    expect(replace).toHaveBeenLastCalledWith("/teachers/abc");

    replace.mockClear();
    params = new URLSearchParams("invitation=tok-1&next=/teachers/abc");

    draw();
    expect(replace).toHaveBeenLastCalledWith("/invitations/tok-1");
  });

  it("refuses an off-site next", () => {
    auth = { user: { uuid: "u-1" }, loading: false, logout };
    params = new URLSearchParams("next=https://evil.example.com/");

    draw();

    expect(replace).toHaveBeenCalledWith("/dashboard");
  });

  it("never moves a session created on the page itself", () => {
    const { rerender } = draw();

    // A guest signs in here: `user` appears after the first settled answer.
    auth = { user: { uuid: "u-1" }, loading: false, logout };
    rerender(
      <SignedInRedirect>
        <p>النموذج</p>
      </SignedInRedirect>,
    );

    expect(replace).not.toHaveBeenCalled();
  });

  it("signs the site out when the panel's one-time code is accepted, and sends nobody home", async () => {
    auth = { user: { uuid: "u-1" }, loading: false, logout };
    params = new URLSearchParams("ended=logout&signout=good");

    draw();

    expect(await screen.findByText("النموذج")).toBeTruthy();
    expect(panelSignOut).toHaveBeenCalledWith("good");
    expect(logout).toHaveBeenCalledTimes(1);
    expect(replace).not.toHaveBeenCalled();
  });

  it("signs nobody out on a code the server refuses — a shared link does nothing", async () => {
    auth = { user: { uuid: "u-1" }, loading: false, logout };
    params = new URLSearchParams("signout=1");

    draw();

    await waitFor(() => expect(replace).toHaveBeenCalledWith("/dashboard"));
    expect(logout).not.toHaveBeenCalled();
  });
});
