<?php

declare(strict_types=1);

namespace App\Modules\Certificates\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Certificates\Actions\RegenerateCertificate;
use App\Modules\Certificates\Actions\ResolveCertificateDesign;
use App\Modules\Certificates\Http\Resources\CertificateResource;
use App\Modules\Certificates\Http\Resources\PublicCertificateResource;
use App\Modules\Certificates\Models\Certificate;
use App\Modules\Tenancy\Support\Permissions;
use App\Shared\Contracts\AssistantScopeDirectory;
use App\Shared\Scopes\WorkspaceScope;
use App\Shared\Support\WorkspaceContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CertificateController extends Controller
{
    /**
     * Public, unauthenticated certificate verification by code.
     */
    public function verify(string $code, ResolveCertificateDesign $design): JsonResponse
    {
        $certificate = Certificate::withoutWorkspaceScope()
            ->where('verification_code', $code)
            ->first();

        /*
        | ⚠️ A REFUSAL CARRIES NOTHING — no name, no number, and NO `design`. The
        | design names an image the browser would then fetch, so a payload with one
        | turns a wrong code into a page that looks like a certificate whose
        | details failed to load. It has to look like a refusal.
        */
        if ($certificate === null) {
            return response()->json(['message' => 'Certificate not found.', 'valid' => false], 404);
        }

        return response()->json([
            'valid' => true,
            'certificate' => new PublicCertificateResource(
                $certificate->load('course'),
                $design->handle($certificate),
            ),
        ]);
    }

    public function index(Request $request): JsonResponse
    {
        // A count card asks for one row and reads `meta.total`; fifteen stays the ceiling.
        $perPage = (int) ($request->validate([
            'per_page' => ['sometimes', 'integer', 'between:1,15'],
        ])['per_page'] ?? 15);

        $viewAll = $this->currentUser($request)->can(Permissions::CERTIFICATES_VIEW_ALL);

        /*
         | ⚠️ A STUDENT'S OWN LIST IS READ WITHOUT THE SCOPE — the ownership filter
         | below is the guard. Scoped, a student stamped with another teacher's
         | workspace saw an empty list of certificates they had earned. The course
         | relation is unscoped for the same reason, or each row names no course.
         */
        $query = Certificate::query()
            ->when(! $viewAll, fn ($q) => $q->withoutGlobalScope(WorkspaceScope::class))
            /*
             | No `student`: `CertificateResource` reads the FROZEN
             | `student_display_name` and never the account, and the policy
             | compares `student_user_id` — the relation was a users query per page
             | that nothing read.
             */
            ->with(['course' => fn ($q) => $q->withoutGlobalScope(WorkspaceScope::class)])
            /*
             | ⚠️ MATCHED THROUGH THE RELATION, SO AN UNKNOWN UUID MATCHES NOTHING
             | — the `ClassSessionController@index` idiom. FR-020's tab asks for
             | one course's certificate; a filter silently dropped would hand the
             | reader every certificate they hold under one course's heading.
             */
            ->when(
                $request->query('course'),
                fn ($q, $uuid) => $q->whereHas('course', fn ($course) => $course->withoutGlobalScope(WorkspaceScope::class)->where('uuid', $uuid)),
            );

        if (! $viewAll) {
            $query->where('student_user_id', $this->currentUser($request)->getKey());
        } else {
            /*
            | ⚠️ `certificates.view.all` SAYS «THIS ROLE MAY READ GRADUATES», NEVER
            | «OF EVERY COURSE» (spec 010 · FR-005, audit 2026-09-30). The assistant
            | role carries it by default, so until this an assistant confined to one
            | course read every other course's certificates here. `null` is «not
            | confined»; a `?course=` outside the scope meets this and answers an
            | empty page, never a refusal that confirms the course exists.
            */
            $contextId = app(WorkspaceContext::class)->id();
            $scoped = $contextId === null
                ? null
                : app(AssistantScopeDirectory::class)->scopedCourseIdsFor($this->currentUser($request), $contextId);

            $query->when($scoped !== null, fn ($q) => $q->whereIn('course_id', $scoped ?? []));
        }

        $certificates = $query->orderByDesc('issued_at')->paginate($perPage);

        /*
        | ⚠️ `->response()->getData(true)`, NEVER `response()->json(Resource::collection(…))`.
        | The second form never calls `toResponse()`, so `links` and `meta` are
        | dropped in SILENCE — `manage/certificates/page.tsx` read `meta.last_page`,
        | fell back to `1` for ever, and «عرض المزيد» never appeared for a teacher
        | with more than fifteen certificates. The screen's own comment warned about
        | exactly that (`FR-038` · `research.md` ق-١٣).
        |
        | ⚠️ AND THE SHAPE CHANGES: a bare array becomes `{data, links, meta}`. All
        | four callers were checked and every one reads `res.data`, which stays at
        | the top level; what is ADDED is `meta`. `CertificateListingTest` moved
        | from `0.…` to `data.0.…` in the same change.
        */
        return response()->json(CertificateResource::collection($certificates)->response()->getData(true));
    }

    public function show(string $certificateUuid): JsonResponse
    {
        $certificate = Certificate::forStudentDoor($certificateUuid);

        $this->authorize('view', $certificate);

        return response()->json(CertificateResource::make($certificate->load([
            'course' => fn ($q) => $q->withoutGlobalScope(WorkspaceScope::class),
        ])));
    }

    public function regenerate(Certificate $certificate, RegenerateCertificate $action): JsonResponse
    {
        $this->authorize('regenerate', $certificate);

        return response()->json(CertificateResource::make($action->handle($certificate)->load('course')));
    }
}
