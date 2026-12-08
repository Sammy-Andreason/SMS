<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Platform\Tenancy\Models\School;
use Database\Seeders\DemoSeeder;
use Illuminate\Support\Facades\Artisan;

/**
 * The demo seed as `php artisan db:seed --class=DemoSeeder` runs it (Task 21, accounting plan G6), for the demo tests.
 * A seed takes most of a minute, so the tests that only read the seeded data share one seed per file (Phase G review
 * M-2, simplify item 1).
 */
final class DemoSeed
{
    /**
     * Runs the seeder; returns the two schools, the pilot first.
     *
     * @return array{School, School}
     */
    public static function run(): array
    {
        expect(Artisan::call('db:seed', ['--class' => DemoSeeder::class]))->toBe(0, Artisan::output());

        return [School::query()->where('slug', DemoSeeder::PILOT)->sole(), School::query()->where('slug', DemoSeeder::SECOND)->sole()];
    }
}
