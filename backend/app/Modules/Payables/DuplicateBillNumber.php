<?php

declare(strict_types=1);

namespace App\Modules\Payables;

use App\Platform\Http\FieldError;

/**
 * A supplier's bill number already on another of that supplier's bills that stands (not rejected or void): refused on
 * `supplier_bill_no` with the first bill, so the form can say which (its date and description) and link to it.
 */
final class DuplicateBillNumber extends FieldError
{
    public function __construct(public readonly string $firstBillId, string $billDate, string $description)
    {
        parent::__construct('supplier_bill_no', 'payables.bill.duplicate_number', ['date' => $billDate, 'description' => $description]);
    }
}
