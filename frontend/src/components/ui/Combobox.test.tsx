import { fireEvent, render, screen } from "@testing-library/react";
import { useState } from "react";
import { describe, expect, it, vi } from "vitest";

import { Combobox } from "./Combobox";

// fireEvent, never userEvent — the repository rule (see MultiSelectField.test).
const OPTIONS = [
  { value: "a", label: "أسامة بن زيد" },
  { value: "b", label: "الفرقان" },
  { value: "c", label: "مسيعيد" },
];

function Harness({ onChange = vi.fn(), error }: { onChange?: (v: string | null) => void; error?: string }) {
  const [value, setValue] = useState<string | null>(null);
  return (
    <Combobox
      id="school"
      label="مدرستك"
      options={OPTIONS}
      value={value}
      error={error}
      onChange={(v) => {
        setValue(v);
        onChange(v);
      }}
      emptyAction={<button type="button">مدرستي مش في القايمة</button>}
    />
  );
}

describe("Combobox", () => {
  it("finds an option through Arabic normalisation and picks it", () => {
    const onChange = vi.fn();
    render(<Harness onChange={onChange} />);
    const box = screen.getByRole("combobox");

    fireEvent.focus(box);
    fireEvent.change(box, { target: { value: "اسامه" } });

    expect(screen.getAllByRole("option")).toHaveLength(1);
    fireEvent.click(screen.getByRole("option", { name: "أسامة بن زيد" }));

    expect(onChange).toHaveBeenCalledWith("a");
    expect(screen.queryByRole("listbox")).toBeNull();
    expect((box as HTMLInputElement).value).toBe("أسامة بن زيد");
  });

  it("picks with the keyboard", () => {
    const onChange = vi.fn();
    render(<Harness onChange={onChange} />);
    const box = screen.getByRole("combobox");

    fireEvent.focus(box);
    fireEvent.keyDown(box, { key: "ArrowDown" });
    fireEvent.keyDown(box, { key: "Enter" });

    expect(onChange).toHaveBeenCalledWith("b");
  });

  it("shows the empty text and keeps the empty action when nothing matches", () => {
    render(<Harness />);
    const box = screen.getByRole("combobox");

    fireEvent.focus(box);
    fireEvent.change(box, { target: { value: "الوكرة" } });

    expect(screen.queryAllByRole("option")).toHaveLength(0);
    expect(screen.getByText("لا نتائج")).toBeTruthy();
    expect(screen.getByRole("button", { name: "مدرستي مش في القايمة" })).toBeTruthy();
  });

  it("marks the text box invalid and describes it by the error", () => {
    render(<Harness error="اختر مدرستك أو اكتب اسمها." />);
    const box = screen.getByRole("combobox");

    expect(box.getAttribute("id")).toBe("school");
    expect(box.getAttribute("aria-invalid")).toBe("true");
    expect(box.getAttribute("aria-describedby")).toBe("school-error");
  });
});
