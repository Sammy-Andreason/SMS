<?php

declare(strict_types=1);

namespace App\Modules\Fees\Ledger;

use App\Modules\Fees\AdjustmentRequestStatus;
use App\Modules\Fees\ClaimStatus;
use App\Modules\Fees\ConcessionStatus;
use App\Modules\Fees\DepositReleaseStatus;
use App\Modules\Fees\Jobs\GenerateDuesJob;
use App\Modules\Fees\Models\FeeAdjustmentRequest;
use App\Modules\Fees\Models\FeeConcession;
use App\Modules\Fees\Models\FeeDepositRelease;
use App\Modules\Fees\Models\FeePaymentClaim;
use App\Modules\Fees\Models\FeeRefund;
use App\Modules\Fees\Queries\DuesContext;
use App\Modules\Fees\Queries\DuesInputs;
use App\Modules\Fees\Queries\DuesScope;
use App\Modules\Fees\Queries\NeedsAttention;
use App\Modules\Fees\RefundStatus;
use App\Modules\Ledger\Contracts\CloseCheckResult;
use App\Modules\Ledger\Contracts\CloseChecks;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\SchoolClock;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;

/**
 * Fees' items of a month's close checklist (tagged `ledger.close_checks`, design 3.12, 3.15; plan G4), asked only while
 * Fees is on:
 * - `fees.approvals_waiting` (a warning): no concession, request to cancel or write off a charge, refund, or release
 *   of a security deposit (pilot plan B2.4b) dated in the month (submitted that day, in the school's time) is still
 *   waiting for a decision. Each posts when decided, on
 *   that day, so the month may be short of it. Counted whoever asks: not FeeApprovals (the current user's own queue).
 * - `fees.claims_waiting` (a warning, never a block; owner decision D6, P108): no parent's payment proof paid on a day
 *   of the month is still waiting to be checked. Proof confirmed after the close is posted in a later month (D19), so
 *   the month's receipts may be short of it.
 * - `fees.away_waiting` (blocks; Phase L ruling): no returned student's months away are waiting to be settled
 *   (NeedsAttention::away()) for a student who left on or before the month's last day. Until settled their months away
 *   stay charged (a re-issue after a second leaving charges the gap again), so the income from the month they left on
 *   is overstated; months before they left are not held.
 * - `fees.dues_generated`: "nothing is waiting to be generated as of the month's last day". It blocks the close: a
 *   charge generated after the close is dated the day it is made (design 3.7, D27), in a later month, and the month's income would be short of what fell due in it.
 * Read-only, over the enrolments the nightly job looks at as of that day (Queries\DuesScope), a chunk at a time with
 * one run's DuesContext (the defaults for an enrolment with no fee enrolment yet). Asked before the month's last
 * day, it still blocks for charges that fall due later in the month, and says how many cannot be generated yet.
 */
final readonly class FeesCloseChecks implements CloseChecks
{
    public const string NAME = 'fees.dues_generated';

    public const string APPROVALS_WAITING = 'fees.approvals_waiting';

    public const string AWAY_WAITING = 'fees.away_waiting';

    public const string CLAIMS_WAITING = 'fees.claims_waiting';

    private const int CHUNK = 200;

    public function __construct(private SchoolClock $clock, private CurrentSchool $school) {}

    public function forMonth(CarbonImmutable $month): array
    {
        return [$this->duesGenerated($month), $this->approvalsWaiting($month), $this->claimsWaiting($month), $this->awayWaiting($month)];
    }

    /**
     * It does not require a school itself (D6 review M3): with none, SchoolScope reads no rows and this would pass, but
     * forMonth() runs approvalsWaiting() before it, which requires one and throws.
     */
    private function claimsWaiting(CarbonImmutable $month): CloseCheckResult
    {
        $waiting = FeePaymentClaim::query()->where('status', ClaimStatus::Waiting)
            ->whereBetween('paid_on', [$month->startOfMonth()->toDateString(), $month->endOfMonth()->toDateString()])->count();

        return new CloseCheckResult(self::CLAIMS_WAITING, $waiting === 0, false, $waiting === 0 ? null : trans_choice('fees.close.claims_waiting', $waiting));
    }

    private function approvalsWaiting(CarbonImmutable $month): CloseCheckResult
    {
        $zone = $this->school->require()->timezone;
        $from = CarbonImmutable::parse($month->startOfMonth()->toDateString(), $zone)->utc();
        $to = $from->setTimezone($zone)->addMonth()->utc();
        $waiting = 0;
        foreach ([FeeConcession::query()->where('status', ConcessionStatus::Submitted), FeeAdjustmentRequest::query()->where('status', AdjustmentRequestStatus::Submitted), FeeRefund::query()->where('status', RefundStatus::Submitted), FeeDepositRelease::query()->where('status', DepositReleaseStatus::Requested)] as $submitted) {
            $waiting += $submitted->where('submitted_at', '>=', $from)->where('submitted_at', '<', $to)->count();
        }

        return new CloseCheckResult(self::APPROVALS_WAITING, $waiting === 0, false, $waiting === 0 ? null : trans_choice('fees.close.approvals_waiting', $waiting, ['count' => $waiting]));
    }

    private function awayWaiting(CarbonImmutable $month): CloseCheckResult
    {
        $lastDay = $month->endOfMonth()->toDateString();
        $waiting = 0;
        foreach (NeedsAttention::away() as $gaps) {
            $waiting += array_any($gaps, fn (array $gap): bool => $gap['left']->toDateString() <= $lastDay) ? 1 : 0;
        }

        return new CloseCheckResult(self::AWAY_WAITING, $waiting === 0, true, $waiting === 0 ? null : trans_choice('fees.close.away_waiting', $waiting, ['count' => $waiting]));
    }

    private function duesGenerated(CarbonImmutable $month): CloseCheckResult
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

        return new CloseCheckResult(
            self::NAME,
            $waiting === 0,
            true,
            // trans_choice() fills :count from the number itself.
            match (true) {
                $waiting === 0 => null,
                $later > 0 => trans_choice('fees.close.dues_waiting_later', $waiting, ['later' => $later]),
                default => trans_choice('fees.close.dues_waiting', $waiting, ['count' => $waiting]),
            },
        );
    }
}
