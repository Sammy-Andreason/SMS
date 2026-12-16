<?php

declare(strict_types=1);

namespace App\Modules\Leave\Http\Api\V1\Resources;

use App\Modules\Leave\Models\LeaveType;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A leave type a staff member may ask for: its name, whether it is paid, and how its days are counted (school days,
 * or every calendar day).
 *
 * @property LeaveType $resource
 */
final class LeaveTypeResource extends JsonResource
{
    /**
     * @return array{id: string, name: string, is_paid: bool, counting: 'school_days'|'calendar_days'}
     */
    public function toArray(Request $request): array
    {
        $type = $this->resource;

        return [
            'id' => $type->id,
            'name' => $type->name,
            'is_paid' => $type->is_paid,
            'counting' => $type->counting->value,
        ];
    }
}
