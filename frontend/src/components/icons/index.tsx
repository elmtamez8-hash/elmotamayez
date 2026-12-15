/**
 * The project's icon vocabulary, mapped onto Tabler Icons (MIT).
 *
 * Why a mapping layer rather than importing IconBrandWhatsapp everywhere:
 * components name what the icon *means* (CheckIcon, BankIcon), so swapping the
 * underlying set later is one edit here instead of a grep across the tree — and
 * a reviewer can see the whole icon vocabulary in one screen.
 *
 * Tabler ships ES modules and every icon is its own component, so re-exporting
 * named imports stays tree-shakable — nothing here pulls in the other 5,900.
 * Each `wrap()` below is marked `/*#__PURE__*\/`; without it the bundler keeps
 * all of them (and their Tabler icons) wherever one icon is imported.
 *
 * Accessibility: icons are decorative by default. They sit beside text that
 * already says what they mean, and announcing them again is noise. Pass `title`
 * only when the icon is the sole label — Tabler then renders a <title> and the
 * element takes an accessible name.
 */
import {
  IconAbc,
  IconPlus,
  IconFileImport,
  IconFiles,
  IconLayoutDashboard,
  IconPresentation,
  IconTool,
  IconAlertTriangle,
  IconAtom,
  IconArrowUp,
  IconBell,
  IconBook2,
  IconBrandInstagram,
  IconBrandWhatsapp,
  IconBrandX,
  IconBrandYoutube,
  IconBuilding,
  IconBuildingBank,
  IconCalendarCheck,
  IconChalkboard,
  IconHash,
  IconCalendarEvent,
  IconCalendarTime,
  IconCalendarWeek,
  IconCertificate,
  IconClock,
  IconClockHour4,
  IconMicrophone,
  IconPlayerPause,
  IconPlayerPlay,
  IconChartHistogram,
  IconEraser,
  IconEye,
  IconEyeOff,
  IconBarbell,
  IconChartLine,
  IconCheck,
  IconCopy,
  IconUpload,
  IconCreditCard,
  IconGift,
  IconTrophy,
  IconChevronDown,
  IconChevronLeft,
  IconChevronRight,
  IconChevronUp,
  IconChecklist,
  IconClipboardList,
  IconLock,
  IconClipboardText,
  IconDatabase,
  IconDeviceDesktop,
  IconDna,
  IconCoins,
  IconDiscountOff,
  IconFeather,
  IconFileText,
  IconPencil,
  IconSend,
  IconFlask,
  IconHome,
  IconHourglass,
  IconWorld,
  IconInfinity,
  IconInfoCircle,
  IconHelpCircle,
  IconListDetails,
  IconSparkles,
  IconLanguage,
  IconLogout,
  IconMath,
  IconMicroscope,
  IconMenu2,
  IconMessageCircle,
  IconMoon,
  IconMoonStars,
  IconReceipt2,
  IconReceiptOff,
  IconReceiptRefund,
  IconRepeatOff,
  IconBuildingMosque,
  IconDownload,
  IconExternalLink,
  IconPrinter,
  IconSchool,
  IconSearch,
  IconSettings,
  IconShieldCheck,
  IconRosetteDiscountCheckFilled,
  IconShieldLock,
  IconPackage,
  IconShoppingBag,
  IconStarFilled,
  IconSun,
  IconSunrise,
  IconSunset2,
  IconTag,
  IconTrash,
  IconUser,
  IconUserPlus,
  IconUserSearch,
  IconUsers,
  IconUsersGroup,
  IconVocabulary,
  IconWallet,
  IconX,
  type Icon as TablerIcon,
  IconWriting,
  IconBulb,
  IconCalendarPlus,
  IconClockPlus,
  IconRobot,
  IconRefresh,
  IconTruck,
  IconTruckReturn,
  IconArrowBackUp,
  IconArrowForwardUp,
  IconBlockquote,
  IconQuote,
  IconBold,
  IconCode,
  IconH2,
  IconH3,
  IconItalic,
  IconLink,
  IconLinkOff,
  IconList,
  IconListNumbers,
  IconSeparatorHorizontal,
  IconSourceCode,
  IconArrowDown,
  IconBalloon,
  IconCircleX,
  IconCircles,
  IconConfetti,
  IconEgg,
  IconApple,
  IconGavel,
  IconHeart,
  IconMoodHappy,
  IconMusic,
  IconPlane,
  IconRectangleVerticalFilled,
  IconSpeakerphone,
  IconThumbUp,
  IconWall,
  IconWand,
} from "@tabler/icons-react";

