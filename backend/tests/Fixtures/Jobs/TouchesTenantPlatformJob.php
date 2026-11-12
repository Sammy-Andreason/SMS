<?php

declare(strict_types=1);

namespace Tests\Fixtures\Jobs;

use App\Platform\Tenancy\Jobs\PlatformJob;
use Illuminate\Support\Facades\DB;

/** Test-only: counts fixture tenant rows with raw SQL, which a school-less job must not see. */
final class TouchesTenantPlatformJob extends PlatformJob
{
    public static ?int $count = null;

    public function handle(): void
    {
        $count = DB::scalar('select count(*) from fixture_parents');
        self::$count = is_numeric($count) ? (int) $count : null;
    }
}
