<?php

declare(strict_types=1);

namespace App\Modules\Overview\Http\Api\V1\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * What "remind" did (G1), not wrapped in `data`.
 *
 * @property array{sections: list<string>, takers: int} $resource
 */
final class RemindResultResource extends JsonResource
{
    /** @var string|null */
    public static $wrap = null;

    /** @return array{sections: list<string>, takers: int} */
    public function toArray(Request $request): array
    {
        return [
            /** The ids of the sections whose takers were reminded. */
            'sections' => $this->resource['sections'],
            /** How many takers were told. */
            'takers' => $this->resource['takers'],
        ];
    }
}
