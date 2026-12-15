"use client";

import { useCallback, useEffect, useState } from "react";

import { BookIcon } from "@/components/icons";
import { Button } from "@/components/ui/Button";
import { Card } from "@/components/ui/Card";
import { MultiSelectField } from "@/components/ui/Field";
import { SectionHeading } from "@/components/ui/SectionHeading";
import { ErrorState } from "@/components/ui/states/ErrorState";
import { RowsSkeleton } from "@/components/ui/states/LoadingSkeleton";
import { api, fieldErrors } from "@/lib/api";
import { books, TEACHER_SCHOOLS_ANCHOR, type TeacherSchool } from "@/lib/books";
import { userMessage } from "@/lib/errors";
import type { SignupSchools } from "@/lib/public-api";

/**
 * «مدارسي» (spec 041 · US7 · T066) — the schools a teacher teaches at, which
 * decide what «كتب مدارسي» shows them.
 *
 * ⚠️ IT LOADS ITS OWN DATA AND SAYS ITS OWN «SAVED»: it sits on «ملفّي» beside
 * forms with their own save buttons, and a failure here must not blank them.
 *
 * The options are the visible schools (`/signup/schools`) plus any HIDDEN
 * school the teacher already named: hiding a school stops new picks, and the
 * server keeps a linked one (`SyncTeacherSchools`) — so the card must not drop
 * it from the list and silently remove it on the next save.
 *
 * The heading carries {@see TEACHER_SCHOOLS_ANCHOR}: `/books` links the
 * teacher's «اختر مدارسك» straight here.
 */
export function TeacherSchoolsCard() {
  const [mine, setMine] = useState<TeacherSchool[] | null>(null);
  const [catalogue, setCatalogue] = useState<SignupSchools["schools"]>([]);
  const [value, setValue] = useState<string[]>([]);
  const [loadError, setLoadError] = useState<string | null>(null);
  const [error, setError] = useState<string | undefined>(undefined);
  const [saving, setSaving] = useState(false);
  const [saved, setSaved] = useState(false);

  const load = useCallback(() => {
    setLoadError(null);
    setMine(null);

    Promise.all([
      books.teacherSchools(),
      // The picker falls back to the teacher's own schools if the list fails.
      api.get<SignupSchools>("/signup/schools").catch(() => ({ required_countries: [], schools: [] })),
    ])
      .then(([own, list]) => {
        const schools = own.data ?? [];

        setMine(schools);
        setValue(schools.map((school) => school.uuid));
        // An unreadable list is an empty one, as the signup form treats it.
        setCatalogue(Array.isArray(list?.schools) ? list.schools : []);
      })
      .catch((err: unknown) => setLoadError(userMessage(err)));
  }, []);

  useEffect(load, [load]);

  const options = [
    ...catalogue.map((school) => ({ value: school.uuid, label: school.name })),
    ...(mine ?? [])
      .filter((school) => !catalogue.some((option) => option.uuid === school.uuid))
      .map((school) => ({ value: school.uuid, label: school.is_active ? school.name : `${school.name} (مخفية)` })),
  ];

  return (
    <Card as="section">
      <div className="mb-4">
        <SectionHeading
          id={TEACHER_SCHOOLS_ANCHOR}
          Icon={BookIcon}
          title="مدارسي"
          description="المدارس التي تدرّس لطلابها. تظهر لك في «كتب مدارسي» روابطها وكتب موادك ومراحلك فيها. لا تظهر على صفحتك العامة."
        />
      </div>

      {loadError !== null ? (
        <ErrorState title={loadError} onRetry={load} />
      ) : mine === null ? (
        <RowsSkeleton count={2} />
      ) : (
        <form
          className="space-y-4"
          onSubmit={(event) => {
            event.preventDefault();
            setSaving(true);
            setSaved(false);
            setError(undefined);

            books
              .saveTeacherSchools(value)
              .then((res) => {
                setMine(res.data);
                setValue(res.data.map((school) => school.uuid));
                setSaved(true);
              })
              .catch((err: unknown) => setError(fieldErrors(err).school_uuids ?? userMessage(err)))
              .finally(() => setSaving(false));
          }}
        >
          <MultiSelectField
            id="teacher_schools"
            label="المدارس التي تدرّس لها"
            placeholder="اختر مدارسك"
            error={error}
            value={value}
            onChange={(next) => {
              setValue(next);
              setSaved(false);
            }}
            options={options}
          />

          <p className="text-xs text-ink-muted">
            لا تجد مدرستك؟ تُضاف المدارس إلى القائمة من اقتراحات الطلاب ومن فريق المنصّة.
          </p>

          <div className="flex flex-wrap items-center gap-3">
            <Button type="submit" loading={saving} loadingLabel="جارٍ الحفظ…">
              احفظ مدارسي
            </Button>
            {saved && (
              <span role="status" className="text-sm font-bold text-secondary-ink">
                حُفظت مدارسك.
              </span>
            )}
          </div>
        </form>
      )}
    </Card>
  );
}
