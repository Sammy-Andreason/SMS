<?php

declare(strict_types=1);

namespace App\Modules\Fees\Actions;

use App\Modules\Fees\Actions\Concerns\AdjustsCharges;
use App\Modules\Fees\AdjustmentKind;
use App\Modules\Fees\FeesPermission;
use App\Modules\Fees\Models\FeeAdjustmentRequest;
use App\Modules\Fees\Models\FeeCharge;
use App\Modules\Fees\Queries\ChargeFactsReader;
use App\Modules\Fees\Queries\Outstanding;
use App\Platform\Authorization\AccessContext;
use App\Platform\Database\FormId;
use App\Platform\Http\FieldError;
use App\Platform\Http\FieldInput;
use App\Platform\Money\Money;
use App\Platform\Tenancy\CurrentSchool;
use Closure;
use Illuminate\Database\QueryException;

/**
 * Asks for part or all of what is still owed on a charge to be written off (design 3.6, D26), with a reason:
 * fees.writeoff.request (the accountant's). A write-off always waits for the principal (fees.writeoff.approve,
 * ApproveAdjustmentRequest, which writes it through WriteOffCharge and posts P5); this writes the request only.
 * Refused: an amount that is not positive, or more than is owed now (`amount`, `fees.writeoff.more_than_owed`), and a
 * charge with a request already waiting (`charge`, `fees.adjustment.open_request`).
 *
 * Idempotent by the form's id (design 5.3, FormId): a resent save returns the request saved under it; another
 * submission under the id is `form`, `fees.writeoff.changed`. Not under Transactions::flat (Concerns\AdjustsCharges).
 * Locks: the student FOR KEY SHARE, the student's fee enrolments FOR UPDATE, so what is owed is read as it is.
 */
final readonly class RequestWriteOff
{
    use AdjustsCharges;

    public function __construct(private CurrentSchool $current) {}

    public function handle(FeeCharge $charge, Money $amount, string $reason, ?string $id = null): FeeAdjustmentRequest
    {
        $this->current->require();
        $userId = AccessContext::require(FeesPermission::WRITEOFF_REQUEST)->userId;
        $id = FormId::newOrValid($id, new FieldError('form', 'fees.writeoff.id_invalid'));
        $reason = FieldInput::requiredText($reason, new FieldError('reason', 'fees.writeoff.reason_required'));
        if (! $amount->isPositive()) {
            throw new FieldError('amount', 'fees.writeoff.amount_positive');
        }
        $same = fn (FeeAdjustmentRequest $request): bool => $request->kind === AdjustmentKind::WriteOff
            && [$request->fee_charge_id, $request->amount->chhetrum, $request->reason] === [$charge->id, $amount->chhetrum, $reason];

        return self::requestOnce(
            fn (): FeeAdjustmentRequest => $this->write($charge, $amount, $reason, $id, $userId, $same),
            fn (QueryException $e): ?FeeAdjustmentRequest => FormId::answer($e, FeeAdjustmentRequest::query(), $id, $same, self::changed(), new FieldError('form', 'fees.writeoff.id_invalid')),
        );
    }

    /** @param  Closure(FeeAdjustmentRequest): bool  $same */
    private function write(FeeCharge $charge, Money $amount, string $reason, string $id, string $userId, Closure $same): FeeAdjustmentRequest
    {
        self::lockCharge($charge);
        $existing = FormId::find(FeeAdjustmentRequest::query(), $id, $same, self::changed());
        if ($existing !== null) {
            return $existing;
        }
        self::noOpenRequest(ChargeFactsReader::openRequest($charge));
        if ($amount->compare(Outstanding::ofCharge($charge)) > 0) {
            throw new FieldError('amount', 'fees.writeoff.more_than_owed');
        }

        return FeeAdjustmentRequest::submit($charge, AdjustmentKind::WriteOff, $amount, null, $reason, $id, $userId);
    }

    private static function changed(): FieldError
    {
        return new FieldError('form', 'fees.writeoff.changed');
    }
}
