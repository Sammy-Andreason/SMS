<?php

declare(strict_types=1);

namespace App\Modules\Overview\Database\Factories;

use App\Modules\Overview\Models\RollCallReminder;
use App\Modules\People\Models\Staff;
use App\Modules\School\Models\Section;
use App\Platform\Identity\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * A reminder sent now for 6 May 2026, of a new section's new taker by a new user unless given them.
 *
 * @extends Factory<RollCallReminder>
 */
class RollCallReminderFactory extends Factory
{
    protected $model = RollCallReminder::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'reminder_date' => '2026-05-06',
            'section_id' => Section::factory(),
            'taker_staff_id' => Staff::factory(),
            'reminded_by_user_id' => User::factory(),
            'reminded_at' => now(),
        ];
    }
}
