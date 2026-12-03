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
    public function __construct(public readonly FeePayment $existing, string $students, string $recorder)
    {
        parent::__construct('bank_ref', 'fees.payment.duplicate_reference', [
            'receipt' => $existing->receipt_no,
            'date' => $existing->received_on->translatedFormat(Column::DATE_FORMAT),
            'students' => $students,
            'amount' => $existing->amount->format(),
            'recorder' => $recorder,
        ]);
    }

    /** The refusal naming $existing, its students (by name, in line order) and its recorder read now. */
    public static function of(FeePayment $existing): self
    {
        $names = $existing->lines()->orderBy('id')->with('student')->get()->map(fn (FeePaymentLine $line): string => $line->student->fullName())->implode(', ');

        return new self($existing, $names, $existing->recordedBy->display_name);
    }
}
