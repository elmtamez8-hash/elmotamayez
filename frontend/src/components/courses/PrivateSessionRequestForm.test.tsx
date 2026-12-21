import { within, fireEvent, render, screen, waitFor } from "@testing-library/react";
import { beforeEach, describe, expect, it, vi } from "vitest";

import { PrivateSessionRequestForm } from "./PrivateSessionRequestForm";
import { startsWithin } from "@/lib/availability";
import { ApiError } from "@/lib/api";
import type { AvailabilityItem } from "@/lib/public-api";

/*
| Spec 023 · T050 — the form, and the two things only a component test can see.
|
| ⚠️ THE PAYLOAD CARRIES ONE FIELD. FR-016أ says the teacher declares the length
| and the student READS it; a `duration_minutes` in the body would let the browser
| decide what a credit buys, what the teacher is paid for and how much of their
| calendar goes. The backend does not know this form exists and would happily
| ignore an extra key — so nothing on that side can fail when one appears.
|
| ⚠️ AND THE UNENROLLED READER IS NOT SHOWN A BUTTON (FR-015أ). A control that is
| pressed and then refused teaches the reader the product is broken; the sentence
| they need is the same either way and is worth more before the press.
*/

const request = vi.fn();
const nextForCourse = vi.fn();

vi.mock("@/lib/private-sessions", () => ({
  privateSessions: {
    request: (...args: unknown[]) => request(...args),
  },
}));

vi.mock("@/lib/class-sessions", () => ({
  classSessions: {
    nextForCourse: (...args: unknown[]) => nextForCourse(...args),
  },
}));

/*
  ⚠️ `importActual` FOR `ApiError`, WHICH IS A CLASS THIS FILE'S SUBJECT DOES
  `instanceof` AGAINST. A hand-written stand-in makes every `err instanceof
  ApiError` false, and the component's refusal branch silently falls through to
  «enrolled» — a green suite over a student who was never asked to subscribe.

  `auth.me` is mocked because spec 033's teacher branch reads it. Its default is
  an empty `workspaces`, i.e. a STUDENT, so every existing case keeps measuring
  what it was written to measure.
*/
const me = vi.fn(async () => ({ workspaces: [] as { uuid: string; name: string }[] }));

vi.mock("@/lib/api", async (importOriginal) => ({
  ...(await importOriginal<typeof import("@/lib/api")>()),
  auth: { me: () => me() },
}));

const WINDOWS: AvailabilityItem[] = [
  { day_of_week: 2, start_time: "14:00", end_time: "18:00" },
];

function enrolled() {
  localStorage.setItem("auth_token", "t");
  nextForCourse.mockResolvedValue({ data: null });
}

beforeEach(() => {
  localStorage.clear();
  request.mockReset();
  nextForCourse.mockReset();
});

describe("startsWithin", () => {
  it("builds every slot in UTC, because that is what the window is stored in", () => {
    const slots = startsWithin(WINDOWS, 45, new Date("2026-09-06T09:00:00Z"), 1);

    /*
     | ⚠️ THE DISCRIMINATING ASSERTION, AND IT IS THE WHOLE REASON THIS CASE
     | EXISTS. `availability_slots` holds UTC and `RequestPrivateSession`
     | compares `starts_at->utc()->format('H:i:s')` against it — so a form built
     | with `setHours()` renders local 14:00 and submits 11:00Z on a UTC+3
     | machine, and the server refuses four of the five hours it just offered.
     |
     | Compared on `toISOString()`, never on `getHours()`: the local pair reads
     | both sides of the comparison in the same wrong timezone, so it agrees with
     | itself on every machine — including a broken build. Measured on a UTC+3
     | machine on 2026-09-02, where the old spelling produced `T11:00`.
     */
    expect(slots[0].toISOString()).toContain("T14:00");
    expect(slots[0].toISOString()).toContain("2026-09-08");
  });

  it("offers only slots whose WHOLE duration fits the window", () => {
    const slots = startsWithin(WINDOWS, 45, new Date("2026-09-06T09:00:00Z"), 1);
    const times = slots.map((s) => s.toISOString().slice(11, 16));

    // The grid IS the duration — back-to-back hours, the way a day is taught.
    // 14:00 + 4×45 = 17:00 is the last start; 17:45 would finish at 18:30.
    expect(times).toContain("17:00");
    expect(times).not.toContain("17:45");

    // FR-016ب is about the END, not the start — every offered slot ends by 18:00.
    for (const slot of slots) {
      const end = new Date(slot.getTime() + 45 * 60_000);
      expect(end.toISOString().slice(11, 16) <= "18:00").toBe(true);
    }
  });

  it("offers nothing in the past", () => {
    const noon = new Date("2026-09-08T16:00:00Z");

    // Tuesday the 8th, mid-window. Everything before now is gone; the window's
    // own opening hour is not «available» merely because it is declared.
    for (const slot of startsWithin(WINDOWS, 45, noon, 1)) {
      expect(slot.getTime()).toBeGreaterThan(noon.getTime());
    }
  });
});

