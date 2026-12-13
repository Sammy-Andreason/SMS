<?php

declare(strict_types=1);

namespace App\Platform\Identity\Http;

use App\Platform\Identity\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * GET /api/v1/me: the user, and the schools MeController worked out. Not wrapped in `data`.
 *
 * @property User $resource
 */
final class MeResource extends JsonResource
{
    /** @var string|null */
    public static $wrap = null;

    /**
     * @param  list<array{id: string, name: string, slug: string, logo_url: string|null, roles: list<string>, role_names: list<string>, unread_count: int}>  $schools
     */
    public function __construct(User $user, private readonly array $schools)
    {
        parent::__construct($user);
    }

    /**
     * @return array{user: array{id: string, display_name: string}, schools: list<array{id: string, name: string, slug: string, logo_url: string|null, roles: list<string>, role_names: list<string>, unread_count: int}>}
     */
    public function toArray(Request $request): array
    {
        return [
            'user' => ['id' => $this->resource->id, 'display_name' => $this->resource->display_name],
            'schools' => $this->schools,
        ];
    }
}
