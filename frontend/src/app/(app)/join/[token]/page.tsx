"use client";

import { use, useCallback, useEffect, useState } from "react";
import { useRouter } from "next/navigation";

import { AuthShell } from "@/components/auth/AuthShell";
import type { AuthSlide } from "@/components/auth/AuthSlides";
import { Alert } from "@/components/ui/Alert";
import { Button } from "@/components/ui/Button";
import { ErrorState } from "@/components/ui/states/ErrorState";
import { ApiError, api } from "@/lib/api";
import { homePathFor, teachesOnPlatform, useAuth } from "@/lib/auth-context";
import { dashboardAudience } from "@/lib/dashboard-audience";
import { userMessage } from "@/lib/errors";

interface CourseInvite {
  title: string;
  teacher_name: string | null;
}

const SLIDES: AuthSlide[] = [
  {
    title: "مدرّسك دعاك إلى كورسه",
    body: "سجّل من حسابك مرّة واحدة، وتجد الكورس بعدها في كورساتك.",
  },
];

/**
 * The student's end of a teacher's join link (`CourseJoinLink`). A visitor signs
 * in or up and comes back here through `?next=`; a guardian or a teacher is told
 * the course is for student accounts, as `FreeEnrollButton` tells them.
 */
export default function JoinCoursePage({ params }: { params: Promise<{ token: string }> }) {
  const { token } = use(params);
  const { user, loading: authLoading } = useAuth();
  const router = useRouter();

  const [invite, setInvite] = useState<CourseInvite | null>(null);
  const [state, setState] = useState<"loading" | "ready" | "dead" | "failed">("loading");
  const [joining, setJoining] = useState(false);
  const [refusal, setRefusal] = useState<string | null>(null);

  const path = `/course-invites/${encodeURIComponent(token)}`;

  const load = useCallback(() => {
    setState("loading");
    api
      .get<{ data: CourseInvite }>(path)
      .then((res) => {
        setInvite(res.data);
        setState("ready");
      })
      // A dropped connection is not a dead link.
      .catch((err) => setState(err instanceof ApiError && err.status === 404 ? "dead" : "failed"));
  }, [path]);

  useEffect(load, [load]);

  const join = async () => {
    setJoining(true);
    setRefusal(null);

    try {
      const enrollment = await api.post<{ course_uuid: string }>(`${path}/join`, {});
      router.push(`/enrollments/${enrollment.course_uuid}`);
    } catch (err) {
      setRefusal(userMessage(err));
      setJoining(false);
    }
  };

  const next = encodeURIComponent(`/join/${token}`);

  return (
    <AuthShell subtitle="دعوة إلى كورس" image="/marketplace/auth-invitation.webp" slides={SLIDES}>
      <div className="space-y-6 rounded-3xl border border-line bg-surface-raised p-8 shadow-sm">
        {state === "failed" ? (
          <ErrorState onRetry={load} />
        ) : state === "dead" ? (
          <Alert tone="danger" title="هذا الرابط لم يعد يعمل">
            اطلب من مدرّسك رابطاً جديداً.
          </Alert>
        ) : state === "loading" || authLoading || invite === null ? (
          <p className="text-ink-muted">جارٍ تحميل الدعوة…</p>
        ) : (
          <>
            <div>
              <p className="text-sm text-ink-muted">
                {invite.teacher_name === null ? "دُعيت إلى كورس" : <>دعاك <bdi>{invite.teacher_name}</bdi> إلى كورس</>}
              </p>
              <h1 className="mt-1 text-2xl font-bold text-ink">{invite.title}</h1>
            </div>

            {refusal !== null && <Alert tone="danger" title={refusal} />}

            {user === null ? (
              <div className="space-y-2">
                <Button href={`/signup/student?next=${next}`} fullWidth>
                  أنشئ حساب طالب
                </Button>
                <Button href={`/login?next=${next}`} variant="secondary" fullWidth>
                  لديّ حساب بالفعل
                </Button>
              </div>
            ) : dashboardAudience(user) === "guardian" || teachesOnPlatform(user) ? (
              <div className="space-y-3">
                <p className="text-sm text-ink-muted">
                  التسجيل في الكورسات لحسابات الطلاب. افتح الرابط من حساب الطالب.
                </p>
                <Button href={homePathFor(user)} variant="secondary" fullWidth>
                  العودة إلى صفحتك
                </Button>
              </div>
            ) : (
              <Button fullWidth loading={joining} loadingLabel="جارٍ التسجيل…" onClick={() => void join()}>
                سجّل في الكورس
              </Button>
            )}
          </>
        )}
      </div>
    </AuthShell>
  );
}
