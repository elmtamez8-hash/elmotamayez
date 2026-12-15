<?php

declare(strict_types=1);

namespace App\Modules\Schools\Http\Resources;

use App\Modules\Schools\Models\SchoolBook;
use App\Modules\Schools\Models\SchoolLink;
use App\Modules\Schools\Support\Shelf;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * `GET /books` — one reader's «كتبي» (spec 041 · T030, contracts/api.md).
 *
 * ⚠️ NO QUERY IN HERE. Every name comes from the maps {@see Shelf} carries, so
 * thirty items cost what one does (`StudentShelfTest`).
 *
 * ⚠️ NO `file_path`, EVER. A book is opened through `/books/{uuid}/file`, and a
 * path on the private disk in a payload is a description of it.
 *
 * @property Shelf $resource
 */
class ShelfResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $shelf = $this->resource;
        $school = $shelf->school;

        return [
            'audience' => $shelf->audience,
            'state' => $shelf->state,
            // The student's school at most; a teacher (US7) may have several.
            'schools' => $school === null ? [] : [[
                'uuid' => $school->uuid,
                'name' => $school->name,
                // Year links first, then the stage's (FR-017).
                'links' => [
                    ...array_map(fn (SchoolLink $link): array => $this->link($link, 'year'), $shelf->yearLinks),
                    ...array_map(fn (SchoolLink $link): array => $this->link($link, 'stage'), $shelf->stageLinks),
                ],
                'books' => array_map(fn (SchoolBook $book): array => [
                    'uuid' => $book->uuid,
                    'title' => $book->title,
                    'subject_name' => $book->subject_id === null ? null : ($shelf->subjectNames[$book->subject_id] ?? null),
                    'school_year_name' => $shelf->schoolYearName,
                    'track_name' => $this->trackName($book->school_year_track_id),
                    'size_bytes' => $book->size_bytes,
                ], $shelf->books),
            ]],
            'general_links' => array_map(fn (SchoolLink $link): array => [
                'uuid' => $link->uuid,
                'title' => $link->title,
                'url' => $link->url(),
            ], $shelf->generalLinks),
        ];
    }

    /** @return array<string, mixed> */
    private function link(SchoolLink $link, string $scope): array
    {
        return [
            'uuid' => $link->uuid,
            'title' => $link->title,
            'scope' => $scope,
            'url' => $link->url(),
            'school_year_name' => $scope === 'year' ? $this->resource->schoolYearName : null,
            'track_name' => $this->trackName($link->school_year_track_id),
        ];
    }

    private function trackName(?int $trackId): ?string
    {
        return $trackId === null ? null : ($this->resource->trackNames[$trackId] ?? null);
    }
}
