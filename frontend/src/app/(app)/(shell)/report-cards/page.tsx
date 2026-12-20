"use client";

import Link from "next/link";
import { useCallback, useEffect, useState } from "react";

import { CARD_INTERACTIVE } from "@/components/ui/Card";
import { PageHeader } from "@/components/ui/PageHeader";
import { ChevronEndIcon, ProgressIcon } from "@/components/icons";
import { SelectField } from "@/components/ui/Field";
import { EmptyState } from "@/components/ui/states/EmptyState";
import { ErrorState } from "@/components/ui/states/ErrorState";
import { RowsSkeleton } from "@/components/ui/states/LoadingSkeleton";
import { useAuth } from "@/lib/auth-context";
import { dashboardAudience } from "@/lib/dashboard-audience";
import { family, type GuardianRelation } from "@/lib/notifications";
import { arabicDecimal } from "@/lib/numerals";
import { cardPeriodLabel, reportCards, type ReportCard } from "@/lib/reviews";
import { useNewest } from "@/lib/use-newest";

/**
 * The student's cumulative report cards — and a guardian's view of a child's
 * (spec 010 · US5 · FR-039, FR-040).
 *
 * ⚠️ THE SAME TWO-READER SHAPE AS `/reviews`, and the child picker is not
 * optional decoration: without it the guardian half of FR-040 is an endpoint
 * with no door. That defect shipped once in Phase 6 and is not repeated here.
 *
 * ⚠️ AND «—» WHERE THERE IS NO NUMBER, NEVER «٠٪». A card whose teachers
 * produced no grade at all is not a card reporting a grade of zero, and the
 * person reading the difference is the student's parent.
 */
export default function ReportCardsPage() {
  const { user } = useAuth();
  // One spelling of «is this a guardian», shared with the sidebar, /family and
  // /billing/purchase — never a second comparison against `platform_role`.
  const isGuardian = dashboardAudience(user) === "guardian";

  const [rows, setRows] = useState<ReportCard[]>([]);
  const [children, setChildren] = useState<GuardianRelation[]>([]);
  const [child, setChild] = useState<string>("");
  const [state, setState] = useState<"loading" | "ready" | "error">("loading");

  useEffect(() => {
    if (!isGuardian) return;

    family
      .list()
      .then((response) => {
        // Only rows carrying a `student_uuid`: a child linked by NAME has no
        // account, and therefore no card to ask for.
        const linked = (response.data ?? []).filter(
          (relation) => relation.status === "active" && relation.student_uuid !== undefined,
        );

        setChildren(linked);
        setChild(linked[0]?.student_uuid ?? "");
      })
      .catch(() => setChildren([]));
  }, [isGuardian]);

  const newest = useNewest();
  const load = useCallback(() => {
    if (isGuardian && child === "") {
      setRows([]);
      setState("ready");

      return;
    }

    setState("loading");

    newest(reportCards.mine(isGuardian ? child : undefined))
      .then((response) => {
        setRows(response.data ?? []);
        setState("ready");
      })
      .catch(() => setState("error"));
  }, [isGuardian, child, newest]);

  useEffect(load, [load]);

  if (state === "error") return <ErrorState onRetry={load} />;

  return (
    <div className="space-y-6">
      <PageHeader
        Icon={ProgressIcon}
        title="كشف التقديرات"
        description={
          isGuardian
            ? "تقدير ابنك في كلّ فترة، بمساهمة كلّ مدرّس على حدة."
            : "تقديرك في كلّ فترة، بمساهمة كلّ مدرّس على حدة."
        }
      />

      {isGuardian && children.length > 1 && (
        <SelectField
          id="child"
          label="الابن/الابنة"
          value={child}
          onChange={setChild}
          options={children.map((relation) => ({
            value: relation.student_uuid ?? "",
            label: relation.student_name,
          }))}
        />
      )}

      {isGuardian && children.length === 0 ? (
        <EmptyState
          title="لا يوجد ابن مرتبط بحساب"
          description="اربط ابنك بحسابه من صفحة المرتبطين ليظهر كشفه هنا."
        />
      ) : state === "loading" ? (
        <RowsSkeleton />
      ) : rows.length === 0 ? (
        <EmptyState
          title="لا يوجد كشف بعد"
          description="يصدر الكشف في مطلع كلّ شهر عن الشهر الذي سبقه."
        />
      ) : (
        <ul className="space-y-3">
          {rows.map((card) => (
            <li key={card.uuid}>
              <Link
                href={`/report-cards/${card.uuid}`}
                className="block rounded-3xl focus-visible:outline focus-visible:outline-2 focus-visible:outline-primary"
              >
                {/* The grade on a brand tile (owner request 2026-10-11): it is
                    the number a family opens this page for. */}
                <article
                  className={`group flex items-center gap-4 rounded-3xl border border-line bg-surface-raised p-4 shadow-sm ${CARD_INTERACTIVE}`}
                >
                  <div className="bg-squares grid min-w-24 shrink-0 place-items-center rounded-2xl bg-primary px-3 py-3 text-center text-white">
                    <span className="text-2xl font-extrabold leading-none tabular-nums">
                      {card.overall_pct === null ? "—" : `${arabicDecimal(card.overall_pct)}%`}
                    </span>
                    <span className="mt-1 text-xs font-semibold opacity-85">التقدير العام</span>
                  </div>
                  <div className="min-w-0 flex-1">
                    <p className="text-lg font-extrabold text-ink group-hover:text-primary-ink">{cardPeriodLabel(card)}</p>
                    <p className="mt-1 text-sm text-ink-muted">بمساهمة كلّ مدرّس على حدة</p>
                  </div>
                  <ChevronEndIcon className="h-5 w-5 shrink-0 text-ink-muted transition group-hover:text-primary-ink motion-safe:group-hover:-translate-x-1" />
                </article>
              </Link>
            </li>
          ))}
        </ul>
      )}
    </div>
  );
}
