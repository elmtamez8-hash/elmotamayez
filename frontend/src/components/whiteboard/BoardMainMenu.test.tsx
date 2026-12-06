import { fireEvent, render, screen } from "@testing-library/react";
import { describe, expect, it, vi } from "vitest";

import { WB } from "@/lib/whiteboard/strings";

vi.mock("@excalidraw/excalidraw", () => {
  const box = (name: string) => {
    const Part = ({ children }: { children?: React.ReactNode }) => <div data-item={name}>{children}</div>;
    return Part;
  };
  const Item = ({ children, onSelect }: { children?: React.ReactNode; onSelect?: () => void }) => (
    <div data-item="Item" onClick={onSelect}>
      {children}
    </div>
  );
  const names = ["SaveAsImage", "SearchMenu", "Help", "ToggleTheme", "LoadScene", "ClearCanvas", "Socials", "Export", "ChangeCanvasBackground"];
  const MainMenu = Object.assign(box("MainMenu"), {
    Item,
    DefaultItems: Object.fromEntries(names.map((name) => [name, box(name)])),
  });
  return { MainMenu };
});

import { BoardMainMenu } from "./BoardMainMenu";

const order = (container: HTMLElement) => [...container.querySelectorAll("[data-item]")].map((node) => node.getAttribute("data-item"));

describe("BoardMainMenu", () => {
  it("puts the open-PDF item first and calls the handler", () => {
    const open = vi.fn();
    const { container } = render(<BoardMainMenu onOpenPdf={open} />);
    const first = container.querySelectorAll("[data-item]")[1];
    expect(first.textContent).toBe(WB.importing.menu);
    fireEvent.click(screen.getByText(WB.importing.menu));
    expect(open).toHaveBeenCalledTimes(1);
  });

  it("keeps the stock items in order and none of the destructive ones", () => {
    const { container } = render(<BoardMainMenu onOpenPdf={() => {}} />);
    const names = order(container);
    expect(names.filter((name) => name !== "MainMenu" && name !== "Item")).toEqual(["SaveAsImage", "SearchMenu", "Help", "ToggleTheme"]);
    for (const banned of ["LoadScene", "ClearCanvas", "Socials", "Export", "ChangeCanvasBackground"]) expect(names).not.toContain(banned);
  });

  it("hides the PDF item without a handler", () => {
    render(<BoardMainMenu />);
    expect(screen.queryByText(WB.importing.menu)).toBeNull();
  });
});
