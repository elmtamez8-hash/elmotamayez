"use client";

import { useEffect, useState } from "react";

import { Alert } from "@/components/ui/Alert";
import { Card } from "@/components/ui/Card";
import { ConfirmButton } from "@/components/ui/ConfirmButton";
import { SelectField } from "@/components/ui/Field";
import { api, ApiError } from "@/lib/api";
import { assistants } from "@/lib/assistants";
import { userMessage } from "@/lib/errors";
import { useViewerTimeZone } from "@/lib/viewer-time-zone";

type Person = { uuid: string; name: string };
type Waiting = {
  code: "course_has_live_work";
  sessions: { uuid: string; title: string; starts_at: string }[];
  sessions_count: number;
};

function waitingWork(err: unknown): Waiting | null {
  const body = err instanceof ApiError ? (err.body as Partial<Waiting> | null) : null;
  return body?.code === "course_has_live_work" ? (body as Waiting) : null;
}

/** «نقل الكورس» — the owner hands it to another teacher of the academy (spec 043). */
export function TransferCourse({
  courseUuid,
  teacher,
  onMoved,
}: {
  courseUuid: string;
  /** null = «بلا مدرس». */
  teacher: Person | null;
  onMoved: () => void;
}) {
  const zone = useViewerTimeZone();
  const [people, setPeople] = useState<Person[]>([]);
  const [target, setTarget] = useState("");
  const [busy, setBusy] = useState(false);
  const [problem, setProblem] = useState<string | null>(null);
  const [waiting, setWaiting] = useState<Waiting | null>(null);

  useEffect(() => {
    assistants
      .list()
      .then((team) => setPeople(team.meta?.teachers ?? []))
      .catch((err) => setProblem(userMessage(err)));
  }, []);

  const others = people.filter((person) => person.uuid !== teacher?.uuid);

  // An academy of one teacher has nobody to hand a course to.
  if (others.length === 0 && problem === null) return null;

  const move = async () => {
    setBusy(true);
    setProblem(null);
    setWaiting(null);

    try {
      await api.post(`/courses/${courseUuid}/transfer`, { teacher: target });
      setTarget("");
      onMoved();
    } catch (err) {
      setWaiting(waitingWork(err));
      setProblem(userMessage(err));
    } finally {
      setBusy(false);
    }
  };

  return (
    <Card as="section">
      <h3 className="font-bold text-ink">نقل الكورس لمدرّس آخر</h3>
      <p className="mt-1 text-sm text-ink-muted">
        {teacher === null ? "هذا الكورس بلا مدرّس الآن. " : `مدرّس الكورس الآن: ${teacher.name}. `}
        ينتقل الكورس بكل ما فيه من اختبارات وواجبات وخطط، ولا يعود المدرّس السابق يصل إليه.
      </p>
      <p className="mt-1 text-sm text-ink-muted">
        الحصص القادمة وطلبات الحصص الخاصة تنتقل إلى المدرّس الجديد. أجر الحصص المنقولة بالسعر الأقل بين المدرّسَين، وأجر الحصص التي قُدّمت لا يتغيّر.
      </p>
      {/* `Course::publicListingBlockers()` reads the CURRENT teacher's profile. */}
      <p className="mt-1 text-sm text-ink-muted">
        إن لم يكن ملفّ المدرّس الجديد معتمداً ومنشوراً، تختفي صفحة الكورس عن الزوّار ولا يستطيع طالب جديد الاشتراك حتى يُعتمد. الطلاب المسجّلون لا يتأثّرون.
      </p>
      {/* A thread belongs to the teacher, never to the course. */}
      <p className="mt-1 text-sm text-ink-muted">
        محادثات الطلاب مع المدرّس السابق تبقى عنده ولا يراها المدرّس الجديد، ويبدأ المدرّس الجديد مع كل طالب محادثة جديدة.
      </p>

      {problem !== null && (
        <div className="mt-3">
          <Alert tone="danger" title={problem}>
            {waiting !== null && (
              <ul className="mt-2 list-inside list-disc">
                {waiting.sessions.map((session) => (
                  <li key={session.uuid}>
                    {session.title} —{" "}
                    {new Date(session.starts_at).toLocaleString("ar-EG-u-nu-latn", {
                      timeZone: zone,
                      dateStyle: "medium",
                      timeStyle: "short",
                    })}
                  </li>
                ))}
                {waiting.sessions_count > waiting.sessions.length && (
                  <li>وحصص أخرى: {waiting.sessions_count - waiting.sessions.length}</li>
                )}
              </ul>
            )}
          </Alert>
        </div>
      )}

      <div className="mt-4 flex flex-wrap items-end gap-3">
        <div className="min-w-52">
          <SelectField
            id="transfer_course"
            label="المدرّس الجديد"
            value={target}
            onChange={setTarget}
            placeholder="اختر المدرّس"
            options={others.map((person) => ({ value: person.uuid, label: person.name }))}
          />
        </div>
        <ConfirmButton
          variant="secondary"
          confirmLabel="أكّد نقل الكورس"
          disabled={target === ""}
          loading={busy}
          onConfirm={() => void move()}
        >
          انقل الكورس
        </ConfirmButton>
      </div>
    </Card>
  );
}
