<?php

declare(strict_types=1);

namespace App\Modules\Fees\Actions;

use App\Modules\Fees\Models\FeeHead;

/** Archives a fee head (never deletes it): SaveFeeHead's `archived` flag, which refuses a system head. */
final readonly class ArchiveFeeHead
{
    public function __construct(private SaveFeeHead $save) {}

    public function handle(FeeHead $head, ?string $reason = null): FeeHead
    {
        return $this->save->handle(['archived' => true], $head, reason: $reason);
    }
}
