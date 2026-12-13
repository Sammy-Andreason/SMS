<?php

declare(strict_types=1);

namespace App\Platform\Notifications\Models;

use App\Platform\Identity\Models\User;
use App\Platform\Notifications\DevicePlatform;
use Database\Factories\DeviceTokenFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A device's push token (global: a device belongs to a user, not a school). One per user and device (S11), the device
 * being its Sanctum token's name, and one device row per FCM token (S120: registering a token moves it). Written by
 * PushTokens (the push token endpoint, A8); deleted when the device signs out (DevicesController, AuthController's
 * logout) or FCM answers UNREGISTERED (SendPushDelivery).
 *
 * @property string $id
 * @property string $user_id
 * @property string $device_id
 * @property string $token the FCM registration token
 * @property DevicePlatform|null $platform null only on a row written before A8
 * @property string|null $app_version
 * @property Carbon $last_seen_at
 */
#[Fillable(['user_id', 'device_id', 'token', 'platform', 'app_version', 'last_seen_at'])]
#[Hidden(['token'])]
#[UseFactory(DeviceTokenFactory::class)]
class DeviceToken extends Model
{
    /** @use HasFactory<DeviceTokenFactory> */
    use HasFactory, HasUuids;

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['platform' => DevicePlatform::class, 'last_seen_at' => 'datetime'];
    }
}
