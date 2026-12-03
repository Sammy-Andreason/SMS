<?php

declare(strict_types=1);

namespace App\Modules\Fees\People;

use App\Modules\Fees\Models\FeeCharge;
use App\Modules\Fees\Models\FeeEnrolment;
use App\Modules\Fees\Queries\Outstanding;
use App\Modules\People\Contracts\EnrolmentChangeGate;
use App\Modules\People\Models\Enrolment;
use App\Platform\Database\Transactions;
use App\Platform\Http\FieldError;
use App\Platform\Money\Money;

/**
 * Fees' EnrolmentChangeGate (design 4.3): an enrolment is not voided while money hangs on it, refused (`enrolment`,
 * `fees.enrolment.has_money`) while it has a charge with an amount in force or an allocation in force on one of its
 * charges. A charge's amount is in force while its cancellations in force leave something of it: a write-off or a
 * concession does not take a charge back (the fee was charged; a write-off is bad debt, not a mistake), so a charge
 * written off or wholly conceded still holds the enrolment (ruling, C11). The accountant cancels the charges first;
 * money paid goes back to advance, which is the student's.
 *
 * Asked by VoidEnrolment after it locks the enrolment: it locks the enrolment's fee enrolment FOR UPDATE (design 5.5
 * step 4, after People's enrolment, which every fee writer of the enrolment takes first or never takes), so a charge
 * or payment of the enrolment cannot land between this answer and the void, and reads the charges under it.
 */
final class FeesEnrolmentChangeGate implements EnrolmentChangeGate
{
    public function refusalToVoid(Enrolment $enrolment): ?FieldError
    {
        Transactions::requireTransaction('EnrolmentChangeGate::refusalToVoid()');
        FeeEnrolment::query()->where('enrolment_id', $enrolment->id)->lockForUpdate()->first();

        $charges = FeeCharge::query()->where('enrolment_id', $enrolment->id)->get(['id', 'amount']);
        $taken = Outstanding::takenOff($charges);
        $inForce = false;
        foreach ($charges as $charge) {
            if (($taken[$charge->id]['writtenOff'] ?? Money::zero())->isPositive()) {
                // A charge written off cannot be cancelled (nothing is open of it), so "cancel first" is no way out
                // (review M4): the enrolment stays (ruling C11-R1; the accountant to confirm).
                return new FieldError('enrolment', 'fees.enrolment.written_off');
            }
            $inForce = $inForce || $charge->amount->compare($taken[$charge->id]['cancelled'] ?? Money::zero()) > 0;
        }

        return $inForce || Outstanding::allocationsInForce()->whereIn('fee_allocations.fee_charge_id', $charges->modelKeys())->exists()
            ? new FieldError('enrolment', 'fees.enrolment.has_money')
            : null;
    }
}
