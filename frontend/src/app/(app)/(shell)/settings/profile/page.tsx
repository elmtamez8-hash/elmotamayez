"use client";

import { toast } from "sonner";
import { useCallback, useEffect, useRef, useState } from "react";

import { AccountPhotoCard } from "@/components/settings/AccountPhotoCard";
import { TeacherSchoolsCard } from "@/components/schools/TeacherSchoolsCard";
import {
  EMPTY_SCHOOL,
  SCHOOL_ERROR_KEYS,
  SchoolField,
  schoolKeys,
  type SchoolValue,
} from "@/components/schools/SchoolField";
import {
  DAYS,
  WeeklyAvailabilityEditor,
  type Slot,
} from "@/components/marketplace/WeeklyAvailabilityEditor";
import { Button } from "@/components/ui/Button";
import { Card } from "@/components/ui/Card";
import {
  CONTROL,
  MultiSelectField,
  NumberField,
  SelectField,
  TextareaField,
  TextField,
} from "@/components/ui/Field";
import { EmptyState } from "@/components/ui/states/EmptyState";
import { RowsSkeleton } from "@/components/ui/states/LoadingSkeleton";
import { api, fieldErrors } from "@/lib/api";
import {
  BLANK_TIME_MESSAGE,
  PAST_MIDNIGHT_MESSAGE,
  blankTimeIndex,
  endsBeforeStartIndex,
  toViewerSlot,
} from "@/lib/availability";
import { useAuth } from "@/lib/auth-context";
import { P, can } from "@/lib/permissions";
import { CoTeacherApplyButton } from "@/components/marketplace/CoTeacherApplyButton";
import { userMessage } from "@/lib/errors";
import {
  profileApi,
  type Faq,
  type StudentStudiesInput,
  type TeacherProfile,
} from "@/lib/profile";
import type {
  SchoolYearTrackOption,
  SignupSchool,
  SignupSchools,
} from "@/lib/public-api";
import { PageHeader } from "@/components/ui/PageHeader";
import { SectionHeading } from "@/components/ui/SectionHeading";
import {
  AcademicCapIcon,
  QuestionIcon,
  ScheduleIcon,
  UserIcon,
} from "@/components/icons";
import { arabicNumber } from "@/lib/numerals";
import { TEACHING_LANGUAGES } from "@/lib/teaching-languages";
import { useViewerTimeZone } from "@/lib/viewer-time-zone";

type Option = { slug: string; name: string };
/** `/signup/school-years` — the stage narrows the school list, and the tracks are the year's (spec 041). */
type SchoolYear = {
  slug: string;
  name: string;
  grade_level_slug: string;
  tracks?: SchoolYearTrackOption[];
};

/**
 * «ملفّي» — حيثُ يصفُ المدرّسُ نفسَه ويُصحِّحُ الطالبُ بياناتِه.
 *
 * ⚠️ لم تكنْ هذه الشاشةُ موجودةً إطلاقاً، بلَّغَ بذلكَ المستخدِمُ في ٢٠٢٦-٠٩-٠٦.
 * كلُّ ما تكتبُه الخطوةُ الثانيةُ من معالجِ الانضمام — المواد والمراحل واللغات
 * والشهادات والعنوان والوصف — كانَ يُكتَبُ **مرّةً واحدةً** ولا يُعدَّلُ بعدَها
 * إلّا من لوحةِ الإدارة؛ و`student_profiles` يُكتَبُ عندَ التسجيلِ ولا شيءَ بعدَه،
 * بينما طالبُ الصفِّ التاسعِ يصيرُ في العاشرِ بعدَ سنة.
 *
 * ⚠️ والدَّورُ يُقرأُ من الخادمِ لا من `platform_role`: الملفُّ هو ما يقولُ إن كانَ
 * ثَمَّ صفحةٌ عامّةٌ تُحرَّر، والدَّورُ يقولُ بماذا سجَّلَ صاحبُ الحسابِ نفسَه —
 * واشتقاقُ الجمهورِ في TypeScript هو عطبُ «تهجئتَينِ لسؤالٍ واحد» بعينِه.
 */
