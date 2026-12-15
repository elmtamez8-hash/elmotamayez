<?php

declare(strict_types=1);

namespace App\Modules\Identity\Data;

use App\Shared\Data\DataTransferObject;

/**
 * A PARTIAL change to the student's studies (spec 041 · research A6): null on
 * the year, the region, the school or the name means «not sent, leave it».
 *
 * The track is the one key where «sent as empty» and «not sent» differ — a
 * student may clear it — so its presence is carried beside it.
 */
class UpdateStudentStudiesData extends DataTransferObject
{
    public function __construct(
        public readonly ?string $schoolYearSlug = null,
        public readonly ?string $regionSlug = null,
        public readonly ?string $schoolUuid = null,
        public readonly ?string $schoolName = null,
        public readonly ?string $schoolYearTrackSlug = null,
        public readonly bool $trackSent = false,
    ) {}

    /** @param array<string, mixed> $data the request's `validated()` — only the keys that were sent */
    public static function fromArray(array $data): self
    {
        return new self(
            schoolYearSlug: self::string($data, 'school_year_slug'),
            regionSlug: self::string($data, 'region_slug'),
            schoolUuid: self::string($data, 'school_uuid'),
            schoolName: self::string($data, 'school_name'),
            schoolYearTrackSlug: self::string($data, 'school_year_track_slug'),
            trackSent: array_key_exists('school_year_track_slug', $data),
        );
    }

    /** @param array<string, mixed> $data */
    private static function string(array $data, string $key): ?string
    {
        $value = $data[$key] ?? null;

        return is_string($value) && trim($value) !== '' ? $value : null;
    }
}
