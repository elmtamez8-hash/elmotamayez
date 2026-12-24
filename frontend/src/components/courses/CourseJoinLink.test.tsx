import { fireEvent, render, screen } from "@testing-library/react";
import { beforeEach, expect, it, vi } from "vitest";

import { CourseJoinLink } from "./CourseJoinLink";

const get = vi.fn();
const post = vi.fn();
const del = vi.fn();

vi.mock("@/lib/api", async (importOriginal) => ({
  ...(await importOriginal<typeof import("@/lib/api")>()),
  api: {
    get: (path: string) => get(path),
    post: (path: string) => post(path),
    delete: (path: string) => del(path),
  },
}));

const answer = (token: string | null) => Promise.resolve({ data: { token } });

beforeEach(() => {
  vi.clearAllMocks();
});

it("creates a link when there is none, and shows it in full", async () => {
  get.mockReturnValue(answer(null));
  post.mockReturnValue(answer("tok-1"));
  render(<CourseJoinLink courseUuid="c-1" />);

  fireEvent.click(await screen.findByRole("button", { name: "أنشئ رابط الدعوة" }));

  expect(await screen.findByText(`${window.location.origin}/join/tok-1`)).toBeTruthy();
  expect(post).toHaveBeenCalledWith("/courses/c-1/join-link");
});

it("asks twice before it kills a link that is already out", async () => {
  get.mockReturnValue(answer("old"));
  post.mockReturnValue(answer("new"));
  render(<CourseJoinLink courseUuid="c-1" />);

  fireEvent.click(await screen.findByRole("button", { name: "غيّر الرابط" }));
  expect(post).not.toHaveBeenCalled();

  fireEvent.click(screen.getByRole("button", { name: "نعم، غيّره وأوقف القديم" }));
  expect(await screen.findByText(/\/join\/new$/)).toBeTruthy();
});

it("goes back to «create» once the link is switched off", async () => {
  get.mockReturnValue(answer("old"));
  del.mockReturnValue(answer(null));
  render(<CourseJoinLink courseUuid="c-1" />);

  fireEvent.click(await screen.findByRole("button", { name: "أوقف الرابط" }));
  fireEvent.click(screen.getByRole("button", { name: "نعم، أوقف الرابط" }));

  expect(await screen.findByRole("button", { name: "أنشئ رابط الدعوة" })).toBeTruthy();
});