describe("PrivateSessionRequestForm", () => {
  it("sends a signed-out reader to the same subscribe screen, not to a dead end", async () => {
    render(
      <PrivateSessionRequestForm
        courseUuid="c-1"
        availability={WINDOWS}
        minutes={45}
        leadMinutes={0}
        subscriptionAvailable
      />,
    );

    /*
     * ⚠️ THE SAME DESTINATION AS THE SIGNED-IN VISITOR, AND THAT IS THE POINT.
     * The course page is public and is opened from a search engine, so most
     * people who want to subscribe have no account — sending them to a bare
     * `/login` and then to their dashboard is the complication FR-005 exists to
     * remove. `/subscribe` sits inside the app shell, and the shell carries the
     * whole address through sign-in and back (`safeNext`).
     */
    const link = await screen.findByRole("link", { name: "اشترك بحصص خاصة" });

    expect(link.getAttribute("href")).toBe("/subscribe?course=c-1&mode=private");
    expect(screen.queryByRole("button", { name: "أرسل الطلب" })).toBeNull();
    // And it never asks the API a question about somebody who is not signed in.
    expect(nextForCourse).not.toHaveBeenCalled();
  });

  it("invites a signed-in reader who did not buy the course to SUBSCRIBE", async () => {
    localStorage.setItem("auth_token", "t");
    // A REAL `ApiError`: `errorCode` reads the BODY and `userMessage` narrows on
    // the class, so a plain object here would be a test that agrees with itself
    // and proves nothing about either.
    nextForCourse.mockRejectedValue(
      new ApiError("لا تملك تسجيلاً في هذا الكورس.", 403, {
        message: "لا تملك تسجيلاً في هذا الكورس.",
        code: "not_enrolled",
      }),
    );

    render(
      <PrivateSessionRequestForm
        courseUuid="c-1"
        availability={WINDOWS}
        minutes={45}
        leadMinutes={0}
        subscriptionAvailable
      />,
    );

    /*
     * ⚠️ AN INVITATION, NOT A CLOSED DOOR (027 · FR-003). «اشترك في هذا الكورس
     * أوّلاً» was a correct sentence with nowhere to go: the visitor looked for a
     * way to subscribe, found none on the page, and the credits screen sent them
     * back to the catalogue they had arrived from. That loop held the product's
     * whole revenue path.
     */
    const link = await screen.findByRole("link", { name: "اشترك بحصص خاصة" });

    expect(link.getAttribute("href")).toBe("/subscribe?course=c-1&mode=private");
    expect(screen.queryByRole("button", { name: "أرسل الطلب" })).toBeNull();
  });

  it("draws NO invitation when the teacher has nothing to sell", async () => {
    /*
     * ⚠️ A BUTTON HERE WOULD BE PRESSED AND THEN REFUSED with «هذه الباقة غير
     * متاحة» — the exact shape this branch was written to avoid, arriving through
     * the door meant to fix it. The server answers whether there is a priced
     * one-to-one plan, because plans are behind auth and this page is anonymous.
     */
    localStorage.setItem("auth_token", "t");
    nextForCourse.mockRejectedValue(
      new ApiError("لا تملك تسجيلاً في هذا الكورس.", 403, {
        message: "لا تملك تسجيلاً في هذا الكورس.",
        code: "not_enrolled",
      }),
    );

    render(
      <PrivateSessionRequestForm
        courseUuid="c-1"
        availability={WINDOWS}
        minutes={45}
        leadMinutes={0}
        subscriptionAvailable={false}
      />,
    );

    expect(await screen.findByText(/لم يفتح المدرّس اشتراكاً بحصص خاصة/)).toBeTruthy();
    expect(screen.queryByRole("link", { name: "اشترك بحصص خاصة" })).toBeNull();
  });

  it("names each date once, in the day strip, and the hours under it by clock alone", async () => {
    // Owner request 2026-10-11: every hour used to repeat its own weekday and date.
    enrolled();

    render(
      <PrivateSessionRequestForm
        courseUuid="c-1"
        availability={WINDOWS}
        minutes={45}
        leadMinutes={0}
        subscriptionAvailable
      />,
    );

    const days = within(await screen.findByRole("group", { name: "الأيام" })).getAllByRole("button");
    const hours = within(screen.getByRole("group", { name: "المواعيد" })).getAllByRole("button");

    expect(days.length).toBeGreaterThan(0);
    expect(days.filter((d) => d.getAttribute("aria-pressed") === "true")).toHaveLength(1);
    // The hour shows only a clock; its full date lives in the accessible name.
    for (const hour of hours) {
      expect(hour.textContent).not.toMatch(/يناير|فبراير|مارس|أبريل|مايو|يونيو|يوليو|أغسطس|سبتمبر|أكتوبر|نوفمبر|ديسمبر/);
      expect(hour.getAttribute("aria-label")).toMatch(/·/);
    }
  });

  it("sends the chosen instant and nothing else", async () => {
    enrolled();
    request.mockResolvedValue({});

    render(
      <PrivateSessionRequestForm
        courseUuid="c-1"
        availability={WINDOWS}
        minutes={45}
        leadMinutes={0}
        subscriptionAvailable
      />,
    );

    // ⚠️ `fireEvent`, AND NO FAKE CLOCK. `findBy*` polls on real timers, so a
    // suite that froze the clock to pin «now» would hang on every await here and
    // time out rather than fail — the shape `ConfirmButton`'s test wrote down
    // from the other direction. `startsWithin` takes its `from` as an argument
    // precisely so the pure half can be pinned without freezing anything.
    // The first HOUR of the open day — the strip above it holds the days.
    const slot = within(await screen.findByRole("group", { name: "المواعيد" })).getAllByRole("button")[0];
    fireEvent.click(slot);
    fireEvent.click(screen.getByRole("button", { name: "أرسل الطلب" }));

    await waitFor(() => expect(request).toHaveBeenCalledTimes(1));

    const [courseUuid, startsAt] = request.mock.calls[0];

    expect(courseUuid).toBe("c-1");
    expect(typeof startsAt).toBe("string");
    // TWO arguments, and the second is an instant. A third would be the duration.
    expect(request.mock.calls[0]).toHaveLength(2);
  });

  it("reads the declared duration and never asks the reader for one", async () => {
    enrolled();

    render(
      <PrivateSessionRequestForm
        courseUuid="c-1"
        availability={WINDOWS}
        minutes={90}
        leadMinutes={0}
        subscriptionAvailable
      />,
    );

    expect(await screen.findByText(/٩٠ دقيقة|90 دقيقة/)).toBeTruthy();
    // No control offers a length: it is the teacher's, and the student reads it.
    expect(screen.queryByLabelText(/مدة/)).toBeNull();
  });

  it("falls back to the platform default rather than hiding itself", async () => {
    enrolled();

    render(
      <PrivateSessionRequestForm
        courseUuid="c-1"
        availability={WINDOWS}
        minutes={null}
        leadMinutes={0}
        subscriptionAvailable
      />,
    );

    // NULL means «the platform default», never «no private sessions in this
    // course» — read the other way the section would be invisible on every course
    // whose teacher never opened the field.
    expect(await screen.findByText(/٦٠ دقيقة|60 دقيقة/)).toBeTruthy();
  });

  it("offers no slot inside the minimum notice the server enforces", async () => {
    enrolled();
    request.mockResolvedValue({});

    /*
     | ⚠️ THE LEAD IS WIRED TO THE PICKER, NOT MERELY RECEIVED. Eight days is
     | longer than the week in which the declared Tuesday always recurs, so with
     | the prop dropped on the floor the FIRST slot offered is inside the notice
     | — an hour `RequestPrivateSession` refuses as «too soon».
     */
    const lead = 8 * 24 * 60;
    const before = Date.now();

    render(
      <PrivateSessionRequestForm
        courseUuid="c-1"
        availability={WINDOWS}
        minutes={45}
        leadMinutes={lead}
        subscriptionAvailable
      />,
    );

    // The first HOUR of the open day — the strip above it holds the days.
    const slot = within(await screen.findByRole("group", { name: "المواعيد" })).getAllByRole("button")[0];
    fireEvent.click(slot);
    fireEvent.click(screen.getByRole("button", { name: "أرسل الطلب" }));

    await waitFor(() => expect(request).toHaveBeenCalledTimes(1));

    const startsAt = new Date(request.mock.calls[0][1] as string).getTime();

    expect(startsAt).toBeGreaterThanOrEqual(before + lead * 60_000);
  });

  it("puts the server's refusal on the screen as a sentence", async () => {
    enrolled();
    request.mockRejectedValue(
      new ApiError("هذا الوقت خارج مواعيد المدرّس المعلَنة.", 422, {
        message: "هذا الوقت خارج مواعيد المدرّس المعلَنة.",
      }),
    );

    render(
      <PrivateSessionRequestForm
        courseUuid="c-1"
        availability={WINDOWS}
        minutes={45}
        leadMinutes={0}
        subscriptionAvailable
      />,
    );

    // The first HOUR of the open day — the strip above it holds the days.
    const slot = within(await screen.findByRole("group", { name: "المواعيد" })).getAllByRole("button")[0];
    fireEvent.click(slot);
    fireEvent.click(screen.getByRole("button", { name: "أرسل الطلب" }));

    // Never a raw error and never a blank: the sentence names what to do next.
    expect(
      await screen.findByText("هذا الوقت خارج مواعيد المدرّس المعلَنة."),
    ).toBeTruthy();
  });

  it("links a short-balance refusal to buying credits for this course", async () => {
    enrolled();
    const sentence = "رصيدك في هذا الكورس لا يكفي لحجز حصة جديدة. تحتاج حصة واحدة على الأقل، وتُشترى من صفحة الأرصدة.";
    request.mockRejectedValue(new ApiError(sentence, 422, { message: sentence }));

    render(
      <PrivateSessionRequestForm
        courseUuid="c-1"
        availability={WINDOWS}
        minutes={45}
        leadMinutes={0}
        subscriptionAvailable
      />,
    );

    const slot = within(await screen.findByRole("group", { name: "المواعيد" })).getAllByRole("button")[0];
    fireEvent.click(slot);
    fireEvent.click(screen.getByRole("button", { name: "أرسل الطلب" }));

    const link = await screen.findByRole("link", { name: "اشترِ أرصدة لهذا الكورس" });

    expect(link.getAttribute("href")).toBe("/billing/purchase?course=c-1");
  });
});

