"use client";

import { useCallback, useEffect, useState } from "react";

import { ReferralIcon, WhatsAppIcon } from "@/components/icons";
import { Alert } from "@/components/ui/Alert";
import { Button } from "@/components/ui/Button";
import { Card } from "@/components/ui/Card";
import { ConfirmButton } from "@/components/ui/ConfirmButton";
import { SectionHeading } from "@/components/ui/SectionHeading";
import { api } from "@/lib/api";
import { userMessage } from "@/lib/errors";
import { whatsAppShareHref } from "@/lib/referral-link";

type Answer = { data: { token: string | null } };

/**
 * «إضافة طلاب» — the link a teacher sends to bring students into a free course.
 *
 * Renewing kills the old link at once, so it asks twice (`ConfirmButton`): the
 * link may already be in a class's WhatsApp group.
 */
export function CourseJoinLink({ courseUuid }: { courseUuid: string }) {
  const path = `/courses/${courseUuid}/join-link`;
  // undefined = not read yet; null = no link.
  const [invite, setInvite] = useState<string | null | undefined>(undefined);
  const [busy, setBusy] = useState(false);
  const [copied, setCopied] = useState(false);
  const [problem, setProblem] = useState<string | null>(null);

  const run = useCallback(async (request: () => Promise<Answer>) => {
    setBusy(true);
    setCopied(false);
    setProblem(null);

    try {
      setInvite((await request()).data.token);
    } catch (err) {
      setProblem(userMessage(err));
    } finally {
      setBusy(false);
    }
  }, []);

  useEffect(() => {
    void run(() => api.get<Answer>(path));
  }, [run, path]);

  // Only ever built after a client-side read, so `window` is there.
  const link = invite ? `${window.location.origin}/join/${invite}` : null;

  const copy = async () => {
    if (link === null) return;

    try {
      await navigator.clipboard.writeText(link);
      setCopied(true);
    } catch {
      // Refused in some in-app browsers; the link is on screen and selectable.
      setCopied(false);
    }
  };

  return (
    <Card as="section">
      <SectionHeading id="join-link" Icon={ReferralIcon} title="إضافة طلاب" />

      <div className="mt-3 space-y-4">
        <p className="text-sm text-ink-muted">
          أرسل رابط الدعوة لطلابك، فيفتحه الطالب ويسجّل في الكورس من حسابه. كل من يصله
          الرابط يستطيع التسجيل، فإن وصل لغير طلابك غيّره ويتوقف القديم.
        </p>

        {problem !== null && (
          <Alert tone="danger" title={problem}>
            {invite === undefined && (
              <Button size="sm" variant="secondary" onClick={() => void run(() => api.get<Answer>(path))}>
                حاول مجدداً
              </Button>
            )}
          </Alert>
        )}

        {invite === null && (
          <Button loading={busy} onClick={() => void run(() => api.post<Answer>(path, {}))}>
            أنشئ رابط الدعوة
          </Button>
        )}

        {link !== null && (
          <>
            <p className="break-all font-mono text-sm text-ink" dir="ltr">
              {link}
            </p>

            <div className="flex flex-wrap items-center gap-3">
              <Button onClick={() => void copy()}>انسخ الرابط</Button>
              <Button
                href={whatsAppShareHref(link, "سجّل في الكورس من هذا الرابط:")}
                external
                variant="secondary"
                iconStart={<WhatsAppIcon className="h-5 w-5" />}
              >
                شارك عبر واتساب
              </Button>
              <ConfirmButton
                variant="ghost"
                loading={busy}
                confirmLabel="نعم، غيّره وأوقف القديم"
                onConfirm={() => void run(() => api.post<Answer>(path, {}))}
              >
                غيّر الرابط
              </ConfirmButton>
              <ConfirmButton
                variant="ghost"
                loading={busy}
                confirmLabel="نعم، أوقف الرابط"
                onConfirm={() => void run(() => api.delete<Answer>(path))}
              >
                أوقف الرابط
              </ConfirmButton>
              <span role="status" className="text-sm text-secondary-ink">
                {copied ? "نُسخ الرابط." : ""}
              </span>
            </div>
          </>
        )}
      </div>
    </Card>
  );
}
