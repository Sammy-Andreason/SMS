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

    /** Slug of a school the command throws for (canary for --all-schools carrying on). */
    public static ?string $failFor = null;

    protected function handleForSchool(School $school): int
    {
        if ($school->slug === self::$failFor) {
            throw new \RuntimeException("fixture failure for {$school->slug}");
        }

        self::$ran[] = ['slug' => $school->slug, 'current' => app(CurrentSchool::class)->id()];

        return self::SUCCESS;
    }
}
