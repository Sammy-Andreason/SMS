<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Modules\Fees\Actions\ApproveAdjustmentRequest;
use App\Modules\Fees\Models\FeeAdjustmentRequest;
use App\Modules\Fees\Models\FeeCharge;
use App\Modules\People\Models\Enrolment;
use App\Platform\Authorization\Role;
use App\Platform\Identity\Models\User;
use App\Platform\Money\Money;
use App\Platform\Tenancy\Models\School;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * The cancellation and write-off tests' fixtures (CancelChargeTest, WriteOffTest, the screens), on FeeDues::school():
 * Pema enrolled from March, the accountant signed in, and a principal to decide; the books' net of an account.
 * Needs a test clock in November 2026.
 */
final class FeeCancellations
{
    /** @return array{school: School, accountant: User, principal: User, pema: Enrolment} */
    public static function school(): array
    {
        ['school' => $school, 'accountant' => $accountant, 'section' => $section] = FeeDues::school();
        $pema = FeeEnrolments::enrol($section, 'Pema');
        $principal = FeeConcessions::userWith($school, Role::Principal);
        ActsInSchool::signedIn($school, $accountant);

        return ['school' => $school, 'accountant' => $accountant, 'principal' => $principal, 'pema' => $pema];
    }

    /**
     * Dues generated for $enrolment as of $asOf with the clock on $day (a charge is issued the day it is made), then
     * the clock back where it was: a charge older than today's month.
     */
    public static function generateOn(Enrolment $enrolment, string $asOf, string $day = '2026-10-20 10:00:00'): void
    {
        $now = Carbon::now();
        Carbon::setTestNow($day);
        try {
            FeeDues::generate($enrolment, $asOf);
        } finally {
            Carbon::setTestNow($now);
        }
    }

    /** $request approved by $principal (signed in for it), then $back signed in again. */
    public static function approve(School $school, FeeAdjustmentRequest $request, User $principal, User $back): FeeAdjustmentRequest
    {
        return FeeConcessions::decideAs($school, $principal, $back, fn (): FeeAdjustmentRequest => app(ApproveAdjustmentRequest::class)->handle($request));
    }

    /** The account's credits less its debits, as the books hold them (income and receivable read with their sign). */
    public static function net(string $accountId, ?string $studentId = null): string
    {
        $net = DB::table('journal_lines')->where('account_id', $accountId)->when($studentId, fn ($q, string $id) => $q->where('party_id', $id))
            ->selectRaw('(coalesce(sum(credit_amount), 0) - coalesce(sum(debit_amount), 0))::bigint as net')->value('net');

        return Money::chhetrum(is_numeric($net) ? (int) $net : 0)->format();
    }

    /** $enrolment's one charge covering $month. */
    public static function chargeFor(Enrolment $enrolment, string $month): FeeCharge
    {
        return FeeCharge::query()->where('enrolment_id', $enrolment->id)->where('covers_from', '<=', $month)->where('covers_to', '>=', $month)->sole();
    }
}
