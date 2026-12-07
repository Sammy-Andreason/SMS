<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Support;

use App\Modules\Ledger\Actions\PostManualJournal;
use App\Modules\Ledger\Models\JournalDraft;
use App\Modules\Ledger\Models\OpeningEntry;
use App\Modules\Ledger\Models\OutstandingItem;
use App\Modules\Ledger\Models\OutstandingList;
use App\Platform\Ui\Contracts\SourceLink;
use App\Platform\Ui\LinkTarget;
use App\Platform\Ui\SourceIds;

/**
 * Which Ledger page shows a manual journal's source (manifest `sourceLinks`, plan M1): its draft, read only once
 * posted; the opening journal's: the opening balances (L4); and a bank's outstanding items at switch-over (I-3).
 * An id that is not one of the school's drafts has no page.
 */
final class LedgerSourceLink implements SourceLink
{
    public function links(array $idsByType): array
    {
        $links = [];
        foreach ($idsByType as $type => $ids) {
            $target = match ($type) {
                OutstandingItem::SOURCE_TYPE, OutstandingList::SOURCE_TYPE => new LinkTarget('ledger.outstanding', [], (string) __('ledger.source_link.outstanding')),
                OpeningEntry::SOURCE_TYPE => new LinkTarget('ledger.opening', [], (string) __('ledger.source_link.opening')),
                default => null,
            };
            if ($target !== null) {
                $links[$type] = array_fill_keys($ids, $target);
            } elseif ($type === PostManualJournal::SOURCE_TYPE) {
                foreach (SourceIds::pluck(JournalDraft::class, $ids) as $id => $draft) {
                    $links[$type][$id] = new LinkTarget('ledger.manual.edit', ['draft' => $draft], (string) __('ledger.source_link.manual'));
                }
            }
        }

        return $links;
    }
}
