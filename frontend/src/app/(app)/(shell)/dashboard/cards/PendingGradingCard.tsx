"use client";

import { useAuth } from "@/lib/auth-context";
import { grading } from "@/lib/grading";
import { can, P } from "@/lib/permissions";
import { GradingIcon } from "@/components/icons";
import { CountCard } from "./CountCard";

/**
 * كم ورقةً تنتظرُ يدَ هذا المصحِّح (٠٢٩ · `FR-007`).
 *
 * ⚠️ **الرقمُ عدٌّ على الخادمِ، لا طولُ صفحة**: الطابورُ يُقسَّمُ، فعدُّ
 * الصفوفِ يتوقّفُ عندَ حدِّ الصفحةِ ويُطمئنُ مصحِّحاً عندَه ستّونَ ورقة.
 *
 * ⚠️ والحراسةُ `grading.perform` — الصلاحيّةُ التي تحرسُ `‎/manage/grading` في
 * القائمةِ الجانبيّةِ نفسِها، لا الدَّور. مساعدٌ منحَه صاحبُ المساحةِ التصحيحَ
 * يرى البطاقةَ، وآخرُ لا يملكُه لا يراها ولو كان مساعداً مثلَه.
 */
/*
 * ⚠️ **عدٌّ لا صفحة.** البطاقةُ تعرضُ رقماً واحداً، فتسألُ `‎/manage/grading/queue/count`
 * — العدَّ نفسَه بمرشِّحاتِ الطابورِ نفسِها — بدلَ جلبِ صفحةٍ كاملةٍ من الأوراقِ
 * لا يقرؤُها أحدٌ لأجلِ `meta.total`.
 */
const countPending = () => grading.pendingCount();

export function PendingGradingCard() {
  const { user } = useAuth();

  return (
    <CountCard
      title="بانتظار التصحيح"
      Icon={GradingIcon}
      href="/manage/grading"
      linkLabel="لوحة التصحيح"
      label="ورقة تنتظر تصحيحك"
      granted={can(user, P.gradingPerform)}
      empty="لا أوراق تنتظر التصحيح."
      load={countPending}
    />
  );
}
