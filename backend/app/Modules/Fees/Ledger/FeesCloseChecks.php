<?php

declare(strict_types=1);

namespace App\Modules\Fees\Ledger;

use App\Modules\Fees\Calculation\ExpectedCharge;
use App\Modules\Fees\Models\FeeEnrolment;
use App\Modules\Fees\Models\FeePlanInstalment;
use App\Modules\Fees\Queries\DuesInputs;
use App\Modules\Ledger\Contracts\BooksSetup;
use App\Modules\Ledger\Contracts\CloseCheckResult;
use App\Modules\Ledger\Contracts\CloseChecks;
use App\Modules\Ledger\Contracts\Periods;
use App\Modules\People\EnrolmentStatus;
use App\Modules\People\Models\Enrolment;
use Carbon\CarbonImmutable;

/**
 * Fees' item of a month's close checklist (tagged `ledger.close_checks`, design 3.12): "no charge is waiting to be
 * generated with its issue day in the month". It blocks the close: a charge of the month generated after it would
 * be issued on a later day (design 3.7), and the month's income would be short. Read-only: for every enrolment not
 * void of a year whose calendar issues a row in the month, what generation would add as of the month's last day
 * (Queries\DuesInputs; the defaults for an enrolment with no fee enrolment yet), counting the charges of rows issued
 * in the month.
 */
final readonly class FeesCloseChecks implements CloseChecks
{
    public const string NAME = 'fees.dues_generated';

    public function __construct(private Periods $periods, private BooksSetup $books) {}

    public function forMonth(CarbonImmutable $month): array
    {
        $from = $month->startOfMonth()->toDateString();
        $to = $month->endOfMonth()->toDateString();
        $years = FeePlanInstalment::query()->whereBetween('issue_on', [$from, $to])->select('academic_year_id');
        $earliestOpen = $this->periods->earliestOpenDate($this->books->switchOverDate());

        $waiting = 0;
        $enrolments = Enrolment::query()->whereIn('academic_year_id', $years)->where('status', '!=', EnrolmentStatus::Void)->with('academicYear')->get();
        $feeEnrolments = FeeEnrolment::query()->whereIn('enrolment_id', $enrolments->modelKeys())->get()->keyBy('enrolment_id');
        foreach ($enrolments as $enrolment) {
            $fees = $feeEnrolments->get($enrolment->id);
            $inputs = $fees === null ? DuesInputs::forDefaults($enrolment) : DuesInputs::read($enrolment, $fees);
            if ($inputs === null) {
                continue;
            }
            $waiting += count(array_filter(
                $inputs->charges(CarbonImmutable::parse($to), $earliestOpen),
                function (ExpectedCharge $charge) use ($inputs, $from, $to): bool {
                    $issueOn = $inputs->instalment((string) $charge->instalmentId)->issueOn->toDateString();

                    return $issueOn >= $from && $issueOn <= $to;
                },
            ));
        }

        return [new CloseCheckResult(
            self::NAME,
            $waiting === 0,
            true,
            $waiting === 0 ? null : trans_choice('fees.close.dues_waiting', $waiting, ['count' => $waiting]),
        )];
    }
}
