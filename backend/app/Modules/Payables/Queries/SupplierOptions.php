<?php

declare(strict_types=1);

namespace App\Modules\Payables\Queries;

use App\Modules\Payables\Models\Supplier;
use Illuminate\Support\Str;

/** The suppliers a picker offers (a bill's supplier, E2a): the live ones of the current school, by name; and every one, for a filter. */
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

    /**
     * Every supplier, archived too (a list filter: their bills stay), by name.
     *
     * @return array<string, string> id => name
     */
    public function all(): array
    {
        $options = [];
        foreach (Supplier::query()->orderBy('name')->get(['id', 'name']) as $supplier) {
            $options[$supplier->id] = $supplier->name;
        }

        return $options;
    }

    /** The usual expense account of the supplier $supplierId (a bill's first line takes it), or null for none. */
    public function defaultAccount(string $supplierId): ?string
    {
        if (! Str::isUuid($supplierId)) {
            return null;
        }
        $account = Supplier::query()->whereKey($supplierId)->value('default_expense_account_id');

        return is_string($account) ? $account : null;
    }
}
