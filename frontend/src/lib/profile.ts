import { api } from "@/lib/api";
import type { User } from "@/lib/types";

/**
 * ما يصفُ به المدرّسُ نفسَه، ومصدرُه `GET /teacher/profile`.
 *
 * ⚠️ الحقولُ تُقرأُ من الخادمِ ولا تُشتقُّ من `platform_role`: الدَّورُ يقولُ بماذا
 * سجَّلَ صاحبُ الحسابِ نفسَه، والملفُّ يقولُ هل ثَمَّ صفحةٌ عامّةٌ تُحرَّر. وحسابٌ
 * بلا ملفٍّ يُجابُ ٤٠٣، وهو ما تبتلعُه الشاشةُ لترسمَ لا شيء.
 */
export type TeacherProfile = {
  slug: string | null;
  is_publicly_listed: boolean;
  workspace_participates_in_marketplace: boolean;
  photo_url: string | null;
  headline: string | null;
  bio: string | null;
  years_experience: number | null;
  qualifications: string[];
  /**
   * ⚠️ كانَ الخادمُ يُرسِلُ `[]` مكتوبةً حرفيّاً في المورد — مفتاحٌ صحيحٌ وفارغٌ
   * إلى الأبد. صارَ عموداً في ٢٠٢٦-٠٩-٠٨، والمدرّسُ يكتبُه من «ملفّي».
   */
  faqs: Faq[];
  /** رابطُ يوتيوبَ أو فيميو كما كتبَه صاحبُه؛ `videoEmbedUrl` هو من يبني الإطار. */
  intro_video_url: string | null;
  teaching_languages: string[];
  subjects: string[];
  grade_levels: string[];
  /**
   * الجدولُ الأسبوعيُّ بساعاتِ المدرّسِ على ساعتِه (`H:i:s`) ومعها اسمُ ساعتِه
   * (٢٠٢٦-٠٩-٢٥) — يُعرَضُ على ساعةِ القارئِ بـ`toViewerSlot`، ويُحفَظُ كما
   * كُتِبَ مع منطقةِ الحافظ. لا تحويلَ عندَ الحفظ.
   */
  availability: Array<{ day_of_week: number; start_time: string; end_time: string; timezone: string }>;
};

export type Faq = { question: string; answer: string };

export type TeacherProfileInput = {
  subjects: string[];
  grade_levels: string[];
  teaching_languages: string[];
  qualifications: string[];
  faqs: Faq[];
  intro_video_url: string | null;
  years_experience: number;
  headline: string;
  bio: string;
};

/** `PATCH /me/student-profile` — every key optional (spec 041 · A6). */
export type StudentStudiesInput = {
  school_year_slug?: string;
  region_slug?: string;
  school_uuid?: string;
  school_name?: string;
  school_year_track_slug?: string;
};

export const profileApi = {
  teacher: () => api.get<TeacherProfile>("/teacher/profile"),

  saveTeacher: (body: TeacherProfileInput) =>
    api.put<TeacherProfile>("/teacher/profile", body),

  /**
   * ⚠️ الأسبوعُ كاملاً في كلِّ حفظ، لا فرقاً: `SetAvailability` يستبدِلُ ولا
   * يدمجُ — ودمجٌ هنا يتركُ نافذةً حذفَها المدرّسُ قابلةً للحجز.
   * والأوقاتُ كما كتبَها المدرّسُ على ساعتِه، و`timezone` اسمُ تلكَ الساعة
   * (مطلوبٌ على الخادم) — فلا تحويلَ هنا ولا هناك.
   */
  saveAvailability: (
    availability: Array<{ day_of_week: number; start_time: string; end_time: string }>,
    timezone: string,
  ) => api.put<TeacherProfile>("/teacher/availability", { availability, timezone }),

  /**
   * ⚠️ PARTIAL (spec 041 · research A6): a key left out stays as it is. The
   * settings form sends the year and the region, and the school keys only when
   * the student touched the school; the dashboard card sends the school keys
   * alone. Sending an EMPTY school key is a refusal, so leave it out instead.
   */
  saveStudent: (body: StudentStudiesInput) =>
    api.patch<User>("/me/student-profile", body),

  /**
   * ⚠️ بابٌ واحدٌ للدَّورَين، والعمودُ الذي يُكتَبُ يتبعُ الملفَّ لا الطلب. ولا
   * يُرسَلُ اسمُ عمود: الخادمُ يعرفُ أيَّ ملفٍّ لصاحبِ الجلسة، وعميلٌ يُسمّي عموداً
   * هو عميلٌ يستطيعُ أن يُخطئَ في تسميتِه.
   */
  savePhoto: (file: File) => {
    const form = new FormData();

    form.append("photo", file);

    return api.upload<{ photo_url: string | null }>("/me/photo", form);
  },

  removePhoto: () => api.delete<{ photo_url: string | null }>("/me/photo"),
};
