<?php

declare(strict_types=1);

namespace App\Modules\Fees\Database\Factories;

use App\Modules\Fees\Models\FeeReminder;
use App\Modules\Fees\ReminderOutcome;
use App\Modules\People\Database\Factories\StudentFactory;
use App\Platform\Money\Money;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * A new student's reminder with no phone to send to (so it names no guardian and no delivery): step 1 on 13 March
 * 2026 of Nu. 14,000 overdue since 10 March. (A sent one is SendFeeReminders' to write.)
 *
 * @extends Factory<FeeReminder>
 */
class FeeReminderFactory extends Factory
{
    protected $model = FeeReminder::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'student_id' => fn (): string => StudentFactory::new()->createOne()->id,
            'guardian_id' => null,
            'reminder_date' => '2026-03-13',
            'step' => 1,
            'overdue_amount' => Money::ngultrum(14_000),
            'oldest_due_on' => '2026-03-10',
            'outcome' => ReminderOutcome::SkippedNoPhone,
            'delivery_id' => null,
        ];
    }
}
