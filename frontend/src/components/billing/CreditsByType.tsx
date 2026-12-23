import { counted, NOUNS } from "@/lib/labels";
import type { CreditBalance } from "@/lib/billing";

/**
 * What can be booked with each kind of credit (spec 044) — drawn only when the
 * two differ. A student holding only the older credit, usable for both, reads one
 * number: a second line repeating it would look like twice the lessons.
 */
export function CreditsByType({ balance }: { balance: Pick<CreditBalance, "by_type"> }) {
  const { individual, group } = balance.by_type;

  if (individual === group) return null;

  return (
    <p className="mt-1 text-xs text-ink-muted">
      للحصص الفردية: {counted(Math.max(0, individual), NOUNS.sessions)} · للحصص الجماعية:{" "}
      {counted(Math.max(0, group), NOUNS.sessions)}
    </p>
  );
}
