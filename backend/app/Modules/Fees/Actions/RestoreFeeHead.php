<?php

declare(strict_types=1);

namespace App\Modules\Fees\Actions;

use App\Modules\Fees\Models\FeeHead;
use App\Platform\Database\Transactions;
use App\Platform\Tenancy\CurrentSchool;

/**
 * Brings an archived fee head of the current school back (O17); Auditable writes `fees.head.restored`. Its accounts
 * need no new check: FeesAccountUsage counts archived heads too, so the ledger never archived them meanwhile. A live
 * head is left as it is.
 */
final readonly class RestoreFeeHead
{
    public function __construct(private CurrentSchool $current) {}

    public function handle(FeeHead $head, ?string $reason = null): FeeHead
    {
        $this->current->require();

        return Transactions::run(function () use ($head, $reason): FeeHead {
            $head->archived_at = null;
            $head->withAuditReason($reason)->save();

            return $head;
        });
    }
}
