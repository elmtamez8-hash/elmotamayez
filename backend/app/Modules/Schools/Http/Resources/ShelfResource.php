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

        return [
            'audience' => $shelf->audience,
            'state' => $shelf->state,
            // The student's school at most; a teacher (US7) may have several.
            'schools' => $shelf->audience === 'teacher' ? $this->teacherSchools() : $this->studentSchool(),
            'general_links' => array_map(fn (SchoolLink $link): array => [
                'uuid' => $link->uuid,
                'title' => $link->title,
                'url' => $link->url(),
            ], $shelf->generalLinks),
        ];
    }

    /** @return list<array<string, mixed>> */
    private function studentSchool(): array
    {
        $shelf = $this->resource;
        $school = $shelf->school;

        return $school === null ? [] : [[
            'uuid' => $school->uuid,
            'name' => $school->name,
            // Year links first, then the stage's (FR-017).
            'links' => [
                ...array_map(fn (SchoolLink $link): array => $this->link($link, 'year', $shelf->schoolYearName), $shelf->yearLinks),
                ...array_map(fn (SchoolLink $link): array => $this->link($link, 'stage', null), $shelf->stageLinks),
            ],
            'books' => array_map(fn (SchoolBook $book): array => $this->book($book, $shelf->schoolYearName), $shelf->books),
        ]];
    }

    /**
     * A teacher's schools, each with its own items (US7). Their items span
     * several years, so each one is named from the year map.
     *
     * @return list<array<string, mixed>>
     */
    private function teacherSchools(): array
    {
        $years = $this->resource->yearNames;

        return array_map(fn (array $group): array => [
            'uuid' => $group['school']->uuid,
            'name' => $group['school']->name,
            'links' => [
                ...array_map(fn (SchoolLink $link): array => $this->link($link, 'year', $years[$link->school_year_id] ?? null), $group['yearLinks']),
                ...array_map(fn (SchoolLink $link): array => $this->link($link, 'stage', null), $group['stageLinks']),
            ],
            'books' => array_map(fn (SchoolBook $book): array => $this->book($book, $years[$book->school_year_id] ?? null), $group['books']),
        ], $this->resource->groups);
    }

    /** @return array<string, mixed> */
    private function book(SchoolBook $book, ?string $yearName): array
    {
        return [
            'uuid' => $book->uuid,
            'title' => $book->title,
            'subject_name' => $book->subject_id === null ? null : ($this->resource->subjectNames[$book->subject_id] ?? null),
            'school_year_name' => $yearName,
            'track_name' => $this->trackName($book->school_year_track_id),
            'size_bytes' => $book->size_bytes,
        ];
    }

    /** @return array<string, mixed> */
    private function link(SchoolLink $link, string $scope, ?string $yearName): array
    {
        return [
            'uuid' => $link->uuid,
            'title' => $link->title,
            'scope' => $scope,
            'url' => $link->url(),
            'school_year_name' => $yearName,
            'track_name' => $this->trackName($link->school_year_track_id),
        ];
    }

    private function trackName(?int $trackId): ?string
    {
        return $trackId === null ? null : ($this->resource->trackNames[$trackId] ?? null);
    }
}
