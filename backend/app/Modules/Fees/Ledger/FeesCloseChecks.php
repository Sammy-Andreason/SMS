<?php

declare(strict_types=1);

namespace App\Modules\Fees\Ledger;

use App\Modules\Fees\Jobs\GenerateDuesJob;
use App\Modules\Fees\Queries\DuesContext;
use App\Modules\Fees\Queries\DuesInputs;
use App\Modules\Fees\Queries\DuesScope;
use App\Modules\Ledger\Contracts\CloseCheckResult;
use App\Modules\Ledger\Contracts\CloseChecks;
use App\Platform\Tenancy\SchoolClock;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;

/**
 * Fees' item of a month's close checklist (tagged `ledger.close_checks`, design 3.12, 3.15): "nothing is waiting to
 * be generated as of the month's last day". It blocks the close: a charge generated after the close is dated the
 * day it is made (design 3.7, D27), in a later month, and the month's income would be short of what fell due in it.
 * Read-only, over the enrolments the nightly job looks at as of that day (Queries\DuesScope), a chunk at a time with
 * one run's DuesContext (the defaults for an enrolment with no fee enrolment yet). Asked before the month's last
 * day, it still blocks for charges that fall due later in the month, and says how many cannot be generated yet.
 */
final readonly class FeesCloseChecks implements CloseChecks
{
    public const string NAME = 'fees.dues_generated';

    private const int CHUNK = 200;

    public function __construct(private SchoolClock $clock) {}

    public function forMonth(CarbonImmutable $month): array
    {
        $lastDay = CarbonImmutable::parse($month->endOfMonth()->toDateString());
        $today = CarbonImmutable::parse($this->clock->today()->toDateString());
        $context = new DuesContext;
        $waiting = 0;
        $now = 0;

        DuesScope::enrolments($lastDay->subDays(GenerateDuesJob::DAYS_AFTER)->toDateString())->with('academicYear')
            ->chunkById(self::CHUNK, function (Collection $enrolments) use ($lastDay, $today, $context, &$waiting, &$now): void {
                foreach (DuesInputs::forMany($enrolments, $context) as $inputs) {
                    $waiting += $inputs === null ? 0 : count($inputs->charges($lastDay));
                    $now += $inputs === null || ! $today->lessThan($lastDay) ? 0 : count($inputs->charges($today));
                }
            });

        // Asked before the month's last day, some may fall due later in it and cannot be generated yet (re-review N3).
        $later = $today->lessThan($lastDay) ? $waiting - $now : 0;

        return [new CloseCheckResult(
            self::NAME,
            $waiting === 0,
            true,
            match (true) {
                $waiting === 0 => null,
                $later > 0 => trans_choice('fees.close.dues_waiting_later', $waiting, ['count' => $waiting, 'later' => $later]),
                default => trans_choice('fees.close.dues_waiting', $waiting, ['count' => $waiting]),
            },
        )];
    }
}
