<?php

declare(strict_types=1);

namespace App\Modules\People\Database\Factories;

use App\Modules\People\Models\Staff;
use App\Modules\People\Models\StaffBankAccount;
use App\Modules\People\StaffBank;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Creates the staff member in the current school unless given one.
 *
 * @extends Factory<StaffBankAccount>
 */
class StaffBankAccountFactory extends Factory
{
    protected $model = StaffBankAccount::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $number = fake()->numerify('1##########');

        return [
            'staff_id' => Staff::factory(),
            'bank' => StaffBank::BankOfBhutan,
            'account_no_encrypted' => $number,
            'account_last4' => substr($number, -4),
            'effective_from' => fake()->unique()->date(),
        ];
    }
}
