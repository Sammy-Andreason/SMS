<?php

declare(strict_types=1);

namespace App\Modules\Payables\Database\Factories;

use App\Modules\Payables\Models\Supplier;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * A supplier with a name of its own and no details.
 *
 * @extends Factory<Supplier>
 */
class SupplierFactory extends Factory
{
    protected $model = Supplier::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return ['name' => 'Supplier '.Str::upper(Str::random(6)), 'payment_terms_days' => 0, 'archived_at' => null];
    }
}