export type IconProps = {
  className?: string;
  /** Set only when the icon carries meaning no adjacent text conveys. */
  title?: string;
};

/**
 * Tabler defaults to size={24}, which fights a `className="h-4 w-4"` by setting
 * width/height attributes the class then has to override. Dropping size to
 * undefined lets the class win outright.
 */
function wrap(Base: TablerIcon, fallback: string) {
  return function Wrapped({ className = fallback, title }: IconProps) {
    return (
      <Base
        className={className}
        title={title}
        aria-hidden={title ? undefined : true}
        focusable="false"
        size={undefined}
        stroke={1.7}
      />
    );
  };
}

export const CheckIcon = /*#__PURE__*/ wrap(IconCheck, "h-4 w-4");
export const ArrowUpIcon = /*#__PURE__*/ wrap(IconArrowUp, "h-5 w-5");

export const WhatsAppIcon = /*#__PURE__*/ wrap(IconBrandWhatsapp, "h-6 w-6");
export const XIcon = /*#__PURE__*/ wrap(IconBrandX, "h-5 w-5");
export const InstagramIcon = /*#__PURE__*/ wrap(IconBrandInstagram, "h-5 w-5");
export const YouTubeIcon = /*#__PURE__*/ wrap(IconBrandYoutube, "h-5 w-5");

/** Manual bank transfer — the only payment method in the MVP. */
export const BankIcon = /*#__PURE__*/ wrap(IconBuildingBank, "h-5 w-5");

/*
 * The transfer destination's own fields.
 *
 * `AccountNumberIcon` draws the same glyph as `CertificateNumberIcon` and is a
 * separate export on purpose: this file's job is that a component names what an
 * icon MEANS, so a bank account borrowing the certificate's name is how the two
 * stop being separable the day either one changes.
 */
export const AccountNumberIcon = /*#__PURE__*/ wrap(IconHash, "h-4 w-4");
export const IbanIcon = /*#__PURE__*/ wrap(IconCreditCard, "h-4 w-4");
export const CopyIcon = /*#__PURE__*/ wrap(IconCopy, "h-4 w-4");

/** رفعُ إيصالِ التحويل — الفعلُ الوحيدُ الذي يملكُه الدافعُ على صفِّ طلبِه. */
export const UploadIcon = /*#__PURE__*/ wrap(IconUpload, "h-4 w-4");

// Footer link glyphs.
export const UsersIcon = /*#__PURE__*/ wrap(IconUsers, "h-4 w-4");
export const BookIcon = /*#__PURE__*/ wrap(IconBook2, "h-4 w-4");
export const TagIcon = /*#__PURE__*/ wrap(IconTag, "h-4 w-4");
export const SearchIcon = /*#__PURE__*/ wrap(IconSearch, "h-4 w-4");
export const InfoIcon = /*#__PURE__*/ wrap(IconInfoCircle, "h-4 w-4");
export const UserPlusIcon = /*#__PURE__*/ wrap(IconUserPlus, "h-4 w-4");
export const AcademicCapIcon = /*#__PURE__*/ wrap(IconSchool, "h-4 w-4");
export const DocumentIcon = /*#__PURE__*/ wrap(IconFileText, "h-4 w-4");
/** Change a record in place — the row action «عدّل». */
export const EditIcon = /*#__PURE__*/ wrap(IconPencil, "h-4 w-4");
/** Send a draft to its readers — «انشره» on homework, a notice, an article. */
export const PublishIcon = /*#__PURE__*/ wrap(IconSend, "h-4 w-4");

