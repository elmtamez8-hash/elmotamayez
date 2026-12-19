"use client";

import { useState } from "react";

import { Badge } from "@/components/ui/Badge";
import { Button } from "@/components/ui/Button";
import { TextField } from "@/components/ui/Field";
import { EmptyState } from "@/components/ui/states/EmptyState";
import { attendance, type AttendanceRow } from "@/lib/class-sessions";
import { userMessage } from "@/lib/errors";
import { formatSessionDay, formatSessionTime } from "@/lib/session-format";
import { useViewerTimeZone } from "@/lib/viewer-time-zone";

/**
 * The register.
 *
 * `auto_status` is shown next to `status` whenever they differ, because FR-025
 * requires the automatic verdict to survive an override — visibly. A sheet that
 * displays only the final mark hides that a person changed it, and a record
 * which hides having been edited gets trusted more than it has earned.
 */
const STATUS_TONE: Record<string, "success" | "danger" | "warning" | "info"> = {
  present: "success",
  absent: "danger",
  late: "warning",
  excused: "info",
};

/**
 * One student's remark row.
 *
 * Split out so the student's uuid arrives as a plain string prop. Inline, the
 * callbacks needed `row.student!.uuid` — a non-null assertion inside a branch
 * that had already proved it, which is the kind of `!` that survives a refactor
 * after the check around it is gone.
 */
function FeedbackField({
  rowUuid,
  studentUuid,
  value,
  onChange,
  onSave,
  busy,
  saved,
}: {
  rowUuid: string;
  studentUuid: string;
  value: string;
  onChange: (value: string, studentUuid: string) => void;
  onSave: (studentUuid: string) => Promise<void>;
  busy: string | null;
  saved: string | null;
}) {
  return (
    <div className="flex w-full flex-wrap items-end gap-2">
      <div className="min-w-56 grow">
        <TextField
          id={`note-${rowUuid}`}
          label="ملاحظة المدرّس"
          value={value}
          onChange={(next) => onChange(next, studentUuid)}
          maxLength={500}
          placeholder="تصل وليّ الأمر مع تقرير الحصة"
        />
      </div>

      <Button
        size="sm"
        variant="secondary"
        loading={busy === studentUuid}
        onClick={() => void onSave(studentUuid)}
      >
        {saved === studentUuid ? "حُفظت" : "حفظ الملاحظة"}
      </Button>
    </div>
  );
}

