import { expect, it } from "vitest";

import { formatMoney } from "./labels";

it("draws a price with a malformed currency code instead of throwing", () => {
  expect(formatMoney(50, "1$%")).toBe("50 1$%");
  expect(formatMoney(50, "QAR")).toContain("50");
});
