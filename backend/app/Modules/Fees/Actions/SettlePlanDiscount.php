<?php

declare(strict_types=1);

namespace App\Modules\Fees\Actions;

use App\Modules\Fees\AdjustmentKind;
use App\Modules\Fees\Calculation\Input\PlanDiscountFacts;
use App\Modules\Fees\Models\FeeCharge;
use App\Modules\Fees\Models\FeeChargeAdjustment;
use App\Modules\Fees\Models\FeeHead;
use App\Modules\Fees\Models\FeePayment;
use App\Modules\Fees\Posting\PlanDiscountGiven;
use App\Modules\Fees\Queries\Outstanding;
use App\Modules\Ledger\Contracts\Poster;
use App\Platform\Audit\AuditWriter;
use App\Platform\Database\Transactions;
use App\Platform\Money\Money;
use Carbon\CarbonImmutable;
use LogicException;

/**
 * A charge's plan discount given when it has been earned (pilot plan F2.2; spec 6.1; R28, R32, R48): for each of
 * $chargeIds with an offer, its facts read (Queries\Outstanding::planDiscountFacts(), the one statement of in-time
 * money) and Calculation\PlanDiscountRule asked whether the discount should be in force. Should be and is not: one
 * `plan_discount` adjustment of the offer's amount, effective $on, by $userId or, with nobody signed in, the clerk who
 * recorded the newest payment allocated to it; P23 posted on $on; `fees.discount.given` written. Nobody approves it
 * (R48). Returns how many it gave.
 *
 * Taking a discount back when the money that earned it goes is the pilot plan's F2.3, built here as nothing: a
 * discount in force stays so. The adjustment it writes is an ordinary one, reversed as any other (ReverseAdjustment).
 *
 * Its callers pass the charges they placed money on and every charge of the students they locked that carries an
 * offer (offeredTo(), F2.2 review I1), so a charge another change brought within the rule is given its discount too.
 *
 * It checks no permission and opens no transaction: it runs inside the caller's (RecordPayment, after its P6 and before
 * its audit; ApplyAdvance, after its P8s), under the caller's locks (the students' fee enrolments, design 5.5 step 4,
 * so the facts it reads hold), with $on's month held open by the caller (step 7). It takes no lock of its own: the
 * Poster's month share lock and the journal number are the caller's month and counter again.
 */
final readonly class SettlePlanDiscount
{
    public const string AUDIT = 'fees.discount.given';

    public function __construct(private Poster $poster, private AuditWriter $audit) {}

    /** @param  list<string>  $chargeIds */
    public function handle(array $chargeIds, CarbonImmutable $on, ?string $userId = null): int
    {
        Transactions::requireTransaction('SettlePlanDiscount::handle()');
        $chargeIds = array_values(array_unique($chargeIds));
        sort($chargeIds);

        $given = 0;
        foreach (Outstanding::planDiscountFacts($chargeIds) as $facts) {
            if ($facts->discounted || ! $facts->shouldBeInForce() || $facts->offer === null) {
                continue;
            }
            $this->give($facts, $facts->offer, $on, $userId ?? self::recorder($facts->chargeId));
            $given++;
        }

        return $given;
    }

    /**
     * The charges of $studentIds that carry a plan discount offer, by id (F2.2 review I1): a caller settles them all,
     * not only those it placed money on, so a charge whose in-time money reached its net price by another change (a
     * void or a release of late money) is given its discount at the student's next payment or advance pass rather
     * than left owing what no money may be placed on.
     *
     * @param  list<string>  $studentIds
     * @return list<string>
     */
    public static function offeredTo(array $studentIds): array
    {
        return $studentIds === [] ? [] : array_values(FeeCharge::query()->whereIn('student_id', $studentIds)->whereNotNull('plan_discount_amount')->orderBy('id')->get(['id'])
            ->map(fn (FeeCharge $charge): string => $charge->id)->all());
    }

    private function give(PlanDiscountFacts $facts, Money $offer, CarbonImmutable $on, string $userId): void
    {
        $adjustment = FeeChargeAdjustment::record($facts->chargeId, AdjustmentKind::PlanDiscount, $offer, $on, (string) __('fees.adjustment.kind.plan_discount'), $userId);
        $head = FeeHead::query()->whereKey($facts->headId)->firstOrFail(['id', 'concession_account_id']);
        $this->poster->post(PlanDiscountGiven::request($adjustment->id, $facts->studentId, $head->concession_account_id, $offer, $on,
            (string) __('fees.discount.journal', ['charge' => $facts->description])));
        $this->audit->record(self::AUDIT, FeeCharge::query()->findOrFail($facts->chargeId), after: [
            'adjustment' => $adjustment->id, 'amount' => $offer->chhetrum, 'effective_on' => $on->toDateString(),
            'by' => $facts->offerBy?->toDateString(), 'in_time' => $facts->inTimePaid->chhetrum,
        ]);
    }

    /** The clerk who recorded the newest payment with money on the charge in force (a job has nobody signed in). */
    private static function recorder(string $chargeId): string
    {
        $recorder = FeePayment::query()->whereIn('id', Outstanding::allocationsInForce()->where('fee_allocations.fee_charge_id', $chargeId)
            ->join('fee_payment_lines', 'fee_payment_lines.id', '=', 'fee_allocations.fee_payment_line_id')->select('fee_payment_lines.fee_payment_id'))
            ->orderByDesc('id')->value('recorded_by_user_id');

        return is_string($recorder) ? $recorder : throw new LogicException('A plan discount was earned with no payment on the charge.');
    }
}
