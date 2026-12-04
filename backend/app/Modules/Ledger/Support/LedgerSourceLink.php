<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Support;

use App\Modules\Ledger\Actions\PostManualJournal;
use App\Modules\Ledger\Models\JournalDraft;
use App\Platform\Ui\Contracts\SourceLink;
use App\Platform\Ui\LinkTarget;
use Illuminate\Support\Str;

/**
 * Which Ledger page shows a manual journal's source (manifest `sourceLinks`, plan M1): its draft, read only once
 * posted. An id that is not one of the school's drafts has no page.
 */
final class LedgerSourceLink implements SourceLink
{
    public function link(string $sourceType, string $sourceId): ?LinkTarget
    {
        if ($sourceType !== PostManualJournal::SOURCE_TYPE || ! Str::isUuid($sourceId) || ! JournalDraft::query()->whereKey($sourceId)->exists()) {
            return null;
        }

        return new LinkTarget('ledger.manual.edit', ['draft' => $sourceId], (string) __('ledger.source_link.manual'));
    }
}
