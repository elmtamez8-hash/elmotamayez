"use client";

import { Alert } from "@/components/ui/Alert";
import { counted, NOUNS } from "@/lib/labels";
import type { MakeUp } from "@/lib/media";
import { formatSessionTime } from "@/lib/session-format";
import { useViewerTimeZone } from "@/lib/viewer-time-zone";

/** «شاهد دقيقتين» — after a verb the dual is accusative, so it overrides the shared form. */
const MINUTES = { ...NOUNS.minutes, two: "دقيقتين", zero: "أقل من دقيقة" };

/**
 * What a student who missed the session has to do, and then that it counted
 * (spec 042 · FR-015). Every number is the server's; nothing is measured here.
 */
export function MakeUpNotice({ makeUp }: { makeUp: MakeUp | null }) {
  const timeZone = useViewerTimeZone();

  if (makeUp === null) return null;

  if (makeUp.state === "counted") {
    return (
      <Alert tone="success" title="تم احتساب حضورك">
        عوّضت غيابك عن هذه الحصة، وصارت «حاضر» في سجل حضورك.
      </Alert>
    );
  }

  if (makeUp.watched_seconds >= makeUp.required_seconds) {
    return (
      <Alert tone="info" title="جارٍ احتساب حضورك">
        شاهدت المدة المطلوبة. يظهر التأكيد هنا خلال دقائق.
      </Alert>
    );
  }

  return (
    <Alert tone="info" title="فاتتك هذه الحصة؟ يمكنك تعويضها">
      شاهد {counted(Math.ceil(makeUp.required_seconds / 60), MINUTES)} من هذا التسجيل لتُسجَّل حاضراً
      {makeUp.deadline_at !== null && <>، وآخر موعد {formatSessionTime(makeUp.deadline_at, timeZone)}</>}.
      {" "}شاهدت حتى الآن {counted(Math.floor(makeUp.watched_seconds / 60), MINUTES)}. التقديم لا يُحتسب.
    </Alert>
  );
}
