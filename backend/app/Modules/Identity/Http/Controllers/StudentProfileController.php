<?php

declare(strict_types=1);

namespace App\Modules\Identity\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Identity\Actions\UpdateStudentStudies;
use App\Modules\Identity\Data\UpdateStudentStudiesData;
use App\Modules\Identity\Http\Requests\UpdateStudentStudiesRequest;
use App\Modules\Identity\Http\Resources\UserResource;
use Illuminate\Http\JsonResponse;

/**
 * ما يُصحِّحُه الطالبُ في بياناتِه الدراسيّةِ بعدَ التسجيل.
 *
 * ⚠️ لم يكنْ لهذا بابٌ إطلاقاً: `student_profiles` يُكتَبُ مرّةً واحدةً عندَ
 * التسجيلِ ولا شيءَ بعدَها. وطالبٌ في الصفِّ التاسعِ يصيرُ في العاشرِ كلَّ سنة —
 * فبيانٌ يتغيَّرُ بالضرورةِ ولا بابَ له بيانٌ خاطئٌ بمرورِ الوقت، لا بيانٌ ثابت.
 *
 * ⛔ **وتاريخُ الميلادِ ورقمُ وليِّ الأمرِ ليسا هنا عمداً.** الأوّلُ يقودُ بوّابةَ
 * موافقةِ وليِّ الأمرِ (FR-009) وكنسةَ بلوغِ الرشدِ في ٠١٣، فتغييرُه من شاشةِ
 * إعداداتٍ تغييرٌ لواقعةٍ قانونيّةٍ بضغطةٍ — والثاني هو العنوانُ الذي تُطلَبُ عليه
 * تلكَ الموافقة، فبابٌ يفتحُه القاصرُ لنفسِه يُبطِلُ البوّابةَ من داخلِها.
 *
 * ⚠️ والمرحلةُ لا تُكتَبُ: هي مشتقّةٌ من السنةِ (`SchoolYear::stageFor`) منذُ ٠٢٢،
 * وقبولُهما معاً جوابانِ لسؤالٍ واحدٍ يفترقانِ عندَ أوّلِ تعديلٍ للخريطة.
 */
class StudentProfileController extends Controller
{
    /**
     * Request → DTO → Action (spec 041 · T047). The request refuses an account
     * with no student profile (403, with a sentence) and validates a PARTIAL
     * payload; `UpdateStudentStudies` writes it and enforces the school rules
     * again.
     */
    public function update(UpdateStudentStudiesRequest $request, UpdateStudentStudies $action): JsonResponse
    {
        $user = $action->handle(
            $this->currentUser($request),
            UpdateStudentStudiesData::fromArray($request->validated()),
        );

        return response()->json(UserResource::make($user));
    }
}
