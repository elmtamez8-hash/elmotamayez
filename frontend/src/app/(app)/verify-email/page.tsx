"use client";

import { useRouter, useSearchParams } from "next/navigation";
import { Suspense, useEffect, useRef, useState } from "react";

import { AuthShell } from "@/components/auth/AuthShell";
import type { AuthSlide } from "@/components/auth/AuthSlides";
import { Alert } from "@/components/ui/Alert";
import { Button } from "@/components/ui/Button";
import { api, ApiError } from "@/lib/api";
import { useAuth } from "@/lib/auth-context";
import { userMessage } from "@/lib/errors";

const SLIDES: AuthSlide[] = [
  {
    title: "لماذا نطلب الدخول؟",
    body: "تأكيد بريدك يفتح لك ما يخصّك، كدعوة فريق أو طلب ربط ابنك، فلا نؤكّده إلا لصاحب الحساب نفسه.",
  },
];

/**
 * Where the confirmation link of everybody but a student lands.
 *
 * ⛔ The click proves who reads the mailbox, not who holds the account: a stranger
 * who signed up with the real parent's address was confirmed by that parent's own
 * click. So the signed-in account finishes it here, and someone who never signed up
 * is told what to do instead of being asked for a password they do not have.
 */
function VerifyEmail() {
  const { user, loading, logout, refreshUser } = useAuth();
  const router = useRouter();
  const params = useSearchParams();
  const [state, setState] = useState<"working" | "done" | "other" | "dead" | "failed">("working");
  const [error, setError] = useState("");
  const sent = useRef(false);

  const query = params.toString();
  const signIn = `/login?next=${encodeURIComponent(`/verify-email?${query}`)}`;

  useEffect(() => {
    if (loading || user === null || sent.current) return;
    sent.current = true;

    const p = new URLSearchParams(query);
    const signed = new URLSearchParams({
      expires: p.get("expires") ?? "",
      signature: p.get("signature") ?? "",
    });

    api
      .post(
        `/auth/email/verify/${encodeURIComponent(p.get("id") ?? "0")}/${encodeURIComponent(p.get("hash") ?? "0")}?${signed}`,
      )
      .then(() => {
        setState("done");
        void refreshUser();
      })
      .catch((err: unknown) => {
        const status = err instanceof ApiError ? err.status : 0;
        setState(status === 403 ? "other" : status === 422 ? "dead" : "failed");
        setError(userMessage(err));
      });
  }, [loading, user, query, refreshUser]);

  if (loading) return <p className="text-ink-muted">جارٍ التحميل…</p>;

  if (user === null) {
    return (
      <div className="space-y-4">
        <Alert tone="info" title="سجّل الدخول لتأكيد بريدك">
          ادخل بالحساب الذي أنشأته بهذا البريد، وسنؤكّده مباشرةً.
        </Alert>
        <Button href={signIn} fullWidth>
          تسجيل الدخول
        </Button>
        <p className="text-sm text-ink-muted">
          لم تنشئ حساباً بنفسك؟ ربما سجّل أحدٌ ببريدك. عيّن كلمة مرور جديدة ليصبح الحساب لك وحدك، ثم افتح
          رابط التأكيد مرّة أخرى.
        </p>
        <Button href="/forgot-password" variant="secondary" fullWidth>
          عيّن كلمة مرور جديدة
        </Button>
      </div>
    );
  }

  if (state === "working") return <p className="text-ink-muted">جارٍ تأكيد بريدك…</p>;

  if (state === "done") {
    return (
      <div className="space-y-4">
        <Alert tone="success" title="تم تأكيد بريدك الإلكتروني">
          {user.platform_role === "parent"
            ? "إن أدخل ابنك هذا البريد عند تسجيله، يظهر طلبه في صفحة «المرتبطون»."
            : "إن كانت لديك دعوة للانضمام إلى فريق، فارجع إلى رابطها واقبلها."}
        </Alert>
        {user.platform_role === "parent" ? (
          <Button href="/family" fullWidth>
            إلى صفحة «المرتبطون»
          </Button>
        ) : (
          <Button href="/dashboard" fullWidth>
            إلى لوحة التحكم
          </Button>
        )}
      </div>
    );
  }

  if (state === "other") {
    return (
      <div className="space-y-4">
        <Alert tone="warning" title="هذا الرابط لحسابٍ آخر">
          أنت داخل بحساب <bdi dir="ltr">{user.email}</bdi>. اخرج منه، ثم ادخل بالحساب الذي وصلته الرسالة.
        </Alert>
        <Button fullWidth onClick={() => void logout().finally(() => router.push(signIn))}>
          الدخول بالحساب الآخر
        </Button>
      </div>
    );
  }

  if (state === "dead") {
    return (
      <div className="space-y-4">
        <Alert tone="warning" title="رابط التأكيد غير صالح أو انتهت مدّته">
          اطلب رابطاً جديداً من صفحة الأمان.
        </Alert>
        <Button href="/settings/security" fullWidth>
          إلى صفحة الأمان
        </Button>
      </div>
    );
  }

  return <Alert tone="danger" title={error} />;
}

// useSearchParams() needs a Suspense boundary to prerender.
export default function VerifyEmailPage() {
  return (
    <AuthShell
      subtitle="تأكيد بريدك الإلكتروني"
      image="/marketplace/auth-reset-teacher.webp"
      slides={SLIDES}
    >
      <div className="rounded-3xl border border-line bg-surface-raised p-8 shadow-sm">
        <Suspense fallback={<p className="text-ink-muted">جارٍ التحميل…</p>}>
          <VerifyEmail />
        </Suspense>
      </div>
    </AuthShell>
  );
}