export default function ProfileSettingsPage() {
  const zone = useViewerTimeZone();
  const { user, refreshUser } = useAuth();
  const hasTeacherProfile = user?.teacher_profile_uuid != null;

  const [teacher, setTeacher] = useState<TeacherProfile | null>(null);
  const [subjects, setSubjects] = useState<Option[]>([]);
  const [stages, setStages] = useState<Option[]>([]);
  const [years, setYears] = useState<SchoolYear[]>([]);
  const [regions, setRegions] = useState<Option[]>([]);
  const [loading, setLoading] = useState(true);

  const [form, setForm] = useState({
    subjects: [] as string[],
    grade_levels: [] as string[],
    teaching_languages: [] as string[],
    qualifications: "",
    faqs: [] as Faq[],
    intro_video_url: "",
    years_experience: 0,
    headline: "",
    bio: "",
  });

  /*
   * ساعةُ الحائطِ عندَ المدرّس، لا UTC. التحويلُ عندَ التحميلِ وعندَ الحفظِ
   * وحدَهما — وموضعٌ ثالثٌ يحوّلُ هو الحالةُ التي أصلحها ٢٠٢٦-٠٩-٠٢.
   */
  const [slots, setSlots] = useState<Slot[]>([]);
  const [storedWeek, setStoredWeek] = useState<
    TeacherProfile["availability"] | null
  >(null);

  /*
   * ⚠️ THE WEEK AS STORED, AND THE WEEK ON THIS TEACHER'S CLOCK, ARE TWO STATES.
   * A row is wall-clock time on the clock it was saved from (`timezone`); the
   * editor shows it on the viewer's clock and saves it back stamped with that
   * clock. Converted in an effect keyed on the zone, so the week shown is always
   * on the same clock the save will name — the zone can arrive a render late
   * (the account's stored zone loads after the page).
   */
  const showWeek = useCallback(
    (stored: TeacherProfile["availability"], on: string) => {
      const week = stored.map((slot) => toViewerSlot(slot, on));

      setSlots(
        week.length > 0
          ? week
          : [{ day_of_week: 0, start_time: "16:00", end_time: "18:00" }],
      );
    },
    [],
  );
  const zoneRef = useRef(zone);

  // The zone can change once after the week loaded (the account's stored zone
  // arrives after the page): redraw the week on it, so it is the clock the save
  // will name. The first draw happens in `load`, in the same render as the
  // form, so nothing can be saved before the week is on the screen.
  useEffect(() => {
    if (zoneRef.current === zone) return;

    zoneRef.current = zone;

    if (storedWeek !== null) showWeek(storedWeek, zone);
  }, [storedWeek, zone, showWeek]);

  const [student, setStudent] = useState({
    school_year_slug: "",
    region_slug: "",
  });

  /*
   * Spec 041 · US4 — the school and the track, in a country where they are
   * asked (`school_required` on `/auth/me`).
   *
   * ⚠️ THE SCHOOL KEYS ARE SENT ONLY ONCE THE STUDENT TOUCHED THE SCHOOL (or a
   * new year moved them to another stage). The save is PARTIAL, and a sent school
   * key means «I am naming my school now» — so a student with no school, or one
   * whose suggestion is pending, saving only their region would otherwise be
   * refused, or would file their suggestion again.
   */
  const schoolAsked = user?.student_profile?.school_required === true;
  const [schools, setSchools] = useState<SignupSchool[]>([]);
  const [school, setSchool] = useState<SchoolValue>(EMPTY_SCHOOL);
  const [schoolTouched, setSchoolTouched] = useState(false);

  const [fields, setFields] = useState<Record<string, string>>({});
  const [saving, setSaving] = useState(false);

  const load = useCallback(async () => {
    setLoading(true);

    /*
     * ⚠️ THE TEACHER READ IS ALLOWED TO 403 AND THE PAGE STAYS FINE. A student
     * opening this page gets a refusal here by design, and an error banner about
     * a teacher profile would be noise on a page that is working correctly for
     * them — the same swallow `PublicProfileUrlCard` documents.
     *
     * ⛔ AND IT IS NOT ASKED AT ALL WHEN THE ANSWER IS KNOWN (2026-09-26): a
     * workspace owner with no teacher profile took a 403 here on every visit.
     * `teacher_profile_uuid` on `/auth/me` is the very relation this route
     * refuses on (`$user->teacherProfile`), so null means «403», in advance.
     */
    const mine = hasTeacherProfile
      ? await profileApi.teacher().catch(() => null)
      : null;

    setTeacher(mine);

    if (mine !== null) {
      setForm({
        subjects: mine.subjects,
        grade_levels: mine.grade_levels,
        teaching_languages: mine.teaching_languages,
        qualifications: mine.qualifications.join("\n"),
        faqs: mine.faqs,
        intro_video_url: mine.intro_video_url ?? "",
        years_experience: mine.years_experience ?? 0,
        headline: mine.headline ?? "",
        bio: mine.bio ?? "",
      });

      /*
       * ⚠️ `‎/signup/*`, NOT `‎/marketplace/*`. The marketplace lists drop every
       * entry with no publicly listed teacher — right for a filter bar and a
       * CIRCULAR LOCK here: the only subject a teacher is missing from the list
       * is the one nobody teaches yet, which is exactly the one they are adding.
       */
      /*
       * ⚠️ `{ data }`, NEVER A BARE ARRAY. `request()` in `lib/api.ts` wraps a
       * top-level array into `{ data: [...] }` on purpose — the API disables
       * resource wrapping, and the pages expect the envelope. Typing the call as
       * `Option[]` compiles perfectly and then explodes at runtime on `.map`,
       * because a cast is not a check: found by opening the page, after a
       * component test whose own fake returned the shape I had assumed.
       */
      const [s, g] = await Promise.all([
        api.get<{ data: Option[] }>("/signup/subjects"),
        api.get<{ data: Option[] }>("/signup/grade-levels"),
      ]);

      setSubjects(s.data);
      setStages(g.data);

      /*
       * ⚠️ وأسبوعٌ فارغٌ يُبدَأُ بصفٍّ واحدٍ لا بلا شيء: أزرارُ «أضف» تشتقُّ
       * من الصفِّ الأخير، فقائمةٌ فارغةٌ تتركُ المدرّسَ بلا طريقٍ لإضافةِ أوّلِه.
       */
      setStoredWeek(mine.availability);
      showWeek(mine.availability, zoneRef.current);
    }

    if (user?.student_profile != null) {
      const profile = user.student_profile;

      setStudent({
        school_year_slug: profile.school_year_slug ?? "",
        region_slug: profile.region_slug ?? "",
      });
      setSchool({
        ...EMPTY_SCHOOL,
        school_uuid: profile.school?.uuid ?? "",
        school_year_track_slug: profile.school_year_track?.slug ?? "",
      });
      setSchoolTouched(false);

      /*
       * ⚠️ A FAILED SCHOOL LIST IS AN EMPTY ONE, never a broken page (A6): the
       * student can still type their school's name, and their year and region
       * still save.
       */
      const noSchools: SignupSchools = { required_countries: [], schools: [] };
      const [y, r, s] = await Promise.all([
        api.get<{ data: SchoolYear[] }>("/signup/school-years"),
        api.get<{ data: Option[] }>("/marketplace/regions"),
        profile.school_required === true
          ? api.get<SignupSchools>("/signup/schools").catch(() => noSchools)
          : Promise.resolve(noSchools),
      ]);

      setYears(y.data);
      setRegions(r.data);

      /*
       * ⚠️ THE SCHOOL THE STUDENT HOLDS MAY BE MISSING FROM THE LIST — the
       * platform hid it, and a hidden school keeps its linked students (US5-2).
       * Put it back for this student alone, or the field would read empty and
       * look as if their school had been lost. The server accepts it resent.
       */
      const held = profile.school;
      const stage =
        y.data.find((year) => year.slug === profile.school_year_slug)
          ?.grade_level_slug ?? profile.grade_level_slug ?? "";
      const list = s.schools ?? [];

      setSchools(
        held !== null &&
          held !== undefined &&
          !list.some((entry) => entry.uuid === held.uuid)
          ? [
              ...list,
              {
                uuid: held.uuid,
                name: held.name,
                country: profile.school_country ?? "",
                stages: [stage],
              },
            ]
          : list,
      );
    }

    setLoading(false);
  }, [user?.student_profile, hasTeacherProfile, showWeek]);

  useEffect(() => {
    void load();
  }, [load]);

  /*
  | ⚠️ A TOAST, NOT A BANNER AT THE TOP OF THE DOCUMENT — reported 2026-09-09.
  | This page is long: the availability editor sits near the bottom, and its
  | «لا يمكن أن تتداخل فترتان في اليوم نفسه» was rendered above the heading,
  | metres above the control that provoked it. The teacher pressed save, nothing
  | visible happened, and they concluded the button was broken. A toast is
  | `position: fixed`, so it is in the viewport wherever the page is scrolled —
  | which is the whole of the fix; the sentence itself is unchanged.
  |
  | ⚠️ AND THE 422 BRANCH TOASTS TOO. It used to set the field messages and show
  | nothing else, so a refusal about a field off the bottom of the screen was
  | silent in exactly the same way — the banner was never the only door onto this
  | defect. The toast says WHERE to look and the field still carries the reason;
  | putting the reason itself in the toast would be «انتهت جلستك» under a list of
  | subjects, which is why the two were separated in the first place.
  |
  | ⚠️ Errors are given ten seconds, not sonner's four. An Arabic sentence
  | explaining a clash needs longer to read than a confirmation does, and this
  | one is the only record of why the save did not happen.
  */
  const save = async (task: Promise<unknown>) => {
    setSaving(true);
    setFields({});

    try {
      await task;
      toast.success("حُفِظت بياناتك، وهي منشورة الآن.");
    } catch (err: unknown) {
      const found = fieldErrors(err);

      if (Object.keys(found).length > 0) {
        setFields(found);
        toast.error("لم يُحفظ التغيير", {
          description: "راجع الحقول المميّزة بالأحمر في النموذج.",
          duration: 10000,
        });
      } else {
        toast.error("لم يُحفظ التغيير", {
          description: userMessage(err),
          duration: 10000,
        });
      }
    } finally {
      setSaving(false);
    }
  };

  if (loading) return <RowsSkeleton />;

  const hasProfile = teacher !== null || user?.student_profile != null;

  const chosenYear = years.find((year) => year.slug === student.school_year_slug);
  const yearTracks = chosenYear?.tracks ?? [];

  /*
   * A new year: its own tracks, so the old track goes; and a new STAGE narrows
   * the school list differently, so the school picked for the old one goes too
   * (and the school keys will be sent). A name the student chose to type stays.
   */
  const setYear = (slug: string) => {
    const before = chosenYear?.grade_level_slug;
    const after = years.find((year) => year.slug === slug)?.grade_level_slug;

    setStudent({ ...student, school_year_slug: slug });

    if (!schoolAsked) return;

    if (before !== after) {
      setSchool((current) => ({
        ...current,
        school_uuid: "",
        school_year_track_slug: "",
        school_name: current.typing ? current.school_name : "",
      }));
      setSchoolTouched(true);
    } else {
      setSchool((current) => ({ ...current, school_year_track_slug: "" }));
    }
  };

  /** The partial body: the year and the region, and the school only when touched. */
  const studentBody = (): StudentStudiesInput => {
    if (!schoolAsked) return student;

    const keys = schoolKeys(school, yearTracks.length > 0);

    if (!schoolTouched) {
      delete keys.school_uuid;
      delete keys.school_name;
    }

    return { ...student, ...keys };
  };

  const schoolErrors = Object.fromEntries(
    SCHOOL_ERROR_KEYS.filter((key) => fields[key] !== undefined).map((key) => [
      key,
      fields[key],
    ]),
  );

  return (
    <div className="space-y-8">
      <PageHeader Icon={UserIcon} title="ملفّي" />

      {/*
        ⚠️ **الصورةُ لكلِّ حساب، وحجبُها خلفَ «هل لك ملفّ؟» كانَ يُغلِقُ الشاشةَ
        في وجهِ وليِّ الأمر** (بلاغُ ٢٠٢٦-٠٩-٠٨). و`‎/me/photo` بابٌ على مستوى
        الحسابِ بلا صلاحيّةٍ ولا مُعامِلِ مسار — الخادمُ يقبلُه من كلِّ من دخل —
        فالمنعُ كانَ في الشاشةِ وحدَها: وليُّ أمرٍ يفتحُ «ملفّي» فيقرأُ «لا بيانات
        إضافية لهذا الحساب» ولا يجدُ حتّى صورتَه. وهو الآن **أوّلُ بندٍ في قائمةِ
        الحساب**، فالبابُ المغلقُ صارَ أوّلَ ما يُطرَق.

        ⚠️ والجملةُ البديلةُ تصفُ **ما ينقُصُ لا الشاشةَ كلَّها**: «لا ملفَّ
        عامّاً» جملةٌ صحيحةٌ عن وليِّ أمرٍ يستطيعُ مع ذلك تغييرَ صورتِه هنا.
      */}
      <AccountPhotoCard
        initialUrl={teacher?.photo_url ?? user?.photo_url ?? null}
        name={user?.name ?? "؟"}
      />

      {/* An invited co-teacher (settlement but not the owner's roles.manage)
          had no way to a profile, so their courses never reached the
          marketplace (co-teacher journey 2026-10-22). */}
      {!hasProfile &&
      can(user, P.settlementStatement) &&
      !can(user, P.rolesManage) ? (
        <EmptyState
          title="لا ملفّ تدريسي لك بعد"
          description="تُعرض كورساتك في السوق باسمك حين يكون لك ملفّ تدريسي معتمد. قدّم طلبك، فيراجعه فريق المنصّة، وتُحتسب حصصك بعد اعتماده بسعرك أنت."
          action={<CoTeacherApplyButton />}
        />
      ) : (
        !hasProfile && (
          <EmptyState
            title="لا ملفّ عامّ لهذا الحساب"
            description="الملفّ العامّ لمن يدرّس أو يدرس على المنصّة. صورتك واسمك فوق، وبقيّة بياناتك في صفحة الإعدادات."
          />
        )
      )}

      {teacher !== null && (
        <Card as="section">
          <div className="mb-4">
            <SectionHeading
              id="profile-public"
              Icon={UserIcon}
              title="ملفك العام"
              description="هذا ما يقرأه الطالب وولي أمره على صفحتك. التعديل يظهر فوراً."
            />
          </div>

          <form
            className="space-y-5"
            onSubmit={(event) => {
              event.preventDefault();

              void save(
                profileApi
                  .saveTeacher({
                    subjects: form.subjects,
                    grade_levels: form.grade_levels,
                    teaching_languages: form.teaching_languages,
                    // سطرٌ لكلِّ شهادة: حقلٌ واحدٌ بفواصلَ يجعلُ شهادةً فيها فاصلةٌ
                    // شهادتَين.
                    qualifications: form.qualifications
                      .split("\n")
                      .map((line) => line.trim())
                      .filter((line) => line !== ""),
                    /*
                     * ⚠️ الصفوفُ الفارغةُ تُسقَطُ هنا لا على الخادم: زرُّ «أضف
                     * سؤالاً» يفتحُ صفّاً فارغاً، فمدرّسٌ ضغطَه ثمّ عدلَ عن الكتابةِ
                     * كانَ سيُجابُ ٤٢٢ عن حقلٍ لم يقصدْ ملأَه أصلاً.
                     */
                    faqs: form.faqs.filter(
                      (faq) =>
                        faq.question.trim() !== "" || faq.answer.trim() !== "",
                    ),
                    intro_video_url:
                      form.intro_video_url.trim() === ""
                        ? null
                        : form.intro_video_url.trim(),
                    years_experience: Number(form.years_experience),
                    headline: form.headline,
                    bio: form.bio,
                  })
                  .then(setTeacher),
              );
            }}
          >
            {/* ⚠️ THREE `MultiSelectField`s, NOT WALLS OF CHIPS. Nine subjects,
                four stages and three languages laid out as toggle chips is a
                screenful of controls that all look alike, and a teacher scrolls
                past their own answer looking for the next question. The kit's
                control shows the chosen ones as a sentence and keeps the list
                behind one press — and it is `MultiSelectField` rather than
                `<select multiple>` for the reason written on the component: a
                plain click in the native control REPLACES the selection. */}
            <MultiSelectField
              id="subjects"
              label="المواد التي تدرّسها"
              error={fields.subjects}
              required
              placeholder="اختر المواد"
              value={form.subjects}
              onChange={(subjects) => setForm({ ...form, subjects })}
              options={subjects.map((subject) => ({
                value: subject.slug,
                label: subject.name,
              }))}
            />

            <MultiSelectField
              id="grade_levels"
              label="المراحل التي تدرّس لها"
              error={fields.grade_levels}
              required
              placeholder="اختر المراحل"
              value={form.grade_levels}
              onChange={(grade_levels) => setForm({ ...form, grade_levels })}
              options={stages.map((stage) => ({
                value: stage.slug,
                label: stage.name,
              }))}
            />

            <MultiSelectField
              id="teaching_languages"
              label="لغات التدريس"
              error={fields.teaching_languages}
              required
              placeholder="اختر اللغات"
              value={form.teaching_languages}
              onChange={(teaching_languages) =>
                setForm({ ...form, teaching_languages })
              }
              options={TEACHING_LANGUAGES.map((language) => ({
                value: language.value,
                label: language.label,
              }))}
            />

            <TextField
              id="headline"
              label="سطر تعريفي"
              value={form.headline}
              onChange={(value) => setForm({ ...form, headline: value })}
              error={fields.headline}
              hint="سطر واحد يظهر تحت اسمك، حتى 150 حرفاً."
              required
            />

            {/* `TextareaField` for the reason the selects below moved to
                `SelectField`: a hand-rolled control is a second spelling of the
                kit's own padding, border and focus ring, and it drifts from
                them at the first token anybody changes. */}
            <TextareaField
              id="bio"
              label="نبذة عنك"
              value={form.bio}
              onChange={(value) => setForm({ ...form, bio: value })}
              rows={6}
              error={fields.bio}
            />

            <TextareaField
              id="qualifications"
              label="الشهادات والمؤهلات"
              hint="شهادة في كل سطر."
              value={form.qualifications}
              onChange={(value) => setForm({ ...form, qualifications: value })}
              rows={4}
              error={fields.qualifications}
            />

            {/* ⚠️ حقلُ رابطٍ لا رفعُ ملفّ: لا مسارَ رفعٍ ولا قرارَ تخزينٍ ولا فاتورةَ
                ترميزٍ لدقيقةٍ واحدة، والمدرّسُ يملكُ الفيديو على يوتيوبَ سلفاً.
                والتسميةُ تجمعُ الوجهَين اللذَين طلبَهما المستخدِم — تعريفٌ أو حصّةٌ
                تجريبيّة — لأنّ كليهما رابطُ فيديو واحد. */}
            <TextField
              id="intro_video_url"
              label="فيديو تعريفي أو حصة تجريبية"
              value={form.intro_video_url}
              onChange={(value) => setForm({ ...form, intro_video_url: value })}
              error={fields.intro_video_url}
              hint="رابط من يوتيوب أو فيميو. يظهر أعلى تبويب «نبذة» في صفحتك العامة."
            />

            {/*
              ⚠️ **هنا يكتبُ المدرّسُ أسئلتَه الشائعة** (طلبُ ٢٠٢٦-٠٩-٠٨). والمرساةُ
              `#faqs` هي ما تقصدُه بطاقةُ اللوحة، فالرابطُ يهبطُ على القسمِ نفسِه لا
              على رأسِ صفحةٍ طويلة.

              وداخلَ النموذجِ نفسِه لا في نموذجٍ ثانٍ: `PUT /teacher/profile` يستبدلُ
              الملفَّ كاملاً في كلِّ حفظ، فنموذجٌ ثانٍ يُرسِلُ الأسئلةَ وحدَها كانَ
              سيمسحُ ما في الحقولِ فوقَه.
            */}
            <fieldset
              id="faqs"
              className="scroll-mt-24 rounded-2xl border border-line p-4"
            >
              <legend className="flex items-center gap-2 px-2 text-sm font-semibold text-ink">
                <QuestionIcon className="h-4 w-4 text-primary-ink" />
                الأسئلة الشائعة
              </legend>

              <p className="mb-4 text-sm text-ink-muted">
                ما يسأله الطالب أو ولي أمره قبل الاشتراك — مدة الحصة، الواجبات،
                طريقة التواصل. تظهر في تبويب «أسئلة شائعة» على صفحتك العامة.
              </p>

              {form.faqs.length === 0 && (
                <p className="mb-4 text-sm text-ink-muted">
                  لم تضف أي سؤال بعد.
                </p>
              )}

              <div className="space-y-4">
                {form.faqs.map((faq, index) => (
                  <div
                    /* ⚠️ المفتاحُ هو الترتيبُ عمداً: الصفُّ لا معرِّفَ له، ونصُّ
                       السؤالِ يتغيّرُ عندَ كلِّ حرفٍ يُكتَب — فمفتاحٌ منه يُعيدُ
                       بناءَ الحقلِ ويفقدُ التركيزَ بعدَ كلِّ ضغطةِ مفتاح. */
                    key={index}
                    className="space-y-3 rounded-2xl border border-line p-3"
                  >
                    <TextField
                      id={`faq-question-${index}`}
                      // ⚠️ أرقامٌ عربيّةٌ هنديّة: الواجهةُ عربيّةٌ كلُّها، ورقمٌ
                      // لاتينيٌّ في تسميةِ حقلٍ يقرؤُه القارئُ الآليُّ بلغةٍ أخرى.
                      label={`السؤال ${arabicNumber(index + 1)}`}
                      value={faq.question}
                      onChange={(value) =>
                        setForm({
                          ...form,
                          faqs: form.faqs.map((row, at) =>
                            at === index ? { ...row, question: value } : row,
                          ),
                        })
                      }
                      error={fields[`faqs.${index}.question`]}
                    />

                    <TextareaField
                      id={`faq-answer-${index}`}
                      label="الإجابة"
                      value={faq.answer}
                      onChange={(value) =>
                        setForm({
                          ...form,
                          faqs: form.faqs.map((row, at) =>
                            at === index ? { ...row, answer: value } : row,
                          ),
                        })
                      }
                      rows={3}
                      error={fields[`faqs.${index}.answer`]}
                    />

                    <Button
                      type="button"
                      variant="ghost"
                      onClick={() =>
                        setForm({
                          ...form,
                          faqs: form.faqs.filter((_, at) => at !== index),
                        })
                      }
                    >
                      احذف هذا السؤال
                    </Button>
                  </div>
                ))}
              </div>

              {/* ⚠️ `type="button"`: زرٌّ عارٍ داخلَ نموذجٍ افتراضُه `submit`، فأوّلُ
                  ضغطةٍ على «أضف» كانت ستحفظُ الملفَّ بدلَ أن تفتحَ صفّاً. */}
              {/* الهامشُ على الغلافِ لا على الزرّ: `Button` لا يأخذُ `className`
                  حرّاً — المظهرُ طقمٌ مغلقٌ من الأنماط. */}
              <div className="mt-4">
                <Button
                  type="button"
                  variant="secondary"
                  disabled={form.faqs.length >= 20}
                  onClick={() =>
                    setForm({
                      ...form,
                      faqs: [...form.faqs, { question: "", answer: "" }],
                    })
                  }
                >
                  أضف سؤالاً
                </Button>
              </div>
            </fieldset>

            {/* `NumberField`, never `TextField type="number"` — the union does
                not carry it, deliberately: one spelling per control, or the two
                drift screen by screen. */}
            <NumberField
              id="years_experience"
              label="سنوات الخبرة"
              value={String(form.years_experience)}
              onChange={(value) =>
                setForm({ ...form, years_experience: Number(value) })
              }
              error={fields.years_experience}
              min={0}
              max={60}
              required
            />

            <Button type="submit" loading={saving} loadingLabel="جارٍ الحفظ…">
              احفظ ملفي
            </Button>
          </form>
        </Card>
      )}

      {/* Spec 041 · US7 — «مدارسي». Its own load and its own «saved»; the
          teacher's «كتب مدارسي» empty state links to its anchor. */}
      {teacher !== null && <TeacherSchoolsCard />}

      {teacher !== null && (
        <Card as="section">
          <div className="mb-4">
            <SectionHeading
              id="profile-availability"
              Icon={ScheduleIcon}
              title="مواعيدي الأسبوعية"
              description={
                <>
                  الساعات التي يُحجَز فيها عندك. منها تُولَّد حصص مجموعاتك،
                  وعليها يُرفَض طلب الحصة الخاصة خارجها، وهي ما تعرضه صفحتك
                  العامة. بتوقيتك أنت.
                </>
              }
            />
          </div>

          <form
            className="space-y-4"
            onSubmit={(event) => {
              event.preventDefault();

              /*
               * ⚠️ الساعاتُ تُرسَلُ كما كتبَها المدرّسُ ومعها اسمُ ساعتِه — لا
               * تحويلَ (٢٠٢٦-٠٩-٢٥). ونافذةٌ تعبُرُ منتصفَ ليلِه لا تُخزَّنُ صفّاً
               * واحداً، فالسؤالُ يُطرحُ هنا لتُقالَ الجملةُ الصّحيحة.
               */
              // A cleared time is "" and would be stored as midnight.
              if (blankTimeIndex(slots) !== -1) {
                setFields({ availability: BLANK_TIME_MESSAGE });

                return;
              }

              const straddling = endsBeforeStartIndex(slots);

              if (straddling !== -1) {
                setFields({
                  availability: `فترة ${DAYS[slots[straddling].day_of_week]}: ${PAST_MIDNIGHT_MESSAGE}`,
                });

                return;
              }

              void save(profileApi.saveAvailability(slots, zone));
            }}
          >
            <WeeklyAvailabilityEditor
              slots={slots}
              onChange={setSlots}
              controlClassName={`${CONTROL} border-line`}
              disabled={saving}
            />

            {fields.availability && (
              <p className="text-sm text-danger-ink">{fields.availability}</p>
            )}

            <Button type="submit" loading={saving} loadingLabel="جارٍ الحفظ…">
              احفظ مواعيدي
            </Button>
          </form>
        </Card>
      )}

      {user?.student_profile != null && (
        <Card as="section">
          <div className="mb-4">
            <SectionHeading
              id="profile-study"
              Icon={AcademicCapIcon}
              title="بياناتي الدراسية"
              description={
                schoolAsked
                  ? "صفّك ومنطقتك ومدرستك. مرحلتك تُحسب من صفّك، فلا تُكتب بجانبه."
                  : "صفّك ومنطقتك. مرحلتك تُحسب من صفّك، فلا تُكتب بجانبه."
              }
            />
          </div>

          <form
            className="space-y-4"
            onSubmit={(event) => {
              event.preventDefault();
              /*
               * ⚠️ AND THE SESSION'S USER IS READ BACK AFTERWARDS. The form is
               * filled from `user.student_profile`, which nothing refreshed — so
               * the saved year sat in the database while the account in memory
               * still held the old one, and the next load of this form (or a
               * second save from it) put the old value straight back.
               */
              void save(
                profileApi.saveStudent(studentBody()).then(() => refreshUser()),
              );
            }}
          >
            {/*
              ⚠️ `SelectField`, NEVER `Field` WRAPPED ROUND A BARE `Select`.
              `Select` is the chevron and the icon lane and NOTHING ELSE — it
              takes its whole appearance from the `className` its caller passes,
              so mounting it without one produced a browser-default control:
              smaller than every other field on the platform, with no border and
              no background, and an option list the browser painted white while
              the page's own light text stayed on it. `SelectField` is the paired
              form that applies `CONTROL` and the error border, which is what
              every other screen in the product uses.
            */}
            <SelectField
              id="school_year_slug"
              label="الصف الدراسي"
              placeholder="اختر الصف"
              value={student.school_year_slug}
              onChange={setYear}
              options={years.map((year) => ({
                value: year.slug,
                label: year.name,
              }))}
              error={fields.school_year_slug}
              required
            />

            <SelectField
              id="region_slug"
              label="المنطقة"
              placeholder="اختر المنطقة"
              value={student.region_slug}
              onChange={(value) =>
                setStudent({ ...student, region_slug: value })
              }
              options={regions.map((region) => ({
                value: region.slug,
                label: region.name,
              }))}
              error={fields.region_slug}
              required
            />

            {schoolAsked && (
              <SchoolField
                schools={schools}
                gradeLevelSlug={chosenYear?.grade_level_slug ?? ""}
                country={user?.student_profile?.school_country ?? ""}
                tracks={yearTracks}
                value={school}
                onChange={(next) => {
                  setSchool(next);
                  setSchoolTouched(true);
                }}
                errors={schoolErrors}
                required={false}
              />
            )}

            {/*
              ⛔ تاريخُ الميلادِ ورقمُ وليِّ الأمرِ ليسا هنا عمداً: الأوّلُ يقودُ
              بوّابةَ موافقةِ وليِّ الأمرِ وكنسةَ بلوغِ الرشد، والثاني هو العنوانُ
              الذي تُطلَبُ عليه تلكَ الموافقة — فبابٌ يفتحُه القاصرُ لنفسِه
              يُبطِلُ البوّابةَ من داخلِها. تغييرُهما يمرُّ بالدعم.
            */}
            <p className="text-xs text-ink-muted">
              لتغيير تاريخ الميلاد أو رقم ولي الأمر، تواصل مع الدعم — يُبنى
              عليهما إذنُ ولي الأمر.
            </p>

            <Button type="submit" loading={saving} loadingLabel="جارٍ الحفظ…">
              احفظ بياناتي
            </Button>
          </form>
        </Card>
      )}
    </div>
  );
}
