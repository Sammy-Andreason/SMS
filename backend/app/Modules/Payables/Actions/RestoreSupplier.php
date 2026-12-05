<?php

declare(strict_types=1);

namespace App\Modules\Payables\Actions;

use App\Modules\Payables\Models\Supplier;

/** Brings an archived supplier back (O17): SaveSupplier's `archived` flag. */
final readonly class RestoreSupplier
{
    public function __construct(private SaveSupplier $save) {}

    public function handle(Supplier $supplier, ?string $reason = null): Supplier
    {
        return $this->save->handle($supplier, ['archived' => false], $reason);
    }
}
