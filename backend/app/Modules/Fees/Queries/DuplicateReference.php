<?php

declare(strict_types=1);

namespace App\Modules\Fees\Queries;

use App\Modules\Fees\Calculation\BankRefKey;
use App\Modules\Fees\DuplicateBankReference;
use App\Modules\Fees\DuplicateWarningKind;
use App\Modules\Fees\Models\FeePayment;
use App\Modules\Fees\PaymentMethod;

/**
 * The duplicate journal number check (design 5.2). standing() is the rule the save refuses by, as the unique index
 * on fee_payments holds it: a payment that stands (not voided), not a cheque, into the same deposit account with the
 * same key (R6: the index leaves cheque rows out, so a cheque never refuses). RecordPayment asks it before it writes,
 * and the index is the real check.
 *
 * lookup() is the payment form's "on leaving the field" check (C8): every payment with the key of the number typed
 * (BankRefKey), read now. The standing one, unless the payment being typed is a cheque, is the refusal the save
 * would give (DuplicateBankReference, with the first receipt). The rest are warnings that refuse nothing: on a
 * voided payment, on another account, or on that account where either is a cheque. A method that takes no reference
 * (cash, an opening credit), or nothing typed, finds nothing. Payment proof from a parent waiting in the queue with
 * the key (ClaimJournal::waiting) is a warning too, for any method but a cheque, whose number is no journal number
 * (Phase F review I2, P105): the clerk confirms the proof instead, so the parent is told it is matched. The claims
 * queue does not show it: there the proof opened is that waiting claim.
 */
final class DuplicateReference
{
    public static function lookup(string $depositAccountId, PaymentMethod $method, string $typed): DuplicateFinding
    {
        $key = BankRefKey::normalise($typed);
        if (! $method->needsReference() || $key === '') {
            return new DuplicateFinding(null, []);
        }

        $standing = $method === PaymentMethod::Cheque ? null : self::standing($depositAccountId, $key);
        $warnings = [];
        foreach (FeePayment::query()->where('bank_ref_key', $key)->when($standing, fn ($payments, FeePayment $first) => $payments->whereKeyNot($first->id))->with(['lines.student', 'recordedBy'])->orderBy('received_on')->orderBy('id')->get() as $payment) {
            $warnings[] = new DuplicateWarning(match (true) {
                $payment->voided_at !== null => DuplicateWarningKind::Voided,
                $payment->deposit_account_id !== $depositAccountId => DuplicateWarningKind::OtherAccount,
                default => DuplicateWarningKind::Cheque,
            }, $payment);
        }

        return new DuplicateFinding(
            $standing === null ? null : DuplicateBankReference::of($standing),
            $warnings,
            $method !== PaymentMethod::Cheque && ClaimJournal::waiting($key),
        );
    }

    /** The standing (not voided) payment, not a cheque, into $depositAccountId with the reference key $key. */
    public static function standing(string $depositAccountId, string $key): ?FeePayment
    {
        return FeePayment::query()->where('deposit_account_id', $depositAccountId)->where('bank_ref_key', $key)
            ->whereNull('voided_at')->where('method', '<>', PaymentMethod::Cheque->value)->first();
    }
}
