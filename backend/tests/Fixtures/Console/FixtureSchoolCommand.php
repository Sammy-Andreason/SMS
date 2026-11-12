<?php

declare(strict_types=1);

namespace Tests\Fixtures\Console;

use App\Platform\Tenancy\Console\SchoolCommand;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\Models\School;

/** Test-only SchoolCommand that records the schools it ran for. */
final class FixtureSchoolCommand extends SchoolCommand
{
    protected $signature = 'fixture:school';

    protected $description = 'Test-only school command';

    /** @var list<array{slug: string, current: string|null}> */
    public static array $ran = [];

    protected function handleForSchool(School $school): int
    {
        self::$ran[] = ['slug' => $school->slug, 'current' => app(CurrentSchool::class)->id()];

        return self::SUCCESS;
    }
}
