<?php

declare(strict_types=1);

namespace App\Modules\Payables\Actions;

use App\Modules\Payables\Models\Supplier;
use App\Modules\Payables\PayablesPermission;
use App\Platform\Authorization\AccessContext;

/**
 * Archives a supplier (never deletes it): no longer offered for new bills. SaveSupplier's `archived` flag.
 * Needs payables.supplier.manage, checked here first (final review M-4) as well as in SaveSupplier.
 */
final readonly class ArchiveSupplier
{
    public function __construct(private SaveSupplier $save) {}

    public function handle(Supplier $supplier, ?string $reason = null): Supplier
    {
        AccessContext::require(PayablesPermission::SUPPLIER);

        return $this->save->handle($supplier, ['archived' => true], $reason);
    }
}
