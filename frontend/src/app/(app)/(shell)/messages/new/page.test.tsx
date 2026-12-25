import { render, screen } from "@testing-library/react";
import { beforeEach, expect, it, vi } from "vitest";

const recipient = vi.fn();

vi.mock("next/navigation", () => ({
  useRouter: () => ({ replace: vi.fn() }),
  useSearchParams: () => new URLSearchParams({ workspace: "w-1", student: "s-1", course: "c-1", name: "اسم مزوّر" }),
}));
vi.mock("@/lib/conversations", () => ({ conversations: { recipient: (...args: unknown[]) => recipient(...args) } }));

import ComposePage from "./page";

beforeEach(() => recipient.mockReset());

it("names the person the server says, never the one in the address", async () => {
  recipient.mockResolvedValue({ data: { name: "مريم" } });
  render(<ComposePage />);

  expect(await screen.findByRole("heading", { name: "رسالة إلى مريم" })).toBeTruthy();
  expect(recipient).toHaveBeenCalledWith("w-1", "s-1", { course: "c-1" });
  expect(screen.queryByText(/اسم مزوّر/)).toBeNull();
});

it("names nobody when the server gives no name", async () => {
  recipient.mockResolvedValue({ data: { name: null } });
  render(<ComposePage />);

  expect(await screen.findByRole("heading", { name: "رسالة جديدة" })).toBeTruthy();
});
