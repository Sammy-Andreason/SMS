<?php

declare(strict_types=1);

namespace App\Modules\Banking\Support;

use App\Modules\Banking\Models\BankAdjustment;
use App\Modules\Banking\Models\MoneyTransfer;
use App\Modules\Banking\Posting\BankAdjustmentRecorded;
use App\Modules\Banking\Posting\TransferRecorded;
use App\Platform\Ui\Contracts\SourceLink;
use App\Platform\Ui\LinkTarget;
use App\Platform\Ui\SourceIds;

/**
 * Which Banking page shows a journal's source (manifest `sourceLinks`, plan M1 as built): a transfer's journal opens the
 * transfers list filtered to it, an adjustment's the adjustments list filtered to it (each has no page of its own). An
 * id that is not one of the school's documents has no page.
 */
final class BankingSourceLink implements SourceLink
{
    public function links(array $idsByType): array
    {
        $links = [];
        foreach ($idsByType as $type => $ids) {
            [$model, $route, $parameter, $label] = match ($type) {
                TransferRecorded::SOURCE_TYPE => [MoneyTransfer::class, 'banking.transfers', 'transfer', 'banking.source_link.transfer'],
                BankAdjustmentRecorded::SOURCE_TYPE => [BankAdjustment::class, 'banking.adjustments', 'adjustment', 'banking.source_link.adjustment'],
                default => [null, '', '', ''],
            };
            foreach ($model === null ? [] : SourceIds::pluck($model, $ids) as $id => $document) {
                $links[$type][$id] = new LinkTarget($route, [$parameter => $document], (string) __($label));
            }
        }

        return $links;
    }
}
