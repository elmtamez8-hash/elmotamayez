"use client";

import { useEffect, useState, type FormEvent } from "react";

import { EMPTY_SCHOOL, SchoolField, schoolKeys, type SchoolValue } from "@/components/schools/SchoolField";
import { Alert } from "@/components/ui/Alert";
import { Button } from "@/components/ui/Button";
import { SelectField } from "@/components/ui/Field";
import { api, fieldErrors } from "@/lib/api";
import { useAuth } from "@/lib/auth-context";
import type { ShelfState } from "@/lib/books";
import { userMessage } from "@/lib/errors";
import { profileApi, type StudentStudiesInput } from "@/lib/profile";
import type { SchoolYearOption, SignupSchool, SignupSchools } from "@/lib/public-api";

/** What the card asks for, by the shelf's state — or nothing to ask. */
export type PromptMode = "school" | "year" | "track";

export function promptMode(state: ShelfState): PromptMode | null {
  switch (state) {
    case "needs_school":
      return "school";
    case "needs_year":
      return "year";
    case "needs_track":
      return "track";
    default:
      return null;
  }
}

/**
 * The fix-it control inside «كتب صفّك» (spec 041 · US4 · T049) — an existing
 * student answers what the shelf is missing without leaving the dashboard.
 *
 * ⚠️ IT SENDS ONLY WHAT IT ASKS (research A6): the school keys, the track, or
 * the year — never the region, never the whole profile. `PATCH
 * /me/student-profile` is partial, so a key this card does not show is a key it
 * does not touch.
 *
 * ⚠️ THE YEAR COMES FIRST for a very old account that has none (US4-3): the
 * school list is narrowed by the stage the year gives, so with no year there is
 * no list to offer.
 *
 * The school list is filtered by `school_country` from `/auth/me` — the
 * server's answer, never a dial code — and a failed list is an empty one: the
 * student can still type their school's name.
 */
export function BooksPrompt({ mode, onSaved }: { mode: PromptMode; onSaved: () => void }) {
  const { user, refreshUser } = useAuth();
  const profile = user?.student_profile;
  const storedYear = profile?.school_year_slug ?? "";
  const askYear = mode === "year" || (mode === "school" && storedYear === "");

  const [years, setYears] = useState<SchoolYearOption[] | null>(null);
  const [schools, setSchools] = useState<SignupSchool[]>([]);
  const [loadError, setLoadError] = useState<string | null>(null);

  const [year, setYear] = useState(storedYear);
  // The stored track rides along: a student re-picking their school after a
  // rejected suggestion should not have to pick their «علمي» again.
  const [school, setSchool] = useState<SchoolValue>({
    ...EMPTY_SCHOOL,
    school_year_track_slug: profile?.school_year_track?.slug ?? "",
  });
  const [errors, setErrors] = useState<Record<string, string>>({});
  const [failure, setFailure] = useState<string | null>(null);
  const [saving, setSaving] = useState(false);

  useEffect(() => {
    let live = true;

    api
      .get<{ data: SchoolYearOption[] }>("/signup/school-years")
      .then((res) => {
        if (live) setYears(res.data);
      })
      .catch((err: unknown) => {
        if (live) setLoadError(userMessage(err));
      });

    if (mode === "school") {
      api
        .get<SignupSchools>("/signup/schools")
        .then((res) => {
          if (live) setSchools(res.schools ?? []);
        })
        .catch(() => {
          // An empty list, never a broken card: the name can still be typed.
          if (live) setSchools([]);
        });
    }

    return () => {
      live = false;
    };
  }, [mode]);

  if (loadError !== null) {
    return (
      <Alert tone="danger" title="تعذّر تحميل الاختيارات">
        {loadError}
      </Alert>
    );
  }

  if (years === null) return null;

  const chosen = years.find((entry) => entry.slug === year);
  const tracks = chosen?.tracks ?? [];

  // The keys rendered here; a refusal of any other key goes to the banner.
  const shown = new Set<string>([
    ...(askYear ? ["school_year_slug"] : []),
    ...(mode === "school" ? ["school_uuid", "school_name"] : []),
    ...(tracks.length > 0 ? ["school_year_track_slug"] : []),
  ]);

  const changeYear = (slug: string) => {
    setYear(slug);
    // A new year narrows the list to another stage and has its own tracks.
    setSchool((current) => ({
      ...current,
      school_uuid: "",
      school_year_track_slug: "",
      school_name: current.typing ? current.school_name : "",
    }));
  };

  const body = (): StudentStudiesInput => {
    const sent: StudentStudiesInput = askYear ? { school_year_slug: year } : {};

    if (mode === "school") return { ...sent, ...schoolKeys(school, tracks.length > 0) };

    if (tracks.length > 0 && school.school_year_track_slug !== "") {
      sent.school_year_track_slug = school.school_year_track_slug;
    }

    return sent;
  };

  const submit = async (event: FormEvent) => {
    event.preventDefault();
    setSaving(true);
    setErrors({});
    setFailure(null);

    try {
      await profileApi.saveStudent(body());
      await refreshUser();
      onSaved();
    } catch (err: unknown) {
      const found = fieldErrors(err);
      const keys = Object.keys(found);

      if (keys.length === 0) {
        setFailure(userMessage(err));
      } else {
        setErrors(found);

        const hidden = keys.find((key) => !shown.has(key));

        if (hidden !== undefined) setFailure(found[hidden]);
      }
    } finally {
      setSaving(false);
    }
  };

  const trackSelect = (
    <SelectField
      id="school_year_track_slug"
      label="المسار"
      placeholder="اختر المسار"
      value={school.school_year_track_slug}
      onChange={(slug) => setSchool({ ...school, school_year_track_slug: slug })}
      options={tracks.map((track) => ({ value: track.slug, label: track.name }))}
      error={errors.school_year_track_slug}
      required
    />
  );

  return (
    <form className="mb-3 space-y-4" onSubmit={(event) => void submit(event)}>
      {failure !== null && (
        <Alert tone="danger" title="لم يُحفظ اختيارك">
          {failure}
        </Alert>
      )}

      {askYear && (
        <SelectField
          id="school_year_slug"
          label="الصف الدراسي"
          placeholder="اختر الصف"
          value={year}
          onChange={changeYear}
          options={years.map((entry) => ({ value: entry.slug, label: entry.name }))}
          error={errors.school_year_slug}
          required
        />
      )}

      {mode === "school" ? (
        <SchoolField
          schools={schools}
          gradeLevelSlug={chosen?.grade_level_slug ?? ""}
          country={profile?.school_country ?? ""}
          tracks={tracks}
          value={school}
          onChange={setSchool}
          errors={errors}
        />
      ) : (
        tracks.length > 0 && trackSelect
      )}

      <Button type="submit" size="sm" loading={saving} loadingLabel="جارٍ الحفظ…">
        احفظ
      </Button>
    </form>
  );
}
