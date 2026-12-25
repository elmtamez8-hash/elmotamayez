import { act, render, screen } from "@testing-library/react";
import { expect, it, vi } from "vitest";

import GradingSchemesPage from "./page";

/*
| Each teacher weighs their own students; the academy's weights are for whoever
| set none. The screen must say which of the two the reader is about to save.
*/

let mockUser: { acts_for_whole_academy: boolean };

vi.mock("@/lib/auth-context", () => ({ useAuth: () => ({ user: mockUser }) }));
vi.mock("@/lib/api", () => ({
  api: {
    get: () =>
      Promise.resolve({
        data: [
          { uuid: "1", teacher_name: null, period_start: "2026-08-01", period_end: "2026-08-31", weights: {} },
          { uuid: "2", teacher_name: "أحمد", period_start: "2026-08-01", period_end: "2026-08-31", weights: {} },
        ],
      }),
    post: vi.fn(),
  },
}));

it.each([
  [true, /كل مدرس في الأكاديمية لم يحدد أوزانه/],
  [false, /طلابك معك أنت فقط/],
])("says whose grades the weights touch (academy: %s)", async (whole, sentence) => {
  mockUser = { acts_for_whole_academy: whole };
  await act(async () => void render(<GradingSchemesPage />));

  expect(screen.getByText(sentence)).toBeTruthy();
  expect(screen.getByText(/أوزان الأكاديمية/)).toBeTruthy();
  expect(screen.getByText(/· أحمد/)).toBeTruthy();
});
