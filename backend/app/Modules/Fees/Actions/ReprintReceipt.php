<?php

declare(strict_types=1);

namespace App\Modules\Fees\Actions;

use App\Modules\Fees\FeesPermission;
use App\Modules\Fees\Models\FeePayment;
use App\Platform\Audit\AuditWriter;
use App\Platform\Authorization\AccessContext;
use App\Platform\Files\Models\StoredFile;
use App\Platform\Http\FieldError;
use App\Platform\Tenancy\CurrentSchool;

/**
 * A reprint of a payment's receipt (D29, design 7.1): the stored PDF itself, byte for byte (rendered and stored first
 * when its in-request render failed and no retry has stored it yet), with `fees.receipt.reprinted` in the audit log.
 * A voided payment's reprint is its VOID copy (null: nothing stored is handed back), audited with `void`. For whoever
 * may see fee status (fees.status.view). An opening credit has none (`form`, `fees.opening.no_receipt`).
 */
final readonly class ReprintReceipt
{
    public const string AUDIT = 'fees.receipt.reprinted';

    public function __construct(private CurrentSchool $current, private RenderReceipt $render, private AuditWriter $audit) {}

    public function handle(FeePayment $payment): ?StoredFile
    {
        $this->current->require();
        AccessContext::require(FeesPermission::STATUS_VIEW);
        if ($payment->isOpeningCredit()) {
            // Money these books never received has no receipt (C15 review M3).
            throw new FieldError('form', 'fees.opening.no_receipt');
        }
        if (! $payment->hasReceipt()) {
            // Nor has money taken from the security deposit (pilot plan B2.4a).
            throw new FieldError('form', 'fees.payment.from_deposit.no_receipt');
        }
        // A voided payment's copy is the VOID one, rendered from the rows and never stored (VoidReceiptPdf): audited as
        // such, with no file. store() keeps one voided meanwhile without a file too.
        $file = $payment->voided_at === null ? $this->render->store($payment) : null;
        $this->audit->record(self::AUDIT, $payment, after: $file === null ? ['receipt_no' => $payment->receipt_no, 'void' => true] : ['receipt_no' => $payment->receipt_no, 'file_id' => $file->id]);

        return $file;
    }
}