// ٠٣٥ — أيقونةٌ لكلِّ نوعِ عنصرٍ في المنهج. تُقرأُ مع تسميةِ النوعِ لا بدلاً منها:
// النوعُ مكتوبٌ بالكلمات في كلِّ صفّ، والأيقونةُ تأكيدٌ يُمسَحُ بالعين.
export const PlayIcon = /*#__PURE__*/ wrap(IconPlayerPlay, "h-4 w-4");
export const PauseIcon = /*#__PURE__*/ wrap(IconPlayerPause, "h-4 w-4");
export const AudioIcon = /*#__PURE__*/ wrap(IconMicrophone, "h-4 w-4");
export const ExternalLinkIcon = /*#__PURE__*/ wrap(IconExternalLink, "h-4 w-4");
// فهرسُ المقال — الأيقونةُ تسمّي ما تعنيه، لا ما ترسمُه المكتبة.
export const ListIcon = /*#__PURE__*/ wrap(IconListDetails, "h-4 w-4");
// قسمُ الأسئلةِ الشائعةِ أسفلَ المقال.
export const QuestionIcon = /*#__PURE__*/ wrap(IconHelpCircle, "h-4 w-4");
// صندوقُ «باختصار» — الخلاصةُ التي يقتبسُها محرّكُ الإجابة.
export const SparkIcon = /*#__PURE__*/ wrap(IconSparkles, "h-4 w-4");
export const ShieldIcon = /*#__PURE__*/ wrap(IconShieldCheck, "h-4 w-4");
export const RefundIcon = /*#__PURE__*/ wrap(IconReceiptRefund, "h-4 w-4");

/**
 * Panel navigation. Inlined SVG path strings used to live in the shell layout —
 * three of them were the same glyph typed twice, and none of them could be
 * reused by a page.
 */
export const HomeIcon = /*#__PURE__*/ wrap(IconHome, "h-5 w-5");
export const CoursesIcon = /*#__PURE__*/ wrap(IconBook2, "h-5 w-5");
export const LearningIcon = /*#__PURE__*/ wrap(IconSchool, "h-5 w-5");
export const ExamIcon = /*#__PURE__*/ wrap(IconClipboardText, "h-5 w-5");
// ⚠️ NOT `BankIcon` — that one is IconBuildingBank, a FINANCIAL bank, and the
// site footer uses it beside a transfer instruction. A question bank borrowing
// it would put a bank building next to "بنك الأسئلة" in the sidebar, which is
// the exact failure the naming rule at the top of this file exists to prevent.
export const QuestionBankIcon = /*#__PURE__*/ wrap(IconDatabase, "h-5 w-5");
// Item analysis. A histogram rather than the line already used by
// OngoingReviewIcon: this screen is a distribution across questions, not a
// trend over time, and two identical glyphs in one sidebar are two links the
// reader has to click to tell apart.
export const ItemAnalysisIcon = /*#__PURE__*/ wrap(IconChartHistogram, "h-5 w-5");
// The mistake notebook. An eraser rather than a warning triangle: the notebook
// is where a mistake gets corrected, and a hazard sign in a sidebar reads as
// something wrong with the product.
export const MistakesIcon = /*#__PURE__*/ wrap(IconEraser, "h-5 w-5");
// The grading board. A pen rather than a third clipboard: ExamIcon and
// ApplicationIcon already own that shape, and this entry is the one act in the
// sidebar where the teacher WRITES on somebody else's paper.
export const GradingIcon = /*#__PURE__*/ wrap(IconWriting, "h-5 w-5");
// Homework. A checklist rather than a fourth clipboard or a second document:
// ExamIcon, ApplicationIcon and DocumentIcon already own those shapes, and an
// assignment is the one thing in the sidebar with a box you tick.
export const AssignmentIcon = /*#__PURE__*/ wrap(IconChecklist, "h-5 w-5");
// The unlock condition. A padlock, because that is what the student meets: the
// screen sets the rule, and the rule is a closed door until it is met.
export const LockIcon = /*#__PURE__*/ wrap(IconLock, "h-5 w-5");
// Self-training. Not a second clipboard: ExamIcon is already one, and a student
// scanning the sidebar for "the exam" must not have to read two labels to find
// out which clipboard is the teacher's paper and which is their own.
export const PracticeIcon = /*#__PURE__*/ wrap(IconBarbell, "h-5 w-5");
export const CertificateIcon = /*#__PURE__*/ wrap(IconCertificate, "h-5 w-5");
export const OrdersIcon = /*#__PURE__*/ wrap(IconShoppingBag, "h-5 w-5");
/*
 * The book store (011 · US1). A BOOK, not a second shopping bag: `OrdersIcon`
 * is already one and `ShopIcon` is the rewards gift, so a third trolley would
 * make a student read three labels to find out which of them sells books.
 */
