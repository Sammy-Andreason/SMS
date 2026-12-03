<?php

declare(strict_types=1);

namespace App\Modules\Fees\Actions;

use App\Modules\Fees\Actions\Concerns\HandlesRefunds;
use App\Modules\Fees\FeesPermission;
use App\Modules\Fees\Models\FeePayment;
use App\Modules\Fees\Models\FeePaymentLine;
use App\Modules\Fees\Models\FeeRefund;
use App\Modules\Fees\Queries\Outstanding;
use App\Modules\Fees\Queries\Schema\SettlementTriggers;
use App\Platform\Authorization\AccessContext;
use App\Platform\Database\FormId;
use App\Platform\Database\Transactions;
use App\Platform\Database\Violation;
use App\Platform\Http\FieldError;
use App\Platform\Http\FieldInput;
use App\Platform\Money\Money;
use App\Platform\Tenancy\CurrentSchool;
use Closure;
use Illuminate\Database\QueryException;

/**
 * Asks for part or all of what a payment line holds in advance to be paid back to its student (design 3.6, 6.3; D25:
 * only advance, an overpayment or a duplicate), with a reason: fees.refund.request (the accountant's). It waits for
 * the principal (ApproveRefund), posts nothing, and from now on holds its part of the line, so no charge takes it
 * meanwhile (Queries\Outstanding, the line-usage trigger). Refused: an amount that is not positive (`amount`,
 * `fees.refund.amount_positive`) or more than the line holds now (`amount`, `fees.refund.more_than_advance`), a blank
 * reason, and a line of a voided payment (`line`, `fees.refund.payment_voided`), each read under the locks.
 *
 * Idempotent by the form's id (design 5.3, Platform\Database\FormId): a resent save returns the refund saved under
 * it; another submission under the id is `form`, `fees.refund.changed`; an id no UUID, or one another school holds,
 * `form`, `fees.refund.id_invalid`. Not under Transactions::flat: the answer after a rollback needs the rollback.
 * Locks (Concerns\HandlesRefunds::lockLine()): the student, their fee enrolments, the line's payment.
 */
final readonly class RequestRefund
{
    use HandlesRefunds;

    public function __construct(private CurrentSchool $current) {}

    public function handle(FeePaymentLine $line, Money $amount, string $reason, ?string $id = null): FeeRefund
    {
        $this->current->require();
        $userId = AccessContext::require(FeesPermission::REFUND_REQUEST)->userId;
        $invalid = new FieldError('form', 'fees.refund.id_invalid');
        $id = FormId::newOrValid($id, $invalid);
        $reason = FieldInput::requiredText($reason, new FieldError('reason', 'fees.refund.reason_required'));
        if (! $amount->isPositive()) {
            throw new FieldError('amount', 'fees.refund.amount_positive');
        }
        $same = fn (FeeRefund $refund): bool => [$refund->fee_payment_line_id, $refund->amount->chhetrum, $refund->reason] === [$line->id, $amount->chhetrum, $reason];
        $changed = new FieldError('form', 'fees.refund.changed');

        try {
            return Transactions::run(fn (): FeeRefund => $this->write($line, $amount, $reason, $id, $userId, $same, $changed));
        } catch (QueryException $e) {
            // The backstops, if the checks under the locks were ever passed by: each its own refusal (review M5).
            return FormId::answer($e, FeeRefund::query(), $id, $same, $changed, $invalid) ?? throw match (true) {
                Violation::is($e, SettlementTriggers::REFUND_WITHIN_LINE) => new FieldError('amount', 'fees.refund.more_than_advance'),
                Violation::is($e, SettlementTriggers::REFUND_OF_STANDING_PAYMENT) => new FieldError('line', 'fees.refund.payment_voided'),
                default => $e,
            };
        }
    }

    /** @param  Closure(FeeRefund): bool  $same */
    private function write(FeePaymentLine $line, Money $amount, string $reason, string $id, string $userId, Closure $same, FieldError $changed): FeeRefund
    {
        self::lockLine($line);
        $existing = FormId::find(FeeRefund::query(), $id, $same, $changed);
        if ($existing !== null) {
            return $existing;
        }
        if (FeePayment::query()->whereKey($line->fee_payment_id)->whereNotNull('voided_at')->exists()) {
            throw new FieldError('line', 'fees.refund.payment_voided');
        }
        if ($amount->compare(Outstanding::heldOnLine($line)) > 0) {
            throw new FieldError('amount', 'fees.refund.more_than_advance');
        }

        return FeeRefund::submit($line, $amount, $reason, $id, $userId);
    }
}
