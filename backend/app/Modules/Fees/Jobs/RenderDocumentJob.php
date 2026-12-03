<?php

declare(strict_types=1);

namespace App\Modules\Fees\Jobs;

use App\Modules\Fees\Actions\RenderReceipt;
use App\Modules\Fees\Models\FeePayment;
use App\Platform\Tenancy\Jobs\SchoolJob;

/**
 * Renders and stores a payment's receipt PDF whose in-request render failed (design 8.2, 9.1; RenderReceipt), in
 * the payment's school. It carries the payment's id, not the model, so the payment is read inside the school's
 * context. Idempotent: it does nothing once the payment names its receipt (`receipt_file_id`). A failure throws,
 * and the queue tries again, later each time. The payment vouchers of later stages join it.
 */
final class RenderDocumentJob extends SchoolJob
{
    public int $tries = 5;

    /** @var list<int> seconds before each retry */
    public array $backoff = [30, 120, 600, 1800];

    public function __construct(public readonly string $paymentId)
    {
        parent::__construct();
    }

    public function handle(RenderReceipt $render): void
    {
        $payment = FeePayment::query()->find($this->paymentId);
        // A voided payment gets no stored original after its void (RenderReceipt::store says the same).
        if ($payment !== null && $payment->receipt_file_id === null && $payment->voided_at === null) {
            $render->store($payment);
        }
    }
}
