import type { Metadata } from "next";
import Link from "next/link";
import { publicApi } from "@/lib/public-api";
import { StudentSignupForm } from "@/components/marketplace/StudentSignupForm";
import { SignupFrame } from "@/components/marketplace/SignupFrame";
import { sanitiseReferralCode } from "@/lib/referral-link";

export const metadata: Metadata = {
  title: "تسجيل طالب",
  description: "أنشئ حساب طالب واحجز حصصك مع أفضل المدرسين.",
  // A registration form is a door, not a page to land on from a search result —
  // and its fields would be all a crawler indexed. `follow` keeps the links.
  robots: { index: false, follow: true },
};

type Search = { teacher?: string; next?: string; ref?: string };

export default async function StudentSignupPage({
  searchParams,
}: {
  searchParams: Promise<Search>;
}) {
  const { teacher, next, ref } = await searchParams;

  // Fetched on the server so the year list is in the HTML: the form is useless
  // without it, and a client fetch would leave a blank select on a slow
  // connection.
  //
  // ⚠️ `publicApi.schoolYears()`, NOT `gradeLevels()` (spec 022). The old call
  // went to the marketplace read, which drops every entry with no publicly
  // listed teacher — so on a platform with nobody approved yet, this required
  // field rendered a select with NOTHING in it and no student could register at
  // all. That is the defect this spec exists for.
  const [schoolYears, regions, schools] = await Promise.all([
    publicApi.schoolYears(),
    // Spec 011 · FR-042 — required by the API, so a form rendered without it
    // could only ever be answered 422.
    publicApi.regions(),
    /*
     | Spec 041 · A6 — caught ON ITS OWN. A failed school list must not take the
     | whole signup page down with it: the form renders with no list, and if the
     | server then asks for a school its 422 opens the field, where the student
     | types the name instead.
     */
    publicApi.schools().catch(() => ({ required_countries: [], schools: [] })),
  ]);

  return (
    <SignupFrame
      role="student"
      title="إنشاء حساب طالب"
      subtitle="خطوتان وتبدأ التعلّم مع مدرّس تختاره بنفسك."
      notice={
        teacher && (
          <p className="mb-5 rounded-2xl bg-primary-soft p-4 text-sm text-primary-ink">
            بعد إنشاء الحساب ستعود لصفحة المدرّس لإتمام الحجز.{" "}
            <Link href={`/teachers/${teacher}`} className="font-bold underline">
              العودة لصفحة المدرّس
            </Link>
          </p>
        )
      }
    >
      <StudentSignupForm
        schoolYears={schoolYears}
        regions={regions}
        schools={schools}
        teacherUuid={teacher}
        next={next}
        referralCode={sanitiseReferralCode(ref)}
      />
    </SignupFrame>
  );
}
