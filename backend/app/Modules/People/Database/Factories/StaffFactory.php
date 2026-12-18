<?php

declare(strict_types=1);

namespace App\Modules\People\Database\Factories;

use App\Modules\People\Models\Staff;
use App\Modules\People\Models\StaffBreakSwitch;
use App\Platform\Tenancy\SchoolClock;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * A staff member as SaveStaff leaves one: with the first row of their "works during student breaks" history, the value
 * given (yes unless said) in force from the school's today, or from their joining date when that is still to come.
 *
 * @extends Factory<Staff>
 */
class StaffFactory extends Factory
{
    protected $model = Staff::class;

    public function configure(): static
    {
        return $this->afterCreating(function (Staff $staff): void {
            StaffBreakSwitch::query()->create([
                'staff_id' => $staff->id,
                'works_during_breaks' => $staff->works_during_breaks,
                'effective_from' => max($today = app(SchoolClock::class)->today()->toDateString(), $staff->joined_on?->toDateString() ?? $today),
            ]);
        });
    }

    /** A staff member with no history row, as every one was before the history began (its migration's tests). */
    public function withoutBreakSwitch(): static
    {
        return $this->newInstance(['afterCreating' => collect()]);
    }

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => fake()->name(),
            'email' => null,
            'phone' => null,
        ];
    }
}
