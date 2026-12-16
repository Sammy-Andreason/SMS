<?php

declare(strict_types=1);

namespace App\Modules\Leave\Database\Factories;

use App\Modules\Leave\Models\StaffAttendanceDay;
use App\Modules\Leave\StaffDaySource;
use App\Modules\Leave\StaffDayStatus;
use App\Modules\People\Models\Staff;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * A new staff member marked absent by the office on Monday 1 March 2027. `checkedIn()` makes it a check-in instead.
 *
 * @extends Factory<StaffAttendanceDay>
 */
class StaffAttendanceDayFactory extends Factory
{
    protected $model = StaffAttendanceDay::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'staff_id' => Staff::factory(),
            'date' => '2027-03-01',
            'status' => StaffDayStatus::Absent,
            'source' => StaffDaySource::Office,
            'checked_in_at' => null,
            'marked_by_user_id' => null,
        ];
    }

    /** Present, checked in from the app at 08:30 Thimphu time on the row's day. */
    public function checkedIn(): static
    {
        return $this->state(fn (array $attributes): array => [
            'status' => StaffDayStatus::Present,
            'source' => StaffDaySource::CheckIn,
            'checked_in_at' => (is_string($attributes['date'] ?? null) ? $attributes['date'] : '2027-03-01').' 02:30:00',
        ]);
    }
}
