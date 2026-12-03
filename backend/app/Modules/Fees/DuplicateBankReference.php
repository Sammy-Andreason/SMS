<?php

declare(strict_types=1);

namespace App\Modules\Fees;

use App\Modules\Fees\Models\FeePayment;
use App\Modules\Fees\Models\FeePaymentLine;
use App\Platform\Http\FieldError;
use App\Platform\Ui\Table\Column;

/**
 * The bank journal number is already on a payment into the same account that stands (design 5.2, D18): refused on
 * `bank_ref` (`fees.payment.duplicate_reference`), with the first receipt's number, date, students, amount and who
 * recorded it, so the clerk can see whether it is the same money. Raised by RecordPayment's own check and when the
 * duplicate index refuses a payment saved at the same moment by another clerk (R6: never for a cheque).
 */
final class DuplicateBankReference extends FieldError
{
    /** @param  array{receipt: string, date: string, students: string, amount: string, recorder: string}  $details */
    public function __construct(public readonly FeePayment $existing, array $details)
    {
        parent::__construct('bank_ref', 'fees.payment.duplicate_reference', $details);
    }

    /** The refusal naming $existing, its students (by name, in line order) and its recorder read now. */
    public static function of(FeePayment $existing): self
    {
        return new self($existing, self::details($existing));
    }

    /**
     * What the clerk is shown of $payment (also in the form's warnings, Queries\DuplicateReference): its receipt
     * number, the bank's date, its students by name in line order, its amount and who recorded it.
     *
     * @return array{receipt: string, date: string, students: string, amount: string, recorder: string}
     */
    public static function details(FeePayment $payment): array
    {
        // Loaded once when the caller has not (the lookup loads them for every payment it reads).
        $payment->loadMissing(['lines.student', 'recordedBy']);

        return [
            'receipt' => $payment->receipt_no,
            'date' => $payment->received_on->translatedFormat(Column::DATE_FORMAT),
            'students' => $payment->lines->sortBy('id')->map(fn (FeePaymentLine $line): string => $line->student->fullName())->implode(', '),
            'amount' => $payment->amount->format(),
            'recorder' => $payment->recordedBy->display_name,
        ];
    }
}
