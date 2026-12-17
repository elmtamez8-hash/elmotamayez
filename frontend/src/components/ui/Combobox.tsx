"use client";

import { useId, useMemo, useRef, useState } from "react";
import type { KeyboardEvent, ReactNode } from "react";
import { CONTROL, Field } from "@/components/ui/Field";
import { matchesSearch } from "@/lib/search-text";

export type ComboboxOption = { value: string; label: string; hint?: string };

/**
 * A single pick from a list long enough to need typing (spec 041 — the school
 * list). The kit's first searchable control: `SelectField` has no search, and
 * `MultiSelectField` is checkboxes, not a listbox.
 *
 * The text box is the control (`role="combobox"`), so `id` and `aria-invalid`
 * sit on it — the form's «jump to the first error» looks for exactly those.
 * Matching goes through `matchesSearch`, never `includes()`: «اسامه» must find
 * «أسامة».
 *
 * `emptyAction` is shown under the options (and alone when nothing matches) —
 * signup puts «مدرستي مش في القايمة» there.
 */
export function Combobox({
  id,
  label,
  error,
  hint,
  required,
  disabled,
  options,
  value,
  onChange,
  placeholder = "اكتب للبحث…",
  emptyText = "لا نتائج",
  emptyAction,
}: {
  id: string;
  label: string;
  error?: string;
  hint?: string;
  required?: boolean;
  disabled?: boolean;
  options: ComboboxOption[];
  value: string | null;
  onChange: (value: string | null) => void;
  placeholder?: string;
  emptyText?: string;
  /** Shown under the options; a function receives what was typed. */
  emptyAction?: ReactNode | ((query: string) => ReactNode);
}) {
  const listId = useId();
  const selected = options.find((o) => o.value === value) ?? null;
  const [query, setQuery] = useState("");
  const [open, setOpen] = useState(false);
  const [active, setActive] = useState(0);
  const blurTimer = useRef<ReturnType<typeof setTimeout> | null>(null);

  const shown = useMemo(
    () => options.filter((o) => matchesSearch(query, o.label, o.hint)),
    [options, query],
  );

  function pick(option: ComboboxOption) {
    onChange(option.value);
    setQuery("");
    setOpen(false);
  }

  function onKeyDown(e: KeyboardEvent<HTMLInputElement>) {
    if (e.key === "ArrowDown") {
      e.preventDefault();
      setOpen(true);
      setActive((i) => Math.min(i + 1, Math.max(shown.length - 1, 0)));
    } else if (e.key === "ArrowUp") {
      e.preventDefault();
      setActive((i) => Math.max(i - 1, 0));
    } else if (e.key === "Enter" && open && shown[active]) {
      e.preventDefault();
      pick(shown[active]);
    } else if (e.key === "Escape") {
      setOpen(false);
    }
  }

  const described = [hint ? `${id}-hint` : null, error ? `${id}-error` : null].filter(Boolean).join(" ");

  return (
    <Field id={id} label={label} error={error} hint={hint} required={required}>
      <div className="relative">
        <input
          id={id}
          name={id}
          type="text"
          role="combobox"
          autoComplete="off"
          aria-expanded={open}
          aria-controls={listId}
          aria-autocomplete="list"
          aria-activedescendant={open && shown[active] ? `${listId}-${active}` : undefined}
          aria-describedby={described || undefined}
          aria-invalid={error ? true : undefined}
          required={required && !selected}
          disabled={disabled}
          placeholder={selected ? selected.label : placeholder}
          value={open ? query : (selected?.label ?? "")}
          onChange={(e) => {
            setQuery(e.target.value);
            setActive(0);
            setOpen(true);
          }}
          onFocus={() => {
            setQuery("");
            setOpen(true);
          }}
          // ponytail: a short delay lets a click on an option land before the list closes.
          onBlur={() => {
            blurTimer.current = setTimeout(() => setOpen(false), 150);
          }}
          onKeyDown={onKeyDown}
          className={`${CONTROL} ${error ? "border-danger" : "border-line"}`}
        />

        {open && (
          <div
            className="absolute inset-x-0 top-full z-20 mt-1 max-h-64 overflow-auto rounded-xl border border-line bg-surface-raised shadow-lg"
            onMouseDown={() => blurTimer.current && clearTimeout(blurTimer.current)}
          >
            <ul id={listId} role="listbox" aria-label={label}>
              {shown.map((o, i) => (
                <li
                  key={o.value}
                  id={`${listId}-${i}`}
                  role="option"
                  aria-selected={o.value === value}
                  onMouseDown={(e) => e.preventDefault()}
                  onClick={() => pick(o)}
                  onMouseEnter={() => setActive(i)}
                  className={`cursor-pointer px-3 py-2 text-sm ${i === active ? "bg-primary-soft text-ink" : "text-ink"}`}
                >
                  {o.label}
                  {o.hint && <span className="ms-2 text-xs text-ink-muted">{o.hint}</span>}
                </li>
              ))}
            </ul>
            {shown.length === 0 && <p className="px-3 py-2 text-sm text-ink-muted">{emptyText}</p>}
            {emptyAction && (
              <div className="border-t border-line px-3 py-2">
                {typeof emptyAction === "function" ? emptyAction(query.trim()) : emptyAction}
              </div>
            )}
          </div>
        )}
      </div>
    </Field>
  );
}
