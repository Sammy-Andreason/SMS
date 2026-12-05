<?php

declare(strict_types=1);

namespace App\Modules\Payables\Jobs;

use App\Modules\Payables\Actions\StoreVoucher;
use App\Modules\Payables\Models\BillPayment;
use App\Platform\Tenancy\Jobs\SchoolJob;

/**
 * Renders and stores a payment's voucher PDF whose in-request render failed (design 8.2, 9.1; StoreVoucher), in the
 * payment's school, as Fees' RenderDocumentJob does a receipt. It carries the payment's id, not the model, so the
 * payment is read inside the school's context. Idempotent: it does nothing once the payment names its voucher
 * (`voucher_file_id`), or once it is voided. A failure throws, and the queue tries again, later each time.
 */
final class RenderVoucherJob extends SchoolJob
{
    public int $tries = 5;

    /** @var list<int> seconds before each retry */
    public array $backoff = [30, 120, 600, 1800];

    public function __construct(public readonly string $paymentId)
    {
        parent::__construct();
    }

    public function handle(StoreVoucher $store): void
    {
        $payment = BillPayment::query()->find($this->paymentId);
        if ($payment !== null && $payment->voucher_file_id === null && $payment->voided_at === null) {
            $store->store($payment);
        }
    }
}
