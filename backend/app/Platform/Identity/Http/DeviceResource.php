<?php

declare(strict_types=1);

namespace App\Platform\Identity\Http;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * One of the user's signed-in devices: a Sanctum token, named by the device id (SignIn::verify). `current` is the
 * device the request came from.
 *
 * @property PersonalAccessToken $resource
 */
final class DeviceResource extends JsonResource
{
    /**
     * @return array{device_id: string, device_name: string|null, last_used_at: string|null, created_at: string|null, current: bool}
     */
    public function toArray(Request $request): array
    {
        $token = $this->resource;
        $current = $request->user()?->currentAccessToken();
        $name = $token->getAttribute('device_name');

        return [
            'device_id' => $token->name,
            'device_name' => is_string($name) ? $name : null,
            'last_used_at' => $token->last_used_at?->toIso8601ZuluString(),
            'created_at' => $token->created_at?->toIso8601ZuluString(),
            'current' => $current instanceof PersonalAccessToken && $current->is($token),
        ];
    }
}
