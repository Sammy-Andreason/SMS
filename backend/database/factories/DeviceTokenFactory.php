<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Platform\Identity\Models\User;
use App\Platform\Notifications\DevicePlatform;
use App\Platform\Notifications\Models\DeviceToken;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Tests only: real push tokens are registered by the app (A8).
 *
 * @extends Factory<DeviceToken>
 */
class DeviceTokenFactory extends Factory
{
    protected $model = DeviceToken::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'device_id' => (string) Str::uuid(),
            'token' => 'fcm-'.Str::random(40),
            'platform' => DevicePlatform::Android,
            'app_version' => '1.0.0',
            'last_seen_at' => now(),
        ];
    }
}
