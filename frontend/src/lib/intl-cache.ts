/**
 * One `Intl` formatter per (locale, options), built once and kept.
 *
 * `Date.prototype.toLocaleString("ar", { … })` and `new Intl.NumberFormat(…)`
 * build and throw away an ICU formatter on EVERY call — about 100–160 µs each,
 * paid once per row on every chat bubble, session card and price in a list.
 * `format()` on a kept formatter returns the same string for a fraction of that.
 *
 * ⚠️ THE ZONE IS PART OF THE KEY. A session time is drawn on the VIEWER's zone
 * (`useViewerTimeZone()`), which differs between readers and may change while
 * the page is open, so a formatter is never fixed to one zone — `timeZone` sits
 * in `options` and therefore in the key, like every other option.
 *
 * ⚠️ THE CALLER STILL PINS `numberingSystem: "latn"` (owner decision
 * 2026-10-29). This file decides nothing about digits; `no-unpinned-numerals`
 * checks every Arabic call to it for the pin.
 */

const dateFormats = new Map<string, Intl.DateTimeFormat>();
const numberFormats = new Map<string, Intl.NumberFormat>();

function keyOf(locale: string, options: object): string {
  return `${locale}|${JSON.stringify(options)}`;
}

export function dateTimeFormat(
  locale: string,
  options: Intl.DateTimeFormatOptions,
): Intl.DateTimeFormat {
  const key = keyOf(locale, options);
  let format = dateFormats.get(key);

  if (format === undefined) {
    format = new Intl.DateTimeFormat(locale, options);
    dateFormats.set(key, format);
  }

  return format;
}

export function numberFormat(locale: string, options: Intl.NumberFormatOptions): Intl.NumberFormat {
  const key = keyOf(locale, options);
  let format = numberFormats.get(key);

  if (format === undefined) {
    format = new Intl.NumberFormat(locale, options);
    numberFormats.set(key, format);
  }

  return format;
}

/**
 * `format()` of an instant, answering an unparseable one the way
 * `toLocaleString` always did («Invalid Date») — `Intl.DateTimeFormat#format`
 * THROWS on it, and a page that rendered a bad timestamp as text must not
 * become a page that crashes on it.
 */
export function formatInstant(format: Intl.DateTimeFormat, value: string | number | Date): string {
  const at = new Date(value);

  return Number.isNaN(at.getTime()) ? "Invalid Date" : format.format(at);
}
