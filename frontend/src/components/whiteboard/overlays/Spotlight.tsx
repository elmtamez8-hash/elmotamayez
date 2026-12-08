"use client";

import { useEffect, useRef, useState } from "react";

import { resizeSpotlight, SPOTLIGHT } from "@/lib/whiteboard/presenter";
import { WB } from "@/lib/whiteboard/strings";

/**
 * The spotlight (US8): the whole board darkens except a circle around the
 * pointer, so the class looks where the teacher explains. `[` and `]` shrink and
 * grow the circle; Escape puts it away.
 *
 * `pointer-events: none` and a PASSIVE listener: the pen draws inside the
 * circle as usual. A display layer only — nothing reaches the page (FR-021).
 */
export function Spotlight({ onClose }: { onClose: () => void }) {
  const ref = useRef<HTMLDivElement>(null);
  const hole = useRef<HTMLDivElement>(null);
  const [radius, setRadius] = useState(SPOTLIGHT.initial);
  const at = useRef({ x: -1000, y: -1000 });

  // Position is written straight to the style: a re-render per pointer move would
  // be the one thing here that could slow the pen.
  // ⚠️ A TRANSFORM, NEVER A NEW BACKGROUND: a `radial-gradient` rewritten per move
  // repainted a board-sized layer each time. The dark is the hole's own shadow, so
  // moving it is a compositor move, with no repaint.
  const paint = (r: number) => {
    const node = hole.current;
    if (!node) return;
    const { x, y } = at.current;
    node.style.width = node.style.height = `${r * 2}px`;
    node.style.transform = `translate3d(${x - r}px, ${y - r}px, 0)`;
  };

  useEffect(() => {
    // The layer's place, measured once (and on resize), not on every move.
    let box = ref.current?.getBoundingClientRect();
    const onResize = () => {
      box = ref.current?.getBoundingClientRect();
    };
    const onMove = (event: PointerEvent) => {
      if (!box) return;
      at.current = { x: event.clientX - box.left, y: event.clientY - box.top };
      paint(radius);
    };
    const onKey = (event: KeyboardEvent) => {
      if (event.target instanceof Element && event.target.closest("textarea, input, select, [contenteditable]")) return;
      if (event.key === "Escape") onClose();
      // `code`, not `key`: on an Arabic keyboard these two keys type «د» and «ج».
      if (event.code === "BracketRight") setRadius((r) => resizeSpotlight(r, true));
      if (event.code === "BracketLeft") setRadius((r) => resizeSpotlight(r, false));
    };
    paint(radius);
    window.addEventListener("pointermove", onMove, { passive: true });
    window.addEventListener("keydown", onKey);
    window.addEventListener("resize", onResize);
    return () => {
      window.removeEventListener("resize", onResize);
      window.removeEventListener("pointermove", onMove);
      window.removeEventListener("keydown", onKey);
    };
  }, [radius, onClose]);

  return (
    <div
      ref={ref}
      role="presentation"
      aria-label={WB.presenter.spotlightOn}
      className="pointer-events-none absolute inset-0 overflow-hidden"
      style={{ zIndex: 5 }}
      data-effect="spotlight"
      data-radius={radius}
    >
      <div
        ref={hole}
        className="absolute left-0 top-0 rounded-full will-change-transform"
        style={{ boxShadow: "0 0 0 200vmax rgba(0,0,0,0.82)" }}
      />
    </div>
  );
}
