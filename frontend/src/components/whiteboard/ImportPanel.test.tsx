import { fireEvent, render, screen } from "@testing-library/react";
import { describe, expect, it, vi } from "vitest";

import { WB } from "@/lib/whiteboard/strings";

import { ImportPanel, ImportStatus } from "./ImportPanel";

describe("ImportPanel", () => {
  it("asks the board to open the file chooser, and has no English file input (US4-3)", () => {
    const onChoose = vi.fn();
    const { container } = render(<ImportPanel view={{ phase: "idle" }} onChoose={onChoose} />);

    expect(container.querySelector('input[type="file"]')).toBeNull();
    fireEvent.click(screen.getByRole("button", { name: WB.importing.choose }));
    expect(onChoose).toHaveBeenCalledTimes(1);
  });

  it("shows no status of its own: the board's status strip owns it", () => {
    render(<ImportPanel view={{ phase: "failed", message: WB.errors.corrupt }} onChoose={vi.fn()} />);
    expect(screen.queryByRole("alert")).toBeNull();
    expect(screen.queryByRole("status")).toBeNull();
  });

  it("is disabled while an import runs, and free again once done", () => {
    const onChoose = vi.fn();
    const { rerender } = render(
      <ImportPanel view={{ phase: "converting", page: 3, total: 12 }} onChoose={onChoose} />,
    );
    const button = screen.getByRole("button", { name: WB.importing.choose }) as HTMLButtonElement;
    expect(button.disabled).toBe(true); // one import at a time

    rerender(<ImportPanel view={{ phase: "done", pages: 5 }} onChoose={onChoose} />);
    expect(button.disabled).toBe(false);
  });
});

describe("ImportStatus", () => {
  it("shows each stage of the import (US4-3)", () => {
    const { rerender } = render(<ImportStatus view={{ phase: "converting", page: 3, total: 12 }} />);
    expect(screen.getByRole("status").textContent).toBe(WB.importing.converting(3, 12));

    rerender(<ImportStatus view={{ phase: "done", pages: 5 }} />);
    expect(screen.getByRole("status").textContent).toBe(WB.importing.done(5));

    rerender(<ImportStatus view={{ phase: "done", pages: 100, capped: 100 }} />);
    expect(screen.getByRole("status").textContent).toContain(WB.importing.capped(100));
  });

  it("says why it failed, in Arabic (US4-4)", () => {
    render(<ImportStatus view={{ phase: "failed", message: WB.errors.corrupt }} />);
    expect(screen.getByRole("alert").textContent).toBe(WB.errors.corrupt);
  });
});
