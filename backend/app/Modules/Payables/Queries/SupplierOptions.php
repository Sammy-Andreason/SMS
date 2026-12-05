<?php

declare(strict_types=1);

namespace App\Modules\Payables\Queries;

use App\Modules\Payables\Models\Supplier;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

/** The suppliers a picker offers (a bill's supplier, E2a): the live ones of the current school, by name; and every one, for a filter. */
final readonly class SupplierOptions
{
    /**
     * @return array<string, string> id => name
     */
    public function live(): array
    {
        return self::options(Supplier::query()->live());
    }

    /**
     * Every supplier, archived too (a list filter: their bills stay), by name.
     *
     * @return array<string, string> id => name
     */
    public function all(): array
    {
        return self::options(Supplier::query());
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

    /**
     * @param  Builder<Supplier>  $query
     * @return array<string, string> id => name, by name
     */
    private static function options(Builder $query): array
    {
        $options = [];
        foreach ($query->orderBy('name')->get(['id', 'name']) as $supplier) {
            $options[$supplier->id] = $supplier->name;
        }

        return $options;
    }
}
