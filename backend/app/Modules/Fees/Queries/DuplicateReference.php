<?php

declare(strict_types=1);

namespace App\Modules\Fees\Queries;

use App\Modules\Fees\Calculation\BankRefKey;
use App\Modules\Fees\DuplicateBankReference;
use App\Modules\Fees\DuplicateWarningKind;
use App\Modules\Fees\Models\FeeDeposit;
use App\Modules\Fees\Models\FeePayment;
use App\Modules\Fees\PaymentMethod;
use App\Platform\Ui\Table\Column;
use Illuminate\Database\Eloquent\Collection;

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
 * (cash, an opening credit), or nothing typed, finds nothing. A standing security deposit, not a cheque, into the same
 * account with the key (pilot plan B2.2a, R22) is a warning of its own kind, after the payments: RecordPayment
 * refuses it unless the clerk ticks "the same transfer", so the form shows the tick with it. Never for a cheque.
 * Payment proof from a parent waiting in the queue with the key (ClaimJournal::waiting) is a warning too, for any
 * method but a cheque, whose number is no journal number (Phase F review I2, P105): the clerk confirms the proof
 * instead, so the parent is told it is matched (claimWaiting(), which the deposit tab asks too). The claims queue
 * does not show it: there the proof opened is that waiting claim.
 *
 * standingDeposits() is the deposits' own rule, as their index holds it per student (RecordDeposit, RecordPayment).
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

        if ($method !== PaymentMethod::Cheque) {
            foreach (self::standingDeposits($depositAccountId, $key) as $deposit) {
                $warnings[] = new DuplicateWarning(DuplicateWarningKind::Deposit, $deposit);
            }
        }

        return new DuplicateFinding(
            $standing === null ? null : DuplicateBankReference::of($standing),
            $warnings,
            self::claimWaiting($method, $typed),
        );
    }

    /**
     * Whether payment proof from a parent waits with the number $typed (ClaimJournal::waiting()), for money received
     * by $method: never for a method that takes no number, nor for a cheque, whose number is no journal number.
     */
    public static function claimWaiting(PaymentMethod $method, string $typed): bool
    {
        $key = BankRefKey::normalise($typed);

        return $method->needsReference() && $method !== PaymentMethod::Cheque && $key !== '' && ClaimJournal::waiting($key);
    }

    /**
     * The standing (not voided) security deposits, not cheques, into $depositAccountId with the reference key $key,
     * oldest number first, their students loaded.
     *
     * @return Collection<int, FeeDeposit>
     */
    public static function standingDeposits(string $depositAccountId, string $key): Collection
    {
        return FeeDeposit::query()->where('deposit_account_id', $depositAccountId)->where('bank_ref_key', $key)
            ->whereNull('voided_at')->where('method', '<>', PaymentMethod::Cheque->value)->with('student')->orderBy('receipt_no')->get();
    }

    /**
     * What the clerk is shown of $deposit: its number, the bank's date, its student by name, its amount and who
     * recorded it.
     *
     * @return array{receipt: string, date: string, students: string, amount: string, recorder: string}
     */
    public static function depositDetails(FeeDeposit $deposit): array
    {
        $deposit->loadMissing(['student', 'recordedBy']);

        return [
            'receipt' => $deposit->receipt_no,
            'date' => $deposit->received_on->translatedFormat(Column::DATE_FORMAT),
            'students' => $deposit->student->fullName(),
            'amount' => $deposit->amount->format(),
            'recorder' => $deposit->recordedBy->display_name,
        ];
    }

    /** The standing (not voided) payment, not a cheque, into $depositAccountId with the reference key $key. */
    public static function standing(string $depositAccountId, string $key): ?FeePayment
    {
        return FeePayment::query()->where('deposit_account_id', $depositAccountId)->where('bank_ref_key', $key)
            ->whereNull('voided_at')->where('method', '<>', PaymentMethod::Cheque->value)->first();
    }
}
