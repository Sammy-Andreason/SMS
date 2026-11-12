<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Platform\Identity\IdentifierType;
use App\Platform\Identity\Models\LoginCode;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<LoginCode>
 */
class LoginCodeFactory extends Factory
{
    protected $model = LoginCode::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'identifier_type' => IdentifierType::Email,
            'identifier_value' => fake()->unique()->safeEmail(),
            'code_hash' => hash('sha256', fake()->uuid()),
            'attempts' => 0,
            'expires_at' => now()->addMinutes(10),
        ];
    }
}
