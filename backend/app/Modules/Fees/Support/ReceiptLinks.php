<?php

declare(strict_types=1);

namespace App\Modules\Fees\Support;

use App\Modules\Fees\Models\FeePayment;
use App\Platform\Tenancy\CurrentSchool;

/** Where a payment's receipt is, in the current school: its page and what prints it (the stored PDF or the print view). */
final class ReceiptLinks
{
    /** The receipt page (Payments\Receipt). */
    public static function page(FeePayment $payment): string
    {
        return route('fees.payments.receipt', ['school' => app(CurrentSchool::class)->require(), 'payment' => $payment->id]);
    }

    /** What prints the receipt (Http\PrintReceipt). */
    public static function print(FeePayment $payment): string
    {
        return route('fees.payments.print', ['school' => app(CurrentSchool::class)->require(), 'payment' => $payment->id]);
    }
}
