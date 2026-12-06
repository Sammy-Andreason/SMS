<?php

declare(strict_types=1);

namespace App\Modules\Banking\Support;

use App\Modules\Banking\Models\BankAdjustment;
use App\Modules\Banking\Models\MoneyTransfer;
use App\Modules\Banking\Posting\BankAdjustmentRecorded;
use App\Modules\Banking\Posting\TransferRecorded;
use App\Platform\Ui\Contracts\SourceLink;
use App\Platform\Ui\LinkTarget;
use Illuminate\Support\Str;

/**
 * Which Banking page shows a journal's source (manifest `sourceLinks`, plan M1 as built): a transfer's journal opens the
 * transfers list filtered to it, an adjustment's the adjustments list filtered to it (each has no page of its own). An
 * id that is not one of the school's documents has no page.
 */
final class BankingSourceLink implements SourceLink
{
    public function link(string $sourceType, string $sourceId): ?LinkTarget
    {
        if (! Str::isUuid($sourceId)) {
            return null;
        }

        return match ($sourceType) {
            TransferRecorded::SOURCE_TYPE => MoneyTransfer::query()->whereKey($sourceId)->exists()
                ? new LinkTarget('banking.transfers', ['transfer' => $sourceId], (string) __('banking.source_link.transfer')) : null,
            BankAdjustmentRecorded::SOURCE_TYPE => BankAdjustment::query()->whereKey($sourceId)->exists()
                ? new LinkTarget('banking.adjustments', ['adjustment' => $sourceId], (string) __('banking.source_link.adjustment')) : null,
            default => null,
        };
    }
}
