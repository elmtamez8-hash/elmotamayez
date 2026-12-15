<?php

declare(strict_types=1);

namespace Database\Factories\Modules\Schools;

use App\Models\User;
use App\Modules\Schools\Models\SchoolLink;
use App\Modules\Schools\Models\SchoolLinkReport;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<SchoolLinkReport> */
class SchoolLinkReportFactory extends Factory
{
    protected $model = SchoolLinkReport::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'school_link_id' => SchoolLink::factory(),
            'reporter_user_id' => User::factory(),
            'open_key' => SchoolLinkReport::OPEN,
            'resolved_at' => null,
            'resolved_by_user_id' => null,
        ];
    }

    public function resolved(): static
    {
        return $this->state([
            'open_key' => null,
            'resolved_at' => now(),
        ]);
    }
}