export const StoreIcon = /*#__PURE__*/ wrap(IconBook2, "h-5 w-5");
// The parcel itself — the teacher's fulfilment queue, which is a different job
// from pricing the goods and carries a different permission.
export const ShipmentIcon = /*#__PURE__*/ wrap(IconPackage, "h-5 w-5");
/*
 * Invitations (011 · US3). A person WITH A PLUS — not `MembersIcon`, which is
 * the workspace's team, and not `ShopIcon`, which is the rewards gift: the whole
 * of this screen is «bring somebody who is not here yet».
 */
export const ReferralIcon = /*#__PURE__*/ wrap(IconUserPlus, "h-5 w-5");
export const WorkspaceIcon = /*#__PURE__*/ wrap(IconBuilding, "h-5 w-5");
export const MembersIcon = /*#__PURE__*/ wrap(IconUsers, "h-5 w-5");

/** شخصٌ واحد — للحساب. `MembersIcon` جماعةٌ وتقولُ شيئاً آخر. */
export const UserIcon = /*#__PURE__*/ wrap(IconUser, "h-5 w-5");
export const SettingsIcon = /*#__PURE__*/ wrap(IconSettings, "h-5 w-5");
export const LogoutIcon = /*#__PURE__*/ wrap(IconLogout, "h-4 w-4");
/*
  ⚠️ NOT `HomeIcon` — that one is `/dashboard`, and it is already in the nav
  above. A signed-in person's «home» is their own screen, so the PUBLIC site
  needs a different glyph or the sidebar shows one icon meaning two places.
*/
export const SiteIcon = /*#__PURE__*/ wrap(IconWorld, "h-4 w-4");
export const TrashIcon = /*#__PURE__*/ wrap(IconTrash, "h-4 w-4");
export const BellIcon = /*#__PURE__*/ wrap(IconBell, "h-5 w-5");
export const FamilyIcon = /*#__PURE__*/ wrap(IconUsersGroup, "h-5 w-5");
/** Spec 010 — the private chat between a student and their teacher's side. */
export const MessagesIcon = /*#__PURE__*/ wrap(IconMessageCircle, "h-5 w-5");
/** The student's own timetable across every teacher. */
export const ScheduleIcon = /*#__PURE__*/ wrap(IconCalendarTime, "h-5 w-5");
/** A time of day, beside a row whose day is already stated by its heading. */
export const ClockIcon = /*#__PURE__*/ wrap(IconClock, "h-4 w-4");
/** The teacher's calendar of taught sessions. */
export const SessionsIcon = /*#__PURE__*/ wrap(IconCalendarEvent, "h-5 w-5");
/** The teacher's own statement — their contract, never a student's payment. */
export const SettlementIcon = /*#__PURE__*/ wrap(IconReceipt2, "h-5 w-5");
/**
 * The student's credits. A coin rather than a receipt: the balance is counted in
 * credits and carries no money at all, and a receipt glyph would promise a figure
 * the screen deliberately never shows.
 */
export const CreditsIcon = /*#__PURE__*/ wrap(IconCoins, "h-5 w-5");

