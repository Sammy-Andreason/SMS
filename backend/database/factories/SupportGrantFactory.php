<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Platform\Identity\Models\User;
use App\Platform\Support\Models\SupportGrant;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Tests only: real grants are written by GrantSupport. An active four-hour grant in the current school.
 *
 * @extends Factory<SupportGrant>
 */
class SupportGrantFactory extends Factory
{
    protected $model = SupportGrant::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'granted_by_user_id' => User::factory(),
            'expires_at' => now()->addHours(4),
            'revoked_at' => null,
        ];
    }
}
