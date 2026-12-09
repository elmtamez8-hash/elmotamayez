"use client";

import { useEffect, useRef } from "react";

import { CELEBRATION_MS, opacity, spawn, step, type Celebration, type Particle } from "@/lib/whiteboard/effects";

/**
 * One celebration drawn over the board for a few seconds, then gone (US10).
 *
 * ⚠️ NO EXCALIDRAW API IS HANDED IN (FR-032, SC-010): a canvas of its own, above
 * the board, `pointer-events: none` so the pen keeps working through it. When it
 * ends it unmounts itself through `onDone`; nothing is left in the page or an export.
 */
export function Celebrate({ kind, onDone }: { kind: Celebration; onDone: () => void }) {
  const ref = useRef<HTMLCanvasElement>(null);
  const doneRef = useRef(onDone);
  doneRef.current = onDone;

  useEffect(() => {
    const finish = window.setTimeout(() => doneRef.current(), CELEBRATION_MS);

    const canvas = ref.current;
    // jsdom (and a browser refusing a context) has none: the timer still ends it.
    const ctx = canvas?.getContext("2d");
    if (!canvas || !ctx) return () => window.clearTimeout(finish);

    const ratio = window.devicePixelRatio || 1;
    const { width, height } = canvas.getBoundingClientRect();
    canvas.width = width * ratio;
    canvas.height = height * ratio;
    ctx.scale(ratio, ratio);

    let particles: Particle[] = spawn(kind, width, height);
    let last = performance.now();
    let frame = requestAnimationFrame(function draw(now) {
      particles = step(particles, Math.min(0.05, (now - last) / 1000));
      last = now;
      ctx.clearRect(0, 0, width, height);
      for (const p of particles) paint(ctx, p);
      if (particles.length > 0) frame = requestAnimationFrame(draw);
    });

    return () => {
      cancelAnimationFrame(frame);
      window.clearTimeout(finish);
    };
  }, [kind]);

  return <canvas ref={ref} aria-hidden className="pointer-events-none absolute inset-0 h-full w-full" style={{ zIndex: 6 }} data-celebration={kind} />;
}

/**
 * ⚠️ A COLOUR EMOJI IS RASTERISED AFRESH BY EVERY `fillText`, and at a new size and
 * angle the glyph cache never hits: 22 hearts cost ~600 ms a frame on a 4× slowed
 * CPU (measured 2026-12-08, «قلوب»/«تصفيق» at 2–3 fps). Each glyph is drawn ONCE
 * onto a small canvas and stamped with `drawImage` — ~60 fps.
 */
const GLYPH_PX = 128; // ≥ the largest glyph (46 px) on a 2× screen, so it is never scaled up
const GLYPH_FILL = 0.8; // the font's share of the sprite, so a glyph keeps its old on-screen size
const sprites = new Map<string, HTMLCanvasElement>();

function sprite(glyph: string): HTMLCanvasElement {
  let canvas = sprites.get(glyph);
  if (!canvas) {
    canvas = document.createElement("canvas");
    canvas.width = canvas.height = GLYPH_PX;
    const ctx = canvas.getContext("2d");
    if (ctx) {
      ctx.font = `${GLYPH_PX * GLYPH_FILL}px "Apple Color Emoji","Segoe UI Emoji","Noto Color Emoji",sans-serif`;
      ctx.textAlign = "center";
      ctx.textBaseline = "middle";
      ctx.fillText(glyph, GLYPH_PX / 2, GLYPH_PX / 2);
    }
    sprites.set(glyph, canvas);
  }
  return canvas;
}

function paint(ctx: CanvasRenderingContext2D, p: Particle) {
  ctx.save();
  ctx.globalAlpha = opacity(p);
  ctx.translate(p.x, p.y);
  ctx.rotate(p.rotation);
  ctx.fillStyle = p.colour;

  switch (p.shape) {
    case "confetti":
      ctx.fillRect(-p.size / 2, -p.size / 4, p.size, p.size / 2);
      break;
    case "star":
      ctx.beginPath();
      for (let i = 0; i < 10; i++) {
        const r = i % 2 === 0 ? p.size / 2 : p.size / 4.5;
        const a = (i / 10) * Math.PI * 2 - Math.PI / 2;
        ctx.lineTo(Math.cos(a) * r, Math.sin(a) * r);
      }
      ctx.closePath();
      ctx.fill();
      break;
    case "glyph": {
      const d = p.size / GLYPH_FILL;
      ctx.drawImage(sprite(p.glyph ?? ""), -d / 2, -d / 2, d, d);
      break;
    }
    case "bubble":
      // A thin coloured ring with a white glint — reads as a bubble on any board.
      ctx.strokeStyle = p.colour;
      ctx.lineWidth = 3;
      ctx.beginPath();
      ctx.arc(0, 0, p.size / 2, 0, Math.PI * 2);
      ctx.stroke();
      ctx.fillStyle = "rgba(255,255,255,0.85)";
      ctx.beginPath();
      ctx.arc(-p.size / 6, -p.size / 6, p.size / 10, 0, Math.PI * 2);
      ctx.fill();
      break;
  }
  ctx.restore();
}
