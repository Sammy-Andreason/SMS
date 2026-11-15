<?php

declare(strict_types=1);

namespace Tests\Fixtures\Jobs;

use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\Jobs\SchoolJob;
use RuntimeException;

/** Test-only: cannot be queued in the school named by $refuse (a fan-out's one failing school). */
final class RefusesSchoolJob extends SchoolJob
{
    public static ?string $refuse = null;

    public function __construct()
    {
        parent::__construct();

        if (app(CurrentSchool::class)->id() === self::$refuse) {
            throw new RuntimeException('Fixture job refused this school on purpose.');
        }
    }

    public function handle(): void {}
}
