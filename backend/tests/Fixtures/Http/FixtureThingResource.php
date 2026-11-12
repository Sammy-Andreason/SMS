<?php

declare(strict_types=1);

namespace Tests\Fixtures\Http;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Tests\Fixtures\Models\FixtureParent;

/** @mixin FixtureParent */
final class FixtureThingResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return ['id' => $this->id, 'name' => $this->name];
    }
}
