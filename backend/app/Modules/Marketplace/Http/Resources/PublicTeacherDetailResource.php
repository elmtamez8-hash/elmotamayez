<?php

declare(strict_types=1);

namespace App\Modules\Marketplace\Http\Resources;

use App\Modules\Marketplace\Models\AvailabilitySlot;
use App\Modules\Marketplace\Models\TeacherProfile;
use App\Modules\Tenancy\Enums\WorkspaceType;
use App\Modules\Tenancy\Models\Workspace;
use App\Shared\Support\TeacherContactName;
use Illuminate\Http\Request;

/**
 * Full public profile. Extends the card so the two can never drift apart.
 *
 * @mixin TeacherProfile
 */
class PublicTeacherDetailResource extends PublicTeacherCardResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            ...parent::toArray($request),

            /*
            | «تواصل مع المدرّس» (2026-09-28): the workspace a private conversation
            | with this teacher is keyed on, and the name the button carries.
            | One query on a single-profile read, never on the list: the card
            | does not carry it.
            */
            'contact' => $this->contactShape(),

            'bio' => $this->bio,
            'qualifications' => $this->qualifications ?? [],

            'stats' => [
                'students_taught' => $this->students_taught_count,
                'completed_sessions' => $this->completed_sessions_count,
                'response_rate' => $this->response_rate,
                'attendance_rate' => $this->attendance_rate,
            ],

            // The factors behind the number. Showing the score alone asks the
            // visitor to trust an opaque figure, which is the opposite of the point.
            'trust_score_factors' => $this->trust_score_factors,

            // Both filled in by the controller, which holds the Actions that read
            // them. The defaults here are what a profile with neither looks like,
            // so a caller that forgets to merge gets "nothing yet", not a crash.
            'courses' => [],
            'reviews' => [
                'average' => $this->average_rating === null ? null : (float) $this->average_rating,
                'total' => $this->reviews_count,
                // Cast to object: PHP turns numeric string keys into integers, and
                // json_encode then emits a JSON array instead of the keyed object
                // the contract (and the client type) expects.
                'distribution' => (object) ['5' => 0, '4' => 0, '3' => 0, '2' => 0, '1' => 0],
                'items' => [],
            ],

            'availability' => $this->whenLoaded(
                'availabilitySlots',
                fn () => $this->availabilitySlots
                    ->sortBy(['day_of_week', 'start_time'])
                    ->map(fn (AvailabilitySlot $slot) => [
                        'day_of_week' => $slot->day_of_week,
                        // Wall-clock time on the TEACHER's clock, named by `timezone`
                        // (2026-09-25): the client renders each on the visitor's
                        // own clock, per date, so DST moves nothing.
                        'start_time' => substr($slot->start_time, 0, 5),
                        'end_time' => substr($slot->end_time, 0, 5),
                        'timezone' => $slot->zone(),
                    ])
                    ->values(),
                [],
            ),

            /*
             * ⚠️ كانَ `[]` مكتوباً حرفيّاً هنا، والمفتاحُ في القائمةِ البيضاءِ منذُ
             * ٠٠٢ و`FaqAccordion` مرسومٌ خلفَ `length > 0` على الصفحة — فلم يُعرَضْ
             * قطُّ ولم يفشلْ شيء. عمودٌ له قارئٌ وبلا كاتب، مقلوباً.
             */
            'faqs' => $this->faqs ?? [],

            // رابطُ يوتيوب/فيميو كما كتبَه صاحبُه؛ العميلُ يستخرجُ المعرِّفَ ويبني
            // `src` بنفسِه، فلا يصلُ نصٌّ من لوحةِ مفاتيحِ مدرّسٍ إلى وسمِ إطار.
            'intro_video_url' => $this->intro_video_url,
        ];
    }

    /** @return array{workspace_uuid: string, teacher_profile: string, name: string}|null */
    private function contactShape(): ?array
    {
        $workspace = Workspace::query()->find($this->workspace_id);

        if (! $workspace instanceof Workspace) {
            return null;
        }

        return [
            'workspace_uuid' => (string) $workspace->uuid,
            // Which teacher's thread this page opens.
            'teacher_profile' => (string) $this->uuid,
            'name' => TeacherContactName::of(
                $this->user?->name,
                $workspace->name,
                $workspace->type === WorkspaceType::Teacher->value,
            ),
        ];
    }
}
