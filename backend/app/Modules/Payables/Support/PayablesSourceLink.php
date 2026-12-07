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
use App\Platform\Ui\SourceIds;

/**
 * Which Payables page shows a journal's source (manifest `sourceLinks`, plan M1 as built): a bill's journal opens the
 * bill's page, a payment's (E3) the payment's page, a petty cash voucher's (E4) the voucher's page. An id that is not one
 * of the school's documents has no page.
 */
final class PayablesSourceLink implements SourceLink
{
    public function links(array $idsByType): array
    {
        $links = [];
        foreach ($idsByType as $type => $ids) {
            [$model, $route, $parameter, $label] = match ($type) {
                BillApproved::SOURCE_TYPE => [Bill::class, 'payables.bills.show', 'bill', 'payables.source_link.bill'],
                BillPaymentRecorded::SOURCE_TYPE => [BillPayment::class, 'payables.payments.show', 'payment', 'payables.source_link.payment'],
                PettyCashSpent::SOURCE_TYPE => [PettyCashVoucher::class, 'payables.petty_cash.show', 'voucher', 'payables.source_link.petty_cash'],
                default => [null, '', '', ''],
            };
            foreach ($model === null ? [] : SourceIds::pluck($model, $ids) as $id => $document) {
                $links[$type][$id] = new LinkTarget($route, [$parameter => $document], (string) __($label));
            }
        }

        return $links;
    }
}
