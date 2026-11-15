<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Platform\Identity\Models\User;
use App\Platform\Reporting\Models\ReportRun;
use App\Platform\Reporting\ReportFormat;
use App\Platform\Reporting\ReportStatus;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Tests only: real runs are queued by ExportReport. A queued run of the current school.
 *
 * @extends Factory<ReportRun>
 */
class ReportRunFactory extends Factory
{
    protected $model = ReportRun::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'report_key' => 'fixture.things',
            'params' => [],
            'format' => ReportFormat::Xlsx,
            'status' => ReportStatus::Queued,
            'requested_by_user_id' => User::factory(),
        ];
    }
}