/*
| ⛔ A TEACHER IS NEVER INVITED TO BUY THEIR OWN COURSE — reported 2026-09-08.
|
| ⚠️ AND THIS IS THE **SECOND** DOOR ON THE SAME PAGE. The group cards were fixed
| first (`MyCohortTeacher.test.tsx`); this private-sessions panel is a separate
| entrance to `/subscribe`, and it was still offering «اشترك بحصص خاصة» to the
| course's owner after that fix — found by opening the page, not by a test. One
| rule in two places is how the second place gets it wrong.
*/
function renderForm() {
  return render(
    <PrivateSessionRequestForm
      courseUuid="c-1"
      availability={WINDOWS}
      minutes={45}
      leadMinutes={0}
      subscriptionAvailable
    />,
  );
}

describe("a teacher-side account", () => {
  it("is not offered the private-session subscription", async () => {
    localStorage.setItem("auth_token", "t");
    me.mockResolvedValue({ workspaces: [{ uuid: "w1", name: "أكاديميّة" }] });
    // A teacher holds no enrolment anywhere, so the oracle truthfully answers
    // «not enrolled» — about the wrong question.
    nextForCourse.mockRejectedValue(
      new ApiError("لا تملك تسجيلاً في هذا الكورس.", 403, {
        message: "لا تملك تسجيلاً في هذا الكورس.",
        code: "not_enrolled",
      }),
    );

    renderForm();

    expect(await screen.findByText("الحصص الخاصة")).toBeTruthy();
    expect(screen.queryByRole("link", { name: "اشترك بحصص خاصة" })).toBeNull();
  });

  it("CONTROL — a student IS still offered it, or the case above is vacuous", async () => {
    localStorage.setItem("auth_token", "t");
    me.mockResolvedValue({ workspaces: [] });
    /*
      ⚠️ A REAL `ApiError` CARRYING `not_enrolled`, not a bare `Error`. The
      component fails OPEN on anything else — a network blip is not «you did not
      buy this course» — so a plain rejection lands in the ENROLLED branch and
      this control looks broken while the code is right.
    */
    nextForCourse.mockRejectedValue(
      new ApiError("لا تملك تسجيلاً في هذا الكورس.", 403, {
        message: "لا تملك تسجيلاً في هذا الكورس.",
        code: "not_enrolled",
      }),
    );

    renderForm();

    expect(await screen.findByRole("link", { name: "اشترك بحصص خاصة" })).toBeTruthy();
  });
});
