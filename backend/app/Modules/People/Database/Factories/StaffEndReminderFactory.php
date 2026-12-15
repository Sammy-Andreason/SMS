<?php

declare(strict_types=1);

namespace App\Modules\People\Database\Factories;

use App\Modules\People\Models\Staff;
use App\Modules\People\Models\StaffEndReminder;
use App\Modules\People\StaffEndKind;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * A contract end on 11 February 2027 reminded of on 12 January, for a new staff member made in the current school
 * unless given. RemindStaffEndDates is what writes a real one.
 *
 * @extends Factory<StaffEndReminder>
 */
class StaffEndReminderFactory extends Factory
{
    protected $model = StaffEndReminder::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'staff_id' => Staff::factory(),
            'kind' => StaffEndKind::Contract,
            'ends_on' => '2027-02-11',
            'sent_at' => '2027-01-11 20:00:00+00',
        ];
    }
}
