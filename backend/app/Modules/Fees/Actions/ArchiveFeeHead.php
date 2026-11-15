<?php

declare(strict_types=1);

namespace App\Modules\Fees\Actions;

use App\Modules\Fees\Models\FeeHead;
use App\Platform\Database\Transactions;
use App\Platform\Http\FieldError;
use App\Platform\Tenancy\CurrentSchool;

/**
 * Archives a fee head of the current school (never deletes it); Auditable writes `fees.head.archived`. An archived
 * head is not offered and not generated; its accounts stay in use for the ledger (FeesAccountUsage), so a restore
 * finds them as they were. A system head is refused (`head`, `fees.head.system`): the module charges through it. A
 * head already archived keeps its first date.
 */
final readonly class ArchiveFeeHead
{
    public function __construct(private CurrentSchool $current) {}

    public function handle(FeeHead $head, ?string $reason = null): FeeHead
    {
        $this->current->require();

        if ($head->system_key !== null) {
            throw new FieldError('head', 'fees.head.system');
        }

        return Transactions::run(function () use ($head, $reason): FeeHead {
            $head->archived_at ??= now();
            $head->withAuditReason($reason)->save();

            return $head;
        });
    }
}
