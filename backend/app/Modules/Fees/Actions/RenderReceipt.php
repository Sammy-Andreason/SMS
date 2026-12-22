<?php

declare(strict_types=1);

namespace App\Modules\Fees\Actions;

use App\Modules\Fees\Documents\ReceiptPdf;
use App\Modules\Fees\Jobs\RenderDocumentJob;
use App\Modules\Fees\Models\FeePayment;
use App\Platform\Database\ScrubbedFailure;
use App\Platform\Database\Transactions;
use App\Platform\Files\FileStore;
use App\Platform\Files\Models\StoredFile;
use Throwable;

/**
 * Stores a payment's receipt PDF (D29, design 8.2), right after the payment commits, in the same request: rendered
 * (Documents\ReceiptPdf), put in the school's files, and named on the payment (`receipt_file_id`, set once, N4).
 * handle() never throws: if rendering or storing fails, the payment stands, the failure is reported, and
 * RenderDocumentJob tries again later; the screen shows the print view from the payment's rows meanwhile.
 *
 * store() is the work itself, and throws (the job's retry, a reprint of a receipt not stored yet). It renders before
 * it locks anything, then locks the payment's row FOR UPDATE (fee_payments keeps UPDATE) and stores the file only
 * while none is named, so two renders at once (the request and a retry, a double submit) store one file.
 */
final readonly class RenderReceipt
{
    /** The module key the receipts are stored under. */
    public const string MODULE = 'fees';

    public function __construct(private ReceiptPdf $pdf, private FileStore $files) {}

    public function handle(FeePayment $payment): void
    {
        try {
            $this->store($payment);
        } catch (Throwable $e) {
            report(ScrubbedFailure::of("Receipt of payment [{$payment->id}]", $e));
            RenderDocumentJob::dispatch($payment->id);
        }
    }

    /**
     * The payment's stored receipt, rendered and stored now when it has none. $payment is told its file, so a second
     * call on the same model renders nothing. A voided payment with none stays without one (null): an unmarked
     * receipt rendered after its void would be no original (N4); its copy is the VOID one, on demand. A payment that is
     * no money received (an opening credit, a payment from the security deposit: FeePayment::hasReceipt()) has no
     * receipt, so none is rendered or stored (null).
     */
    public function store(FeePayment $payment): ?StoredFile
    {
        if (! $payment->hasReceipt()) {
            return null;
        }
        if ($payment->receipt_file_id !== null) {
            return StoredFile::query()->findOrFail($payment->receipt_file_id);
        }
        if ($payment->voided_at !== null) {
            return null;
        }

        $bytes = $this->pdf->render($payment);
        $file = Transactions::run(function () use ($payment, $bytes): ?StoredFile {
            $row = FeePayment::query()->whereKey($payment->id)->lockForUpdate()->firstOrFail();
            if ($row->receipt_file_id !== null) {
                // Another render stored it first: that file is the receipt.
                return StoredFile::query()->findOrFail($row->receipt_file_id);
            }
            if ($row->voided_at !== null) {
                // Voided while this rendered: nothing is stored.
                return null;
            }
            $stored = $this->files->putGenerated($bytes, self::MODULE, 'application/pdf', ReceiptPdf::fileName($row));
            $row->receipt_file_id = $stored->id;
            $row->save();

            return $stored;
        });
        if ($file === null) {
            return null;
        }
        $payment->receipt_file_id = $file->id;
        $payment->syncOriginalAttribute('receipt_file_id');

        return $file;
    }
}