/**
 * Directional icons carry their direction in the NAME, not in a CSS flip.
 *
 * The product is Arabic-only and RTL-only (FR-004), so direction never changes
 * at runtime and there is nothing to flip — `ChevronStartIcon` simply *is* the
 * right-pointing chevron. This also makes FR-013 unbreakable by construction:
 * there is no rule that could catch the search lens or the play triangle,
 * because no rule exists.
 */
export const ChevronDownIcon = /*#__PURE__*/ wrap(IconChevronDown, "h-5 w-5");
// Up and down do NOT get direction-neutral names the way start/end do: the
// vertical axis is the same in both writing directions, and calling this
// "ChevronStart" would be a lie the first time someone reads it.
export const ChevronUpIcon = /*#__PURE__*/ wrap(IconChevronUp, "h-5 w-5");
export const ChevronStartIcon = /*#__PURE__*/ wrap(IconChevronRight, "h-4 w-4");
export const ChevronEndIcon = /*#__PURE__*/ wrap(IconChevronLeft, "h-4 w-4");
export const MenuIcon = /*#__PURE__*/ wrap(IconMenu2, "h-6 w-6");
// IconX is the close cross. IconBrandX is the Twitter/X logo — one letter
// apart in Tabler's naming, and the wrong one turns a menu button into an ad.
export const CloseIcon = /*#__PURE__*/ wrap(IconX, "h-6 w-6");
// Spec 022 · FR-014 — the show/hide toggle on a password field. Two icons for
// two STATES, never one rotated: an eye with a line through it is the only
// widely-read way of saying «hidden», and a screen reader is told in words by
// the button's own aria-label.
export const EyeIcon = /*#__PURE__*/ wrap(IconEye, "h-5 w-5");
export const EyeOffIcon = /*#__PURE__*/ wrap(IconEyeOff, "h-5 w-5");
export const MoonIcon = /*#__PURE__*/ wrap(IconMoon, "h-5 w-5");
export const SunIcon = /*#__PURE__*/ wrap(IconSun, "h-5 w-5");
export const AlertIcon = /*#__PURE__*/ wrap(IconAlertTriangle, "h-6 w-6");
export const TrustShieldIcon = /*#__PURE__*/ wrap(IconShieldCheck, "h-3.5 w-3.5");

/**
 * The rating star is the one icon that must be filled, not stroked: a hollow
 * star at 14px reads as "empty" and this component draws both states.
 */
export const StarIcon = /*#__PURE__*/ wrap(IconStarFilled, "h-4 w-4");

/*
| Marketing-page vocabulary.
|--------------------------------------------------------------------------
| The public pricing and about pages describe how the money and the vetting
| actually work, and a wall of paragraphs is not readable on a phone. These
| name the IDEA each block carries, not the picture — `NoSubscriptionIcon`
| survives a change of glyph, `RepeatOffIcon` would not.
|
| The three "no" icons are the crossed-out variants deliberately: the page's
| strongest claim is what it does NOT charge, and a wallet with a line through
| it says that before the sentence under it is read.
*/
export const WalletIcon = /*#__PURE__*/ wrap(IconWallet, "h-5 w-5");
export const SessionChargedIcon = /*#__PURE__*/ wrap(IconCalendarCheck, "h-5 w-5");
export const NeverExpiresIcon = /*#__PURE__*/ wrap(IconInfinity, "h-5 w-5");
export const NoSubscriptionIcon = /*#__PURE__*/ wrap(IconRepeatOff, "h-5 w-5");
export const NoSignupFeeIcon = /*#__PURE__*/ wrap(IconReceiptOff, "h-5 w-5");
export const NoCommissionIcon = /*#__PURE__*/ wrap(IconDiscountOff, "h-5 w-5");
export const ApplicationIcon = /*#__PURE__*/ wrap(IconClipboardList, "h-5 w-5");
export const HumanReviewIcon = /*#__PURE__*/ wrap(IconUserSearch, "h-5 w-5");
export const SecureChannelIcon = /*#__PURE__*/ wrap(IconShieldLock, "h-5 w-5");
export const OngoingReviewIcon = /*#__PURE__*/ wrap(IconChartLine, "h-5 w-5");

