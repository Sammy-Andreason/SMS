<?php

declare(strict_types=1);

namespace App\Modules\Fees\Queries;

use App\Modules\Fees\DuplicateBankReference;
use App\Modules\Fees\DuplicateWarningKind;
use App\Modules\Fees\Models\FeeDeposit;
use App\Modules\Fees\Models\FeePayment;

/**
 * A warning of the duplicate check that refuses nothing by itself (design 5.2, R6): the number typed is on $document,
 * a payment, or for the kind Deposit a security deposit (pilot plan B2.2a), for the reason $kind. Its message, what
 * the form shows under the field, is made once, with the document's receipt details.
 */
final readonly class DuplicateWarning
{
    private string $message;

    public function __construct(public DuplicateWarningKind $kind, public FeePayment|FeeDeposit $document)
    {
        $details = $document instanceof FeeDeposit ? DuplicateReference::depositDetails($document) : DuplicateBankReference::details($document);
        $this->message = (string) __("fees.payment.reference_warning.{$kind->value}", $details);
    }

    public function message(): string
    {
        return $this->message;
    }
}
