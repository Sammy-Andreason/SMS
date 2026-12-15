<?php

declare(strict_types=1);

namespace App\Modules\Fees\Http;

use App\Modules\Fees\Documents\ReceiptPdf;
use App\Modules\Fees\Documents\VoidReceiptPdf;
use App\Modules\Fees\Models\FeePayment;
use App\Platform\Files\FileStore;
use App\Platform\Files\Models\StoredFile;
use App\Platform\Tenancy\Models\School;
use Illuminate\Http\Response;

/**
 * GET /s/{school:slug}/fees/payments/{payment}/receipt/print: what prints a receipt (the record screen's frame, the
 * receipt page's viewer). For a voided payment, its VOID copy (VoidReceiptPdf, rendered now, never stored). For
 * one that stands, the stored PDF, inline, byte for byte, once there is one; until then (its render failed and the
 * retry has not stored it) the receipt as a web page from the payment's rows (design 8.2). The payment binds within
 * the current school, so another school's is a 404. Never cached. fees.status.view (the route).
 */
final class PrintReceipt
{
    /** $school is bound only so $payment binds by name: the tenant middleware has already made it the current school. */
    public function __invoke(School $school, FeePayment $payment, FileStore $files, ReceiptPdf $pdf, VoidReceiptPdf $void): Response
    {
        // An opening credit, or a payment from the security deposit, is no money received: it has no receipt to print
        // (C15 review M3; pilot plan B2.4a).
        abort_if(! $payment->hasReceipt(), 404);
        // A voided payment prints only marked VOID, from its rows, whether or not its original was ever stored.
        $bytes = match (true) {
            $payment->voided_at !== null => $void->render($payment),
            $payment->receipt_file_id !== null => $files->contents(StoredFile::query()->findOrFail($payment->receipt_file_id)),
            default => null,
        };

        return $bytes === null
            ? new Response($pdf->printHtml($payment), 200, [...self::HEADERS, 'Content-Type' => 'text/html; charset=UTF-8'])
            : new Response($bytes, 200, [...self::HEADERS, 'Content-Type' => 'application/pdf', 'Content-Disposition' => 'inline; filename="'.ReceiptPdf::fileName($payment).'"']);
    }

    private const array HEADERS = ['X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'private, no-store'];
}