/*
 * Gamification (spec 009).
 *
 * Named for what they mean on the screen, not for the shape: `ShopIcon` is the
 * reward store, and swapping the gift for something else later is one edit here
 * rather than a grep across four pages.
 *
 * ⚠️ `StreakIcon` AND `FocusIcon` STOOD HERE AND WERE NEVER RENDERED. Both were
 * wired for nav entries that ended up choosing a different icon — intended and
 * then superseded, rather than debris — and a comment naming a symbol nobody
 * imports is how the next reader concludes the streak screen exists.
 */
export const ProgressIcon = /*#__PURE__*/ wrap(IconTrophy, "h-5 w-5");
export const LeaderboardIcon = /*#__PURE__*/ wrap(IconTrophy, "h-5 w-5");
export const ShopIcon = /*#__PURE__*/ wrap(IconGift, "h-5 w-5");

/*
 * The school subjects (spec 022 · `TaxonomySeeder::SUBJECTS`).
 *
 * Named for the SUBJECT, not the shape, exactly as everything above: the flask
 * belongs to chemistry, and a physics tile that later wants a different glyph is
 * one edit here. `subjectIcon()` in `SubjectsGrid` is what maps a slug onto one.
 */
export const MathIcon = /*#__PURE__*/ wrap(IconMath, "h-6 w-6");
export const ScienceIcon = /*#__PURE__*/ wrap(IconMicroscope, "h-6 w-6");
export const PhysicsIcon = /*#__PURE__*/ wrap(IconAtom, "h-6 w-6");
export const ChemistryIcon = /*#__PURE__*/ wrap(IconFlask, "h-6 w-6");
export const BiologyIcon = /*#__PURE__*/ wrap(IconDna, "h-6 w-6");
export const ArabicIcon = /*#__PURE__*/ wrap(IconFeather, "h-6 w-6");
export const LanguageIcon = /*#__PURE__*/ wrap(IconLanguage, "h-6 w-6");
export const VocabularyIcon = /*#__PURE__*/ wrap(IconVocabulary, "h-6 w-6");
export const MosqueIcon = /*#__PURE__*/ wrap(IconBuildingMosque, "h-6 w-6");
export const SocialStudiesIcon = /*#__PURE__*/ wrap(IconUsersGroup, "h-6 w-6");
export const HistoryIcon = /*#__PURE__*/ wrap(IconHourglass, "h-6 w-6");
export const GeographyIcon = /*#__PURE__*/ wrap(IconWorld, "h-6 w-6");
export const ComputerIcon = /*#__PURE__*/ wrap(IconDeviceDesktop, "h-6 w-6");

/*
 * The weekly timetable (teacher profile).
 *
 * Named for the PART OF DAY rather than for the shape, exactly as everything
 * above: `EveningIcon` is what 18:00 means, and swapping the glyph later is one
 * edit here. `WeekIcon` and `DurationIcon` label the two summary numbers.
 */
export const MorningIcon = /*#__PURE__*/ wrap(IconSunrise, "h-4 w-4");
export const NoonIcon = /*#__PURE__*/ wrap(IconSun, "h-4 w-4");
export const EveningIcon = /*#__PURE__*/ wrap(IconSunset2, "h-4 w-4");
export const NightIcon = /*#__PURE__*/ wrap(IconMoonStars, "h-4 w-4");
export const WeekIcon = /*#__PURE__*/ wrap(IconCalendarWeek, "h-4 w-4");
export const DurationIcon = /*#__PURE__*/ wrap(IconClockHour4, "h-4 w-4");

/*
 * The six facts a certificate states, plus the two controls beside it.
 *
 * Named for the FACT and not for the glyph, as everything above: a certificate
 * says who earned it, in what subject, from whom, when, under which number, and
 * that it was verified. `StudentIcon` reuses the school glyph deliberately —
 * `AcademicCapIcon` is the same drawing under the name the marketplace gave it,
 * and two names for one meaning is a rename waiting to diverge.
 */
