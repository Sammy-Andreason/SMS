<?php

declare(strict_types=1);

namespace App\Modules\Payables\Support;

use App\Modules\Payables\Models\Bill;
use App\Modules\Payables\Posting\BillApproved;
use App\Platform\Ui\Contracts\SourceLink;
use App\Platform\Ui\LinkTarget;
use Illuminate\Support\Str;

/**
 * Which Payables page shows a journal's source (manifest `sourceLinks`, plan M1 as built): a bill's journal opens the
 * bill's page. An id that is not one of the school's bills has no page.
 */
final class PayablesSourceLink implements SourceLink
{
    public function link(string $sourceType, string $sourceId): ?LinkTarget
    {
        if ($sourceType !== BillApproved::SOURCE_TYPE || ! Str::isUuid($sourceId) || ! Bill::query()->whereKey($sourceId)->exists()) {
            return null;
        }

        return new LinkTarget('payables.bills.show', ['bill' => $sourceId], (string) __('payables.source_link.bill'));
    }
}
