<?php

declare(strict_types=1);

namespace App\Modules\Fees\Queries;

use App\Modules\Fees\DuplicateBankReference;
use App\Modules\Fees\DuplicateWarningKind;
use App\Modules\Fees\Models\FeePayment;

/**
 * A warning of the duplicate check that refuses nothing (design 5.2, R6): the number typed is on $payment, for the
 * reason $kind. Its message, what the form shows under the field, is made once, with the payment's receipt details.
 */
final readonly class DuplicateWarning
{
    private string $message;

    public function __construct(public DuplicateWarningKind $kind, public FeePayment $payment)
    {
        $this->message = (string) __("fees.payment.reference_warning.{$kind->value}", DuplicateBankReference::details($payment));
    }

    public function message(): string
    {
        return $this->message;
    }
}
