<?php

declare(strict_types=1);

namespace App\Modules\Fees\Http;

use App\Modules\Fees\DepositKind;
use App\Modules\Fees\Documents\DepositReceiptPdf;
use App\Modules\Fees\Models\FeeDeposit;
use App\Platform\Tenancy\Models\School;
use Illuminate\Http\Response;

/**
 * GET /s/{school:slug}/fees/deposits/{deposit}/receipt/print (pilot plan B2.6): a security deposit's receipt as a web
 * page to print (DepositReceiptPdf::printHtml(), from the deposit's rows; never stored, R23), marked VOID once voided.
 * An opening deposit, brought from the old books, has no receipt of this school's to print (as an opening credit has
 * none, C15 review M3; ruling R133): 404. The deposit binds within the current school, so another school's is a 404.
 * Never cached. fees.status.view (the route).
 */
final class PrintDepositReceipt
{
    /** $school is bound only so $deposit binds by name: the tenant middleware has already made it the current school. */
    public function __invoke(School $school, FeeDeposit $deposit, DepositReceiptPdf $pdf): Response
    {
        abort_if($deposit->kind !== DepositKind::Received, 404);

        return new Response($pdf->printHtml($deposit), 200, ['X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'private, no-store', 'Content-Type' => 'text/html; charset=UTF-8']);
    }
}
