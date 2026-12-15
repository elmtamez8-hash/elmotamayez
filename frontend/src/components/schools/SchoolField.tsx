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
}: {
  schools: SignupSchool[];
  /** The broad stage of the chosen year; empty until a year is picked. */
  gradeLevelSlug: string;
  country: string;
  tracks: SchoolYearTrackOption[];
  value: SchoolValue;
  onChange: (value: SchoolValue) => void;
  errors: Record<string, string>;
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
            required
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
          required
          disabled={!yearChosen}
          hint={yearChosen ? undefined : "اختر الصف أولاً."}
          options={options}
          value={value.school_uuid === "" ? null : value.school_uuid}
          onChange={(uuid) => onChange({ ...value, school_uuid: uuid ?? "", school_name: "" })}
          placeholder="ابحث باسم مدرستك…"
          emptyText="لا توجد مدرسة بهذا الاسم."
          error={schoolError}
          emptyAction={
            <button
              type="button"
              onClick={() => onChange({ ...value, school_uuid: "", typing: true })}
              className="text-sm font-bold text-primary-ink underline-offset-4 hover:underline focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary"
            >
              مدرستي ليست في القائمة
            </button>
          }
        />
      )}

      {tracks.length > 0 && (
        <SelectField
          id="school_year_track_slug"
          label="المسار"
          required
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
