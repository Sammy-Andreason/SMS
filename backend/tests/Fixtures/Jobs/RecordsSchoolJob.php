<?php

declare(strict_types=1);

namespace Tests\Fixtures\Jobs;

use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\Jobs\SchoolJob;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/** Test-only: records which school the handler saw, and can be told to throw. */
final class RecordsSchoolJob extends SchoolJob
{
    /** @var list<array{current: string|null, setting: string}> */
    public static array $seen = [];

    /** The school_id the log context held while the last job ran. */
    public static mixed $contextSchool = null;

    public function __construct(private readonly bool $fail = false)
    {
        parent::__construct();
    }

    public function handle(CurrentSchool $current): void
    {
        $setting = DB::scalar("select current_setting('app.school_id', true)");
        self::$seen[] = ['current' => $current->id(), 'setting' => is_string($setting) ? $setting : ''];
        self::$contextSchool = Context::get('school_id');

        if ($this->fail) {
            throw new RuntimeException('Fixture job failed on purpose.');
        }
    }
}
