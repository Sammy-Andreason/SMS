<?php

declare(strict_types=1);

namespace App\Modules\Fees\Actions;

use App\Modules\Fees\Models\FeeHead;

/**
 * Brings an archived fee head back (O17): SaveFeeHead's `archived` flag. Its accounts need no new check:
 * FeesAccountUsage counts archived heads too, so the ledger never archived them meanwhile.
 */
final readonly class RestoreFeeHead
{
    public function __construct(private SaveFeeHead $save) {}

    public function handle(FeeHead $head, ?string $reason = null): FeeHead
    {
        return $this->save->handle(['archived' => false], $head, reason: $reason);
    }
}
