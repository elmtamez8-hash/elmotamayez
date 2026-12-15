import { act, fireEvent, render, screen } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";

import TakeExamPage from "./page";

/*
| The countdown ticks once a second for the whole sitting, and the paper under
| it must not be drawn again with every tick (a 60-minute exam was 3600 renders
| of every question and option, on a student's phone). The clock at zero still
| hands the paper in, once (owner decision 2026-10-29).
*/

const post = vi.fn();
const push = vi.fn();
let questionRenders = 0;

vi.mock("@/lib/api", () => ({
  api: { post: (...args: unknown[]) => post(...args), put: vi.fn(() => Promise.resolve({})) },
  ApiError: class extends Error {},
}));

vi.mock("next/navigation", () => ({
  useRouter: () => ({ push }),
}));

// Every question sits in one Card, so a Card render is a question render.
vi.mock("@/components/ui/Card", () => ({
  Card: ({ children }: { children: React.ReactNode }) => {
    questionRenders += 1;
    return <section>{children}</section>;
  },
}));

function attempt(secondsLeft: number) {
  return {
    attempt: { uuid: "a-1", status: "in_progress", seconds_left: secondsLeft },
    questions: [
      { id: 10, type: "mcq", content: "كم يساوي ٢+٢؟", points: 1, options: [{ id: 100, content: "٤" }] },
      { id: 11, type: "mcq", content: "كم يساوي ٣+٣؟", points: 1, options: [{ id: 101, content: "٦" }] },
    ],
  };
}

async function startWith(secondsLeft: number) {
  post.mockImplementation((path: string) =>
    path.endsWith("/submit") ? Promise.resolve({ uuid: "a-1" }) : Promise.resolve(attempt(secondsLeft)),
  );
  await act(async () => {
    render(<TakeExamPage params={Promise.resolve({ uuid: "e-1" })} />);
  });
  await act(async () => {
    fireEvent.click(await screen.findByRole("button", { name: "ابدأ الاختبار" }));
  });
  await screen.findByRole("timer");
}

beforeEach(() => {
  vi.clearAllMocks();
  questionRenders = 0;
  vi.useFakeTimers({ toFake: ["setInterval", "clearInterval", "Date"] });
});

afterEach(() => {
  vi.useRealTimers();
});

describe("the exam countdown", () => {
  it("ticks without drawing the questions again", async () => {
    await startWith(600);
    const before = questionRenders;

    // One act per second, so every tick commits on its own as it does in a browser.
    for (let second = 0; second < 10; second++) {
      await act(async () => {
        vi.advanceTimersByTime(1_000);
      });
    }

    expect(screen.getByRole("timer").textContent).toContain("09:50");
    expect(questionRenders - before).toBe(0);
  });

  it("hands the paper in once when the clock reaches zero", async () => {
    await startWith(3);

    await act(async () => {
      vi.advanceTimersByTime(6_000);
    });

    const submits = post.mock.calls.filter(([path]) => String(path).endsWith("/submit"));
    expect(submits).toHaveLength(1);
    expect(push).toHaveBeenCalledWith("/exams/a-1/result");
  });
});
