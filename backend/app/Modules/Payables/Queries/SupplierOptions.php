<?php

declare(strict_types=1);

namespace App\Modules\Payables\Queries;

use App\Modules\Payables\Models\Supplier;

/** The suppliers a picker offers (a bill's supplier, E2a): the live ones of the current school, by name. */
final readonly class SupplierOptions
{
    /**
     * @return array<string, string> id => name
     */
    public function live(): array
    {
        $options = [];
        foreach (Supplier::query()->live()->orderBy('name')->get(['id', 'name']) as $supplier) {
            $options[$supplier->id] = $supplier->name;
        }

        return $options;
    }
}
