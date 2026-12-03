<?php

declare(strict_types=1);

namespace App\Modules\Fees\Actions;

use App\Modules\Fees\Actions\Concerns\ChangesFeeEnrolment;
use App\Modules\Fees\ConcessionMethod;
use App\Modules\Fees\ConcessionStatus;
use App\Modules\Fees\FeeBasis;
use App\Modules\Fees\FeesPermission;
use App\Modules\Fees\Models\FeeConcession;
use App\Modules\Fees\Models\FeeConcessionType;
use App\Modules\Fees\Models\FeeHead;
use App\Modules\People\Models\Enrolment;
use App\Platform\Authorization\AccessContext;
use App\Platform\Database\Transactions;
use App\Platform\Database\Violation;
use App\Platform\Http\FieldError;
use App\Platform\Http\FieldInput;
use App\Platform\Money\Money;
use App\Platform\Tenancy\CurrentSchool;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;

/**
 * Proposes a concession on one head of a student's fees (design 3.5, 6.3, D11), submitted at once for the principal
 * to decide (D34: never its maker): of a type, a percent of each charge ($rate, from 0 to 1, as a decimal string) or
 * a fixed amount per month ($amount), from $fromMonth and, when given, to $toMonth (firsts of months, $toMonth
 * included), with its reason. Until it is approved it does nothing; once approved it reduces each charge of its head
 * made after that, from its first month (D13). No discount is ever made by itself (D12).
 *
 * Refused: a blank reason (`reason`, `fees.concession.reason_required`); for a percent, a rate that is not a decimal
 * above 0 and at most 1, of at most six places (`rate`, `fees.concession.rate_invalid`); for a fixed one, no amount
 * above nothing (`amount`, `fees.concession.amount_required`) or a head with no months (`method`,
 * `fees.concession.fixed_needs_plan_head`); a month that is not a first of month (`from_month` or `to_month`,
 * `fees.enrolment.not_first_of_month`); an end before the start (`to_month`, `fees.enrolment.months_reversed`); an
 * archived type (`fee_concession_type_id`, `fees.concession.type_archived`); an archived head, or one never
 * generated (ad hoc: `fee_head_id`, `fees.concession.head_not_generated`); a start outside the billing period
 * (`from_month`, `fees.enrolment.month_not_billed`); months that overlap another concession of the same type on the
 * same head, not rejected (`from_month`, `fees.concession.overlaps`, the exclusion constraint's answer). Needs
 * fees.concession.manage. In one transaction: the type and the head read FOR SHARE, then the enrolment's fee
 * enrolment, made with the defaults if it has none (EnsureFeeEnrolment), locked FOR UPDATE (plan lock order); a
 * refusal makes nothing. Auditable writes `fees.concession.created`.
 */
final readonly class ProposeConcession
{
    use ChangesFeeEnrolment;

    /** A concession's rate: above 0 and at most 1, of at most six places (numeric(9,6)). */
    private const string RATE = '/^(?:0\.\d{1,6}|1(?:\.0{1,6})?)$/D';

    public function __construct(private CurrentSchool $current, private EnsureFeeEnrolment $ensure) {}

    public function handle(
        Enrolment $enrolment,
        FeeConcessionType $type,
        FeeHead $head,
        ConcessionMethod $method,
        ?string $rate,
        ?Money $amount,
        CarbonImmutable $fromMonth,
        ?CarbonImmutable $toMonth,
        string $reason,
    ): FeeConcession {
        $this->current->require();
        $userId = AccessContext::require(FeesPermission::CONCESSION_MANAGE)->userId;
        $reason = FieldInput::requiredText($reason, new FieldError('reason', 'fees.concession.reason_required'));
        if ($method === ConcessionMethod::Percent) {
            $rate = trim((string) $rate);
            if (preg_match(self::RATE, $rate) !== 1 || ! is_numeric($rate) || bccomp($rate, '0', 6) <= 0) {
                throw new FieldError('rate', 'fees.concession.rate_invalid');
            }
            $amount = null;
        } else {
            if ($amount === null || ! $amount->isPositive()) {
                throw new FieldError('amount', 'fees.concession.amount_required');
            }
            $rate = null;
        }
        $fromMonth = self::firstOfMonth($fromMonth, 'from_month');
        $toMonth = $toMonth === null ? null : self::firstOfMonth($toMonth, 'to_month');
        if ($toMonth !== null && $toMonth->lessThan($fromMonth)) {
            throw new FieldError('to_month', 'fees.enrolment.months_reversed');
        }

        return Transactions::run(function () use ($enrolment, $type, $head, $method, $rate, $amount, $fromMonth, $toMonth, $reason, $userId): FeeConcession {
            $type = FeeConcessionType::query()->sharedLock()->findOrFail($type->id);
            if ($type->archived_at !== null) {
                throw new FieldError('fee_concession_type_id', 'fees.concession.type_archived');
            }
            $head = FeeHead::query()->sharedLock()->findOrFail($head->id);
            if ($head->archived_at !== null || $head->basis === FeeBasis::AdHoc) {
                throw new FieldError('fee_head_id', 'fees.concession.head_not_generated');
            }
            if ($method === ConcessionMethod::FixedPerMonth && $head->basis !== FeeBasis::Plan) {
                throw new FieldError('method', 'fees.concession.fixed_needs_plan_head');
            }

            $locked = self::lockFeeEnrolment($this->ensure->handle($enrolment));
            if (! $locked->bills($fromMonth)) {
                throw new FieldError('from_month', 'fees.enrolment.month_not_billed');
            }

            $concession = new FeeConcession([
                'fee_enrolment_id' => $locked->id,
                'fee_concession_type_id' => $type->id,
                'fee_head_id' => $head->id,
                'method' => $method,
                'rate' => $rate,
                'amount' => $amount,
                'from_month' => $fromMonth->toDateString(),
                'to_month' => $toMonth?->toDateString(),
                'reason' => $reason,
                'status' => ConcessionStatus::Submitted,
            ]);
            $concession->forceFill(['submitted_by_user_id' => $userId, 'submitted_at' => now()]);

            try {
                $concession->save();
            } catch (QueryException $e) {
                throw Violation::is($e, 'fee_concessions_no_overlap') ? new FieldError('from_month', 'fees.concession.overlaps') : $e;
            }

            return $concession;
        });
    }
}
