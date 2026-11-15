<?php

declare(strict_types=1);

namespace App\Modules\Fees\Actions;

use App\Modules\Fees\Models\FeeConcessionType;
use App\Platform\Database\Transactions;
use App\Platform\Http\FieldError;
use App\Platform\Tenancy\CurrentSchool;

/**
 * Archives a concession type of the current school (never deletes it); Auditable writes
 * `fees.concession_type.archived`. It is no longer offered for new concessions; those already given keep it. A
 * system type is refused (`type`, `fees.concession_type.system`). One already archived keeps its first date.
 */
final readonly class ArchiveConcessionType
{
    public function __construct(private CurrentSchool $current) {}

    public function handle(FeeConcessionType $type, ?string $reason = null): FeeConcessionType
    {
        $this->current->require();

        if ($type->system_key !== null) {
            throw new FieldError('type', 'fees.concession_type.system');
        }

        return Transactions::run(function () use ($type, $reason): FeeConcessionType {
            $type->archived_at ??= now();
            $type->withAuditReason($reason)->save();

            return $type;
        });
    }
}