export function AttendanceSheet({
  rows,
  canOverride,
  onChanged,
  sessionUuid,
}: {
  rows: AttendanceRow[];
  canOverride: boolean;
  onChanged?: () => void;
  /** Present only where remarks may be written — the teacher's session page. */
  sessionUuid?: string;
}) {
  const zone = useViewerTimeZone();
  const [error, setError] = useState("");
  const [busy, setBusy] = useState<string | null>(null);
  const [notes, setNotes] = useState<Record<string, string>>({});
  const [saved, setSaved] = useState<string | null>(null);

  if (rows.length === 0) {
    return (
      <EmptyState
        title="لا كشف حضور بعد"
        description="يُنتَج الكشف تلقائياً عند انتهاء الحصة، ويغطّي كل مقعد محجوز."
      />
    );
  }

  const mark = async (uuid: string, status: string, reason: string) => {
    setBusy(uuid);
    setError("");

    try {
      await attendance.override(uuid, status, reason);
      onChanged?.();
    } catch (err: unknown) {
      setError(userMessage(err));
    } finally {
      setBusy(null);
    }
  };

  /*
    What the box shows: the teacher's edit if they typed one, otherwise what the
    server already holds. It used to start empty on every visit, so a save made
    without retyping the old remark erased it. The rating is never sent from
    here — the server leaves a field it was not given untouched.
  */
  const noteFor = (studentUuid: string): string => {
    if (notes[studentUuid] !== undefined) return notes[studentUuid];

    const row = rows.find((r) => r.student?.uuid === studentUuid);

    return row?.feedback?.note ?? "";
  };

  const saveNote = async (studentUuid: string) => {
    if (sessionUuid === undefined) return;

    setBusy(studentUuid);
    setError("");

    try {
      await attendance.feedback(sessionUuid, [
        { student_uuid: studentUuid, note: noteFor(studentUuid) },
      ]);
      setSaved(studentUuid);
    } catch (err: unknown) {
      setError(userMessage(err));
    } finally {
      setBusy(null);
    }
  };

  return (
    <div className="space-y-3">
      {error !== "" && <p className="text-sm text-danger-ink">{error}</p>}

      <ul className="space-y-2">
        {rows.map((row) => (
          <li
            key={row.uuid}
            className="flex flex-wrap items-center justify-between gap-3 rounded-2xl border border-line p-3"
          >
            <div className="min-w-0">
              <p className="truncate text-sm font-medium text-ink">
                {row.student?.name ?? "طالب"}
              </p>
              <p className="text-xs text-ink-muted">
                {/* Made up from the recording or the file (spec 042): the minutes
                    in the room and «شاهد لاحقاً» would contradict the badge. */}
                {row.made_up_at !== null ? (
                  <>
                    عُوّضت {formatSessionDay(row.made_up_at, zone)} ·{" "}
                    {formatSessionTime(row.made_up_at, zone)}
                  </>
                ) : (
                  <>
                    مدة البقاء <bdi>{Math.floor(row.stay_seconds / 60)}</bdi> دقيقة
                    {row.recording_watched_at !== null && " · شاهد التسجيل لاحقاً"}
                  </>
                )}
              </p>
            </div>

            <div className="flex shrink-0 flex-wrap items-center gap-2">
              <Badge tone={STATUS_TONE[row.status] ?? "neutral"}>{row.status_label}</Badge>

              {/* The automatic verdict, whenever a person or a make-up changed it. */}
              {(row.was_overridden || row.made_up_at !== null) && row.auto_status_label !== null && (
                <Badge tone="neutral">آلياً: {row.auto_status_label}</Badge>
              )}

              {/* The way in to this student's periodic assessment (010 · FR-028).
                  Here because this is the one screen a teacher already has a
                  named student in front of them on — and because the assessment
                  payload deliberately carries no student name, so the link is
                  what supplies it to the heading. `canOverride` gates it: the
                  same reader who may correct the register is the one who
                  assesses the term. */}
              {canOverride && row.student != null && (
                <Button
                  href={`/manage/students/${row.student.uuid}/reviews?name=${encodeURIComponent(row.student.name)}`}
                  size="sm"
                  variant="ghost"
                >
                  التقييم الدوري
                </Button>
              )}

              {canOverride && (row.status !== "present" || row.made_up_at !== null) && (
                <Button
                  size="sm"
                  variant="secondary"
                  loading={busy === row.uuid}
                  onClick={() => void mark(row.uuid, "present", "تحضير يدوي من المدرّس")}
                >
                  تحضير يدوي
                </Button>
              )}

              {/* The teacher's word beats the make-up, and stays (042 · FR-010). */}
              {canOverride && row.made_up_at !== null && (
                <Button
                  size="sm"
                  variant="ghost"
                  loading={busy === row.uuid}
                  onClick={() => void mark(row.uuid, "absent", "لم يعتمد المدرّس التعويض بالتسجيل أو الملف")}
                >
                  إعادة إلى غائب
                </Button>
              )}
            </div>

            {/* The remark that rides along with the report. Optional on purpose:
                the report goes out on the announced delay with attendance alone,
                so an empty box never holds a guardian's message back. */}
            {sessionUuid !== undefined && row.student != null && (
              <FeedbackField
                rowUuid={row.uuid}
                studentUuid={row.student.uuid}
                value={noteFor(row.student.uuid)}
                onChange={(value, uuid) =>
                  setNotes((current) => ({ ...current, [uuid]: value }))
                }
                onSave={saveNote}
                busy={busy}
                saved={saved}
              />
            )}
          </li>
        ))}
      </ul>
    </div>
  );
}
