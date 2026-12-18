<?php

declare(strict_types=1);

namespace App\Modules\Leave\Database\Factories;

use App\Modules\Leave\LedgerKind;
use App\Modules\Leave\Models\LeaveLedgerLine;
use App\Modules\Leave\Models\LeaveType;
use App\Modules\People\Models\Staff;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * One day added by hand in leave year 2027, with its note, for a new staff member and leave type unless they are
 * given. For tests only: in the app every line is written by LeaveLedgerWriter.
 *
 * @extends Factory<LeaveLedgerLine>
 */
class LeaveLedgerLineFactory extends Factory
{
    protected $model = LeaveLedgerLine::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'staff_id' => Staff::factory(),
            'leave_type_id' => LeaveType::factory(),
            'leave_year' => 2027,
            'kind' => LedgerKind::Adjust,
            'days' => 1,
            'opening_id' => null,
            'leave_request_id' => null,
            'note' => 'Opening balance',
            'recorded_by_user_id' => null,
            'recorded_on' => '2027-01-01',
        ];
    }
}
