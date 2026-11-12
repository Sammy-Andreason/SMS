<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Platform\Identity\IdentifierType;
use App\Platform\Identity\Models\User;
use App\Platform\Identity\Models\UserIdentifier;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<UserIdentifier>
 */
class UserIdentifierFactory extends Factory
{
    protected $model = UserIdentifier::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'type' => IdentifierType::Email,
            'value' => fake()->unique()->safeEmail(),
            'verified_at' => now(),
        ];
    }

    public function phone(): static
    {
        return $this->state(fn (): array => [
            'type' => IdentifierType::Phone,
            'value' => '+97517'.fake()->unique()->numerify('######'),
        ]);
    }
}
