<?php

declare(strict_types=1);

namespace App\Modules\Payables\Actions;

use App\Modules\Payables\Models\Supplier;

/** Archives a supplier (never deletes it): no longer offered for new bills. SaveSupplier's `archived` flag. */
final readonly class ArchiveSupplier
{
    public function __construct(private SaveSupplier $save) {}

    public function handle(Supplier $supplier, ?string $reason = null): Supplier
    {
        return $this->save->handle($supplier, ['archived' => true], $reason);
    }
}
