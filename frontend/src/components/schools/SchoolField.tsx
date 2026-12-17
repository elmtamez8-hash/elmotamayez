"use client";

import { useMemo } from "react";
import { Combobox } from "@/components/ui/Combobox";
import { SelectField, TextField } from "@/components/ui/Field";
import type { SchoolYearTrackOption, SignupSchool } from "@/lib/public-api";

/** What the field holds: a picked school OR a typed name, plus the track. */
export type SchoolValue = {
  school_uuid: string;
  school_name: string;
  school_year_track_slug: string;
  /** True while the student types a name instead of picking from the list. */
  typing: boolean;
};

export const EMPTY_SCHOOL: SchoolValue = {
  school_uuid: "",
  school_name: "",
  school_year_track_slug: "",
  typing: false,
};

/** The server's keys for this field — any of them refused opens it. */
export const SCHOOL_ERROR_KEYS = ["school_uuid", "school_name", "school_year_track_slug"] as const;

/**
 * The keys a PARTIAL save sends for this field (spec 041 · US4): the pick OR
 * the typed name — never both, and nothing for an empty answer — plus the track
 * when the year has tracks and one is chosen. An empty answer sends no key at
 * all: `PATCH /me/student-profile` reads a sent school key as «I am naming my
 * school now», and refuses an empty one.
 */
export function schoolKeys(value: SchoolValue, hasTracks: boolean): Record<string, string> {
  const sent: Record<string, string> = {};

  if (value.typing || value.school_uuid === "") {
    if (value.school_name.trim() !== "") sent.school_name = value.school_name.trim();
  } else {
    sent.school_uuid = value.school_uuid;
  }

  if (hasTracks && value.school_year_track_slug !== "") {
    sent.school_year_track_slug = value.school_year_track_slug;
  }

  return sent;
}

/**
 * «مدرستك» — the student's school, in a country where it is required (spec 041).
 *
 * The list is narrowed to the student's COUNTRY and to the STAGE derived from
 * their year — the same narrowing the server's door applies
 * (`School::offeredFor()`), so nothing is offered here that the door refuses.
 *
 * A school that is not on the list is TYPED instead (`school_name`), which the
 * platform reviews as a suggestion. With no school offered for the stage — or
 * when the list could not be fetched — the field starts in that mode.
 *
 * Every error is shown in either mode: a refusal of `school_uuid` while the
 * student is typing, or of `school_name` while they pick, still has to be read.
 */
export function SchoolField({
  schools,
  gradeLevelSlug,
  country,
  tracks,
  value,
  onChange,
  errors,
  required = true,
}: {
  schools: SignupSchool[];
  /** The broad stage of the chosen year; empty until a year is picked. */
  gradeLevelSlug: string;
  country: string;
  tracks: SchoolYearTrackOption[];
  value: SchoolValue;
  onChange: (value: SchoolValue) => void;
  errors: Record<string, string>;
  /**
   * False on the settings form: there the school is one field among several,
   * and a student with no school must still be able to save their region alone
   * (US4) — the server decides what a save that names a school must carry.
   */
  required?: boolean;
}) {
  const options = useMemo(
    () =>
      schools
        .filter((school) => school.country === country && school.stages.includes(gradeLevelSlug))
        .map((school) => ({ value: school.uuid, label: school.name })),
    [schools, country, gradeLevelSlug],
  );

  const yearChosen = gradeLevelSlug !== "";
  // Nothing to pick from → typing is the only way to answer.
  const typing = value.typing || (yearChosen && options.length === 0);
  const schoolError = typing
    ? (errors.school_name ?? errors.school_uuid)
    : (errors.school_uuid ?? errors.school_name);

  return (
    <div className="space-y-4">
      {typing ? (
        <div className="space-y-1">
          <TextField
            id="school_name"
            label="اسم مدرستك"
            value={value.school_name}
            onChange={(name) => onChange({ ...value, school_uuid: "", school_name: name })}
            required={required}
            maxLength={120}
            autoComplete="off"
            hint="سنراجع الاسم ونضيف مدرستك إلى القائمة."
            error={schoolError}
          />
          {options.length > 0 && (
            <button
              type="button"
              onClick={() => onChange({ ...value, school_name: "", typing: false })}
              className="text-sm font-bold text-primary-ink underline-offset-4 hover:underline focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary"
            >
              اختر من القائمة
            </button>
          )}
        </div>
      ) : (
        <Combobox
          id="school_uuid"
          label="المدرسة"
          required={required}
          disabled={!yearChosen}
          hint={yearChosen ? undefined : "اختر الصف أولاً."}
          options={options}
          value={value.school_uuid === "" ? null : value.school_uuid}
          onChange={(uuid) => onChange({ ...value, school_uuid: uuid ?? "", school_name: "" })}
          placeholder="ابحث باسم مدرستك…"
          emptyText="لا توجد مدرسة بهذا الاسم."
          error={schoolError}
          // One field: what the student typed becomes the suggested name in one press.
          emptyAction={(typed) => (
            <button
              type="button"
              onClick={() => onChange({ ...value, school_uuid: "", school_name: typed, typing: true })}
              className="text-sm font-bold text-primary-ink underline-offset-4 hover:underline focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary"
            >
              {typed === "" ? "مدرستي ليست في القائمة" : `مدرستي ليست في القائمة — استخدم «${typed}»`}
            </button>
          )}
        />
      )}

      {tracks.length > 0 && (
        <SelectField
          id="school_year_track_slug"
          label="المسار"
          required={required}
          value={value.school_year_track_slug}
          onChange={(slug) => onChange({ ...value, school_year_track_slug: slug })}
          placeholder="اختر المسار"
          options={tracks.map((track) => ({ value: track.slug, label: track.name }))}
          error={errors.school_year_track_slug}
        />
      )}
    </div>
  );
}
