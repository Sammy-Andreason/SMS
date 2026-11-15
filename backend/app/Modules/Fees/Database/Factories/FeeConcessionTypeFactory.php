<?php

declare(strict_types=1);

namespace App\Modules\Fees\Database\Factories;

use App\Modules\Fees\Models\FeeConcessionType;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * A concession type with a name no template type has.
 *
 * @extends Factory<FeeConcessionType>
 */
class FeeConcessionTypeFactory extends Factory
{
    protected $model = FeeConcessionType::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return ['name' => 'Concession '.Str::upper(Str::random(6)), 'system_key' => null, 'archived_at' => null];
    }
}
