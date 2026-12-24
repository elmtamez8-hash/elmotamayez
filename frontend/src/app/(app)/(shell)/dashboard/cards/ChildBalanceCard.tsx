"use client";

import { CreditsByType } from "@/components/billing/CreditsByType";
import { useCallback, useEffect, useState } from "react";

import { billing, type CreditBalance } from "@/lib/billing";
import { userMessage } from "@/lib/errors";
import { arabicNumber } from "@/lib/numerals";
import type { ChildCardProps } from "./ChildCardProps";
import { sharedRead } from "./shared-read";
import { CreditsIcon } from "@/components/icons";
import { DashboardCard, ROW_CLASS, RowIcon } from "./DashboardCard";
import { counted, TONE_CLASSES } from "@/lib/labels";

/**
 * رصيدُ حصصِ الابنِ — سطرٌ لكلِّ كورس.
 *
 * ⚠️ **لا مجموعَ واحداً، ولا رقمَ يجمعُ كورسَين.** الحجبُ لكلِّ كورسٍ على حِدَةٍ
 * بالتصميم، فـ`+10` رياضيات و`−6` فيزياء ليست `+4`: المجموعُ يُظهِرُ سَعَةً عن
 * كورسٍ محجوبٍ لا يستطيعُ الابنُ الحجزَ فيه، ويُخفي الكورسَ الذي عليه أن يُدفَع.
 * والخادمُ لا يُرسِلُ مجموعاً لأنّه لا يوجدُ مجموعٌ صحيح.
 *
 * ⚠️ ولا مبلغَ في أيِّ سطر (`FR-016`): سعرُ الحصّةِ يُحَلُّ منه سعرُ المدرّس.
 */
/** قراءةٌ واحدةٌ في الطيران — انظر `readChildAttendance`. */
export function readChildBalances(studentUuid: string) {
  return sharedRead(`child-balances:${studentUuid}`, () => billing.childBalances(studentUuid));
}

export function ChildBalanceCard({ studentUuid, studentName }: ChildCardProps) {
  const [balances, setBalances] = useState<CreditBalance[]>([]);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState<string | null>(null);

  const load = useCallback(() => {
    setLoading(true);
    setError(null);

    readChildBalances(studentUuid)
      .then((result) => setBalances(result.data ?? []))
      .catch((err) => setError(userMessage(err)))
      .finally(() => setLoading(false));
  }, [studentUuid]);

  useEffect(load, [load]);

  // المحجوبُ أوّلاً: هو السطرُ الوحيدُ الذي يطلبُ فعلاً من القارئ.
  const rows = [...balances].sort(
    (a, b) => Number(b.is_withheld) - Number(a.is_withheld),
  );

  return (
    <DashboardCard
      title={`رصيد حصص ${studentName}`}
      Icon={CreditsIcon}
      href="/family"
      loading={loading}
      error={error}
      onRetry={load}
      empty={
        !loading && error === null && rows.length === 0 ? (
          <p className="text-sm text-ink-muted">لا رصيد حصص لابنك بعد.</p>
        ) : null
      }
    >
      <ul className="space-y-3">
        {rows.map((balance) => (
          <li key={balance.uuid} className={ROW_CLASS}>
            <RowIcon
              icon={<CreditsIcon className="h-4 w-4" />}
              tone={balance.is_withheld ? TONE_CLASSES.danger : undefined}
            />
            <div className="min-w-0 flex-1">
            <p className="text-sm font-bold text-ink">{balance.course.title}</p>
            <p className="text-xs text-ink-muted">{balance.course.teacher_name}</p>
            <p className="mt-1 text-sm text-ink">
              {/* ٠٣٥ — المتاحُ لا المملوك: بطاقتانِ تعرضانِ رقمَينِ مختلفَينِ
                  للكورسِ نفسِه هما جوابانِ لسؤالٍ واحد، وهذا المستودعُ يسمّي تلك
                  العائلةَ في كلِّ صفحةٍ من قواعدِه. والتفصيلُ — كم مجمَّدٌ ولماذا —
                  في صفحةِ الأرصدة، حيثُ للجملةِ مكانٌ تقولُ فيه نفسَها. */}
              الحصص المتاحة: <bdi>{arabicNumber(balance.available_credits)}</bdi>
            </p>
            <CreditsByType balance={balance} />
            {balance.is_withheld && (
              <p className="mt-1 text-sm text-danger-ink">
                {/* العددُ من الخادم: الأرضيّةُ الفعليّةُ تعتمدُ على السقفِ ونمطِ
                    الفوترةِ ونافذةِ الاختباراتِ وموافقةٍ سارية — ولا شيءَ من ذلك
                    في هذه الحمولة، فحسابُه هنا يُنتِجُ رقماً يبدو صحيحاً وحدَه. */}
                محجوب — يلزم شراء {counted(balance.credits_needed, { one: "حصّة واحدة", two: "حصّتين", few: "حصص", many: "حصّة", other: "حصّة" })}
                لاستئناف الحجز.
              </p>
            )}
            </div>
          </li>
        ))}
      </ul>
    </DashboardCard>
  );
}
