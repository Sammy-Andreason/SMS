<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Platform\Identity\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<User>
 */
class UserFactory extends Factory
{
    protected $model = User::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'display_name' => fake()->name(),
        ];
    }

    /** The platform owner (is_platform_owner is never mass-assignable; the factory sets it directly). */
    public function platformOwner(): static
    {
        return $this->state(['is_platform_owner' => true]);
    }
}
