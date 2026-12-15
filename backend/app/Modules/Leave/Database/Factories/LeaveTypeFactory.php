<?php

declare(strict_types=1);

namespace App\Modules\Leave\Database\Factories;

use App\Modules\Leave\LeaveCounting;
use App\Modules\Leave\Models\LeaveType;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * A paid, school-day leave type with a name no starting type has.
 *
 * @extends Factory<LeaveType>
 */
class LeaveTypeFactory extends Factory
{
    protected $model = LeaveType::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => 'Leave '.Str::upper(Str::random(6)),
            'system_key' => null,
            'is_paid' => true,
            'counting' => LeaveCounting::SchoolDays,
            'position' => 99,
            'archived_at' => null,
        ];
    }
}
