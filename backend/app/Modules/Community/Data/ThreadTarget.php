<?php

declare(strict_types=1);

namespace App\Modules\Community\Data;

/** The page a private thread was opened from; neither means «whoever teaches me». */
final readonly class ThreadTarget
{
    public function __construct(
        public ?string $courseUuid = null,
        public ?string $teacherProfileUuid = null,
    ) {}

    /** @return array<string, list<string>> */
    public static function rules(): array
    {
        return ['course' => ['nullable', 'string', 'uuid'], 'teacher_profile' => ['nullable', 'string', 'uuid']];
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        return new self($data['course'] ?? null, $data['teacher_profile'] ?? null);
    }
}
