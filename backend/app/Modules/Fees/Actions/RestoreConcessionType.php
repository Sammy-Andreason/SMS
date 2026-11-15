<?php

declare(strict_types=1);

namespace App\Modules\Fees\Actions;

use App\Modules\Fees\Models\FeeConcessionType;
use App\Platform\Database\Transactions;
use App\Platform\Tenancy\CurrentSchool;

/** Brings an archived concession type back (O17); Auditable writes `fees.concession_type.restored`. */
final readonly class RestoreConcessionType
{
    public function __construct(private CurrentSchool $current) {}

    public function handle(FeeConcessionType $type, ?string $reason = null): FeeConcessionType
    {
        $this->current->require();

        return Transactions::run(function () use ($type, $reason): FeeConcessionType {
            $type->archived_at = null;
            $type->withAuditReason($reason)->save();

            return $type;
        });
    }
}
