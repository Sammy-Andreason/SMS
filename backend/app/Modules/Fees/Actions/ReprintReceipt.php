<?php

declare(strict_types=1);

namespace App\Modules\Fees\Actions;

use App\Modules\Fees\FeesPermission;
use App\Modules\Fees\Models\FeePayment;
use App\Platform\Audit\AuditWriter;
use App\Platform\Authorization\AccessContext;
use App\Platform\Files\Models\StoredFile;
use App\Platform\Tenancy\CurrentSchool;

/**
 * A reprint of a payment's receipt (D29, design 7.1): the stored PDF itself, byte for byte (rendered and stored first
 * when its in-request render failed and no retry has stored it yet), with `fees.receipt.reprinted` in the audit log.
 * For whoever may see fee status (fees.status.view).
 */
final readonly class ReprintReceipt
{
    public const string AUDIT = 'fees.receipt.reprinted';

    public function __construct(private CurrentSchool $current, private RenderReceipt $render, private AuditWriter $audit) {}

    public function handle(FeePayment $payment): StoredFile
    {
        $this->current->require();
        AccessContext::require(FeesPermission::STATUS_VIEW);

        $file = $this->render->store($payment);
        $this->audit->record(self::AUDIT, $payment, after: ['receipt_no' => $payment->receipt_no, 'file_id' => $file->id]);

        return $file;
    }
}
