<?php

declare(strict_types=1);

namespace App\Modules\People\Actions;

use App\Modules\People\Models\Staff;
use App\Modules\People\Models\StaffBankAccount;
use App\Modules\People\StaffBank;
use App\Platform\Authorization\AccessContext;
use App\Platform\Database\Transactions;
use App\Platform\Http\FieldError;
use App\Platform\Http\FieldInput;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\SchoolClock;
use Illuminate\Auth\Access\AuthorizationException;
use SensitiveParameter;

/**
 * Records a staff member's salary account from a date (P3, rulings T8, T9, T10). people.staff.manage and
 * people.staff.private, from a signed-in request only (ruling T67). Keys of $input:
 *  - bank: a StaffBank value (`people.staff.bank.bank_invalid`);
 *  - account_no: 6 to 20 digits; spaces are dropped first, anything else is refused (ruling T69,
 *    `people.staff.bank.account_no_invalid`). Stored encrypted, its last four beside it; never logged;
 *  - effective_from: as a position's (ChangeStaffPosition::effectiveFrom, ruling T68).
 * Refused, as a change of their email or phone is, when the staff member holds a role beyond the actor's own
 * (WithinOwnRoles::assertMayChangeContact, T10: the account will steer salaries). A row already dated that day is
 * updated (audited only when something changed); otherwise a new row is added. Under the staff row FOR UPDATE.
 */
final readonly class ChangeStaffBankAccount
{
    public function __construct(private CurrentSchool $current, private SchoolClock $clock, private WithinOwnRoles $withinOwnRoles) {}

    /**
     * @param  array<string, mixed>  $input
     */
    public function handle(Staff $staff, #[SensitiveParameter] array $input): StaffBankAccount
    {
        $this->current->require();
        if (! AccessContext::require('people.staff.manage')->can('people.staff.private')) {
            throw new AuthorizationException;
        }

        $bank = FieldInput::enum($input['bank'] ?? null, StaffBank::class, new FieldError('bank', 'people.staff.bank.bank_invalid'));
        $number = self::accountNo($input['account_no'] ?? null);
        $from = ChangeStaffPosition::effectiveFrom(
            $input['effective_from'] ?? null,
            $this->clock->today(),
            new FieldError('effective_from', 'people.staff.bank.effective_from_invalid'),
            new FieldError('effective_from', 'people.staff.bank.effective_from_too_late'),
        );

        return Transactions::run(function () use ($staff, $bank, $number, $from): StaffBankAccount {
            WithinOwnRoles::lock($staff);
            $this->withinOwnRoles->assertMayChangeContact($staff, []);

            $row = StaffBankAccount::query()->where('staff_id', $staff->id)->where('effective_from', $from)->first()
                ?? new StaffBankAccount(['staff_id' => $staff->id, 'effective_from' => $from]);
            // The encrypted cast compares the decrypted values: the same number again is no change, and not audited.
            $row->fill(['bank' => $bank, 'account_no_encrypted' => $number, 'account_last4' => substr($number, -4)])->save();

            return $row;
        });
    }

    /** 6 to 20 ASCII digits once spaces are dropped (T69). */
    private static function accountNo(#[SensitiveParameter] mixed $value): string
    {
        $number = is_string($value) ? str_replace(' ', '', $value) : '';

        return preg_match('/^[0-9]{6,20}$/', $number) === 1 ? $number : throw new FieldError('account_no', 'people.staff.bank.account_no_invalid');
    }
}
