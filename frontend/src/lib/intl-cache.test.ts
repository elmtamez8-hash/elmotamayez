import { describe, expect, it } from "vitest";
import { dateTimeFormat, formatInstant, numberFormat } from "./intl-cache";
import { formatDate, formatDateTime, formatMoney, formatTime } from "./labels";
import {
  formatCohortSlot,
  formatSessionClock,
  formatSessionDay,
  formatSessionTime,
  sessionDayKey,
} from "./session-format";

/*
| A KEPT FORMATTER MUST SAY EXACTLY WHAT A FRESH `toLocale*String` SAID.
|
| The helpers used to build a new ICU formatter per call (~100–160 µs each, once
| per row of every list). They now reuse one per (locale, options) — and the
| options include the VIEWER's zone, so two readers on two clocks never share
| one. Each case below is checked against the call the helper used to make.
*/

const INSTANTS = [
  "2026-10-28T22:30:00Z", // the night before Egypt leaves DST
  "2026-10-29T22:30:00Z", // the night after
  "2026-01-01T00:05:00Z",
  "2026-11-03T15:00:00Z",
];

const ZONES = ["Africa/Cairo", "Asia/Qatar", "Europe/London", "America/New_York"];

describe("cached Intl formatters", () => {
  it("returns the same formatter for the same key and a different one per zone", () => {
    const cairo = dateTimeFormat("ar", { hour: "2-digit", timeZone: "Africa/Cairo", numberingSystem: "latn" });

    expect(dateTimeFormat("ar", { hour: "2-digit", timeZone: "Africa/Cairo", numberingSystem: "latn" })).toBe(cairo);
    expect(dateTimeFormat("ar", { hour: "2-digit", timeZone: "Asia/Qatar", numberingSystem: "latn" })).not.toBe(cairo);
    expect(numberFormat("ar", { style: "currency", currency: "EGP", numberingSystem: "latn" })).toBe(
      numberFormat("ar", { style: "currency", currency: "EGP", numberingSystem: "latn" }),
    );
    expect(numberFormat("ar", { style: "currency", currency: "QAR", numberingSystem: "latn" })).not.toBe(
      numberFormat("ar", { style: "currency", currency: "EGP", numberingSystem: "latn" }),
    );
  });

  it("draws session times on whichever zone each call names", () => {
    for (const iso of INSTANTS) {
      for (const timeZone of ZONES) {
        expect(formatSessionTime(iso, timeZone)).toBe(
          new Date(iso).toLocaleString("ar", {
            weekday: "long",
            day: "numeric",
            month: "long",
            hour: "2-digit",
            minute: "2-digit",
            timeZone,
            numberingSystem: "latn",
          }),
        );
        expect(formatSessionClock(iso, timeZone)).toBe(
          new Date(iso).toLocaleTimeString("ar", { hour: "2-digit", minute: "2-digit", timeZone, numberingSystem: "latn" }),
        );
        expect(sessionDayKey(iso, timeZone)).toBe(new Date(iso).toLocaleDateString("en-CA", { timeZone }));
        expect(formatCohortSlot(iso, timeZone)).toBe(
          `${new Date(iso).toLocaleDateString("ar", { weekday: "long", timeZone })} ${formatSessionClock(iso, timeZone)}`,
        );
        expect(formatSessionDay(iso, timeZone, new Date("2025-01-01T00:00:00Z"))).toBe(
          new Date(iso).toLocaleDateString("ar", {
            weekday: "long",
            day: "numeric",
            month: "long",
            timeZone,
            numberingSystem: "latn",
          }),
        );
        expect(formatDateTime(iso, timeZone)).toBe(
          new Date(iso).toLocaleString("ar", {
            year: "numeric",
            month: "long",
            day: "numeric",
            hour: "2-digit",
            minute: "2-digit",
            numberingSystem: "latn",
            timeZone,
          }),
        );
      }
    }
  });

  it("keeps the machine-zone helpers and money exactly as they were, in Latin digits", () => {
    for (const iso of INSTANTS) {
      expect(formatDate(iso)).toBe(
        new Date(iso).toLocaleDateString("ar", { year: "numeric", month: "long", day: "numeric", numberingSystem: "latn" }),
      );
      expect(formatTime(iso)).toBe(
        new Date(iso).toLocaleTimeString("ar", { hour: "2-digit", minute: "2-digit", numberingSystem: "latn" }),
      );
      expect(formatDateTime(iso)).toBe(
        new Date(iso).toLocaleString("ar", {
          year: "numeric",
          month: "long",
          day: "numeric",
          hour: "2-digit",
          minute: "2-digit",
          numberingSystem: "latn",
        }),
      );
    }

    expect(formatMoney(1250.5, "EGP")).toMatch(/1,?250/);
    expect(formatMoney(1250.5, "EGP")).not.toMatch(/[٠-٩]/);
  });

  it("answers an unparseable timestamp the way toLocaleString did, rather than throwing", () => {
    expect(formatInstant(dateTimeFormat("ar", { numberingSystem: "latn" }), "not a date")).toBe("Invalid Date");
    expect(formatDate("not a date")).toBe("Invalid Date");
    expect(sessionDayKey("not a date", "Africa/Cairo")).toBe("Invalid Date");
  });
});