export const StudentIcon = /*#__PURE__*/ wrap(IconSchool, "h-4 w-4");
export const SubjectIcon = /*#__PURE__*/ wrap(IconBook2, "h-4 w-4");
export const TeacherIcon = /*#__PURE__*/ wrap(IconChalkboard, "h-4 w-4");
export const IssuedDateIcon = /*#__PURE__*/ wrap(IconCalendarCheck, "h-4 w-4");
export const CertificateNumberIcon = /*#__PURE__*/ wrap(IconHash, "h-4 w-4");
export const VerifiedIcon = /*#__PURE__*/ wrap(IconShieldCheck, "h-4 w-4");

/**
 * شارةُ التوثيقِ المعروفة — الوردةُ المصمتةُ وبداخلِها صحّ.
 *
 * ⚠️ ليست `VerifiedIcon` أعلاه ولا بديلاً عنها: تلك درعٌ وتخصُّ **الشهادات**
 * (صحّةُ مستندٍ صدرَ عنّا)، وهذه تخصُّ **شخصاً** تحقّقَت المنصّةُ منه. رمزٌ واحدٌ
 * لمعنيَين هو ما يجعلُ القارئَ يخلطُ بينَ شهادةٍ موثَّقةٍ ومدرّسٍ موثَّق.
 *
 * ⚠️ والشكلُ المصمتُ مقصود: علامةُ صحٍّ عاريةٌ تُقرَأُ «تمَّ» — وهي ما كانَ
 * مرسوماً — بينما الوردةُ تُقرَأُ «موثَّق» في كلِّ منصّةٍ يعرفُها القارئُ أصلاً.
 */
export const VerifiedBadgeIcon = /*#__PURE__*/ wrap(IconRosetteDiscountCheckFilled, "h-4 w-4");
export const PrintIcon = /*#__PURE__*/ wrap(IconPrinter, "h-4 w-4");
export const DownloadIcon = /*#__PURE__*/ wrap(IconDownload, "h-4 w-4");

// ─── Staff-screen meta (grading · item analysis · accommodations) ─────────────
/** A concept («فكرة») a question is tagged with. */
export const ConceptIcon = /*#__PURE__*/ wrap(IconBulb, "h-4 w-4");
/** The machine-marked half of a paper — never a final grade. */
export const AutoGradedIcon = /*#__PURE__*/ wrap(IconRobot, "h-4 w-4");
/** Extra time on an exam's timer. */
export const ExtraTimeIcon = /*#__PURE__*/ wrap(IconClockPlus, "h-4 w-4");
/** Extra days before a homework deadline. */
export const ExtraDaysIcon = /*#__PURE__*/ wrap(IconCalendarPlus, "h-4 w-4");

/*
 * The fulfilment queue's steps (`/manage/store/shipments`): the parcel itself is
 * `ShipmentIcon`, on the road it is a truck, and a returned one is the truck
 * turning back — so a next-step button names the step before it is read.
 */
export const TruckIcon = /*#__PURE__*/ wrap(IconTruck, "h-4 w-4");
export const ReturnIcon = /*#__PURE__*/ wrap(IconTruckReturn, "h-4 w-4");
/** «أعِد الإصدار» — the same record drawn again, never a new one. */
export const RefreshIcon = /*#__PURE__*/ wrap(IconRefresh, "h-4 w-4");

/*
 * شريطُ أدواتِ المحرّرِ المنسَّق (`RichMarkdownEditor`). كلُّ زرٍّ فيه أيقونةٌ
 * وحدَها، فاسمُه في `aria-label` و`title` على الزرّ لا هنا.
 */
