<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Platform\Http\Idempotency\IdempotencyKey;
use App\Platform\Identity\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Tests only: real keys are written by the Idempotent middleware. A stored 201 of the current school, live a day.
 *
 * @extends Factory<IdempotencyKey>
 */
class IdempotencyKeyFactory extends Factory
{
    protected $model = IdempotencyKey::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'key' => (string) Str::uuid7(),
            'request_hash' => hash('sha256', Str::random(16)),
            'response_status' => 201,
            'response_body' => '{}',
            'response_content_type' => 'application/json',
            'expires_at' => now()->addDay(),
        ];
    }
}
