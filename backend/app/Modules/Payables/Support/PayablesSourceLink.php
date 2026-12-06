<?php

declare(strict_types=1);

namespace App\Modules\Payables\Support;

use App\Modules\Payables\Models\Bill;
use App\Modules\Payables\Models\BillPayment;
use App\Modules\Payables\Models\PettyCashVoucher;
use App\Modules\Payables\Posting\BillApproved;
use App\Modules\Payables\Posting\BillPaymentRecorded;
use App\Modules\Payables\Posting\PettyCashSpent;
use App\Platform\Ui\Contracts\SourceLink;
use App\Platform\Ui\LinkTarget;
use Illuminate\Support\Str;

/**
 * Which Payables page shows a journal's source (manifest `sourceLinks`, plan M1 as built): a bill's journal opens the
 * bill's page, a payment's (E3) the payment's page, a petty cash voucher's (E4) the voucher's page. An id that is not one
 * of the school's documents has no page.
 */
final class PayablesSourceLink implements SourceLink
{
    public function link(string $sourceType, string $sourceId): ?LinkTarget
    {
        if (! Str::isUuid($sourceId)) {
            return null;
        }

        return match ($sourceType) {
            BillApproved::SOURCE_TYPE => Bill::query()->whereKey($sourceId)->exists()
                ? new LinkTarget('payables.bills.show', ['bill' => $sourceId], (string) __('payables.source_link.bill')) : null,
            BillPaymentRecorded::SOURCE_TYPE => BillPayment::query()->whereKey($sourceId)->exists()
                ? new LinkTarget('payables.payments.show', ['payment' => $sourceId], (string) __('payables.source_link.payment')) : null,
            PettyCashSpent::SOURCE_TYPE => PettyCashVoucher::query()->whereKey($sourceId)->exists()
                ? new LinkTarget('payables.petty_cash.show', ['voucher' => $sourceId], (string) __('payables.source_link.petty_cash')) : null,
            default => null,
        };
    }
}