export const BoldIcon = /*#__PURE__*/ wrap(IconBold, "h-4 w-4");
export const ItalicIcon = /*#__PURE__*/ wrap(IconItalic, "h-4 w-4");
export const Heading2Icon = /*#__PURE__*/ wrap(IconH2, "h-4 w-4");
export const Heading3Icon = /*#__PURE__*/ wrap(IconH3, "h-4 w-4");
export const BulletListIcon = /*#__PURE__*/ wrap(IconList, "h-4 w-4");
export const NumberedListIcon = /*#__PURE__*/ wrap(IconListNumbers, "h-4 w-4");
export const QuoteIcon = /*#__PURE__*/ wrap(IconBlockquote, "h-4 w-4");
// The quotation mark on a review — not the editor's blockquote button above.
export const QuoteMarkIcon = /*#__PURE__*/ wrap(IconQuote, "h-6 w-6");
export const LinkIcon = /*#__PURE__*/ wrap(IconLink, "h-4 w-4");
export const UnlinkIcon = /*#__PURE__*/ wrap(IconLinkOff, "h-4 w-4");
export const InlineCodeIcon = /*#__PURE__*/ wrap(IconCode, "h-4 w-4");
export const CodeBlockIcon = /*#__PURE__*/ wrap(IconSourceCode, "h-4 w-4");
export const DividerIcon = /*#__PURE__*/ wrap(IconSeparatorHorizontal, "h-4 w-4");
export const UndoIcon = /*#__PURE__*/ wrap(IconArrowBackUp, "h-4 w-4");
export const RedoIcon = /*#__PURE__*/ wrap(IconArrowForwardUp, "h-4 w-4");

/*
 * The whiteboard's effects (spec 039 · US10): drawn icons, not emoji — an emoji
 * is whatever the teacher's system font draws (or a blank box on an older one).
 */
export const ApplauseIcon = /*#__PURE__*/ wrap(IconMoodHappy, "h-4 w-4");
export const BalloonIcon = /*#__PURE__*/ wrap(IconBalloon, "h-4 w-4");
export const ConfettiIcon = /*#__PURE__*/ wrap(IconConfetti, "h-4 w-4");
export const DrumrollIcon = /*#__PURE__*/ wrap(IconMusic, "h-4 w-4");
export const GavelIcon = /*#__PURE__*/ wrap(IconGavel, "h-4 w-4");
export const HeartIcon = /*#__PURE__*/ wrap(IconHeart, "h-4 w-4");
export const ThumbUpIcon = /*#__PURE__*/ wrap(IconThumbUp, "h-4 w-4");
export const BubblesIcon = /*#__PURE__*/ wrap(IconCircles, "h-4 w-4");
export const PlaneIcon = /*#__PURE__*/ wrap(IconPlane, "h-4 w-4");
export const EggIcon = /*#__PURE__*/ wrap(IconEgg, "h-4 w-4");
export const TomatoIcon = /*#__PURE__*/ wrap(IconApple, "h-4 w-4");
export const BrickIcon = /*#__PURE__*/ wrap(IconWall, "h-4 w-4");
export const WhistleIcon = /*#__PURE__*/ wrap(IconSpeakerphone, "h-4 w-4");
export const StickIcon = /*#__PURE__*/ wrap(IconWand, "h-4 w-4");
export const WarningIcon = /*#__PURE__*/ wrap(IconAlertTriangle, "h-4 w-4");
export const WrongIcon = /*#__PURE__*/ wrap(IconCircleX, "h-4 w-4");
export const CardIcon = /*#__PURE__*/ wrap(IconRectangleVerticalFilled, "h-4 w-4");
export const ArrowDownIcon = /*#__PURE__*/ wrap(IconArrowDown, "h-4 w-4");

/* The whiteboard panel's own vocabulary. */
export const PresentIcon = /*#__PURE__*/ wrap(IconPresentation, "h-4 w-4");
export const PagesIcon = /*#__PURE__*/ wrap(IconFiles, "h-4 w-4");
export const ToolsIcon = /*#__PURE__*/ wrap(IconTool, "h-4 w-4");
export const PanelLayoutIcon = /*#__PURE__*/ wrap(IconLayoutDashboard, "h-4 w-4");
export const ImportIcon = /*#__PURE__*/ wrap(IconFileImport, "h-4 w-4");
export const PlusIcon = /*#__PURE__*/ wrap(IconPlus, "h-4 w-4");
