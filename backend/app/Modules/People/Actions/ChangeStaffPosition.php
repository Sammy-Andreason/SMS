<?php

declare(strict_types=1);

namespace App\Modules\People\Actions;

use App\Modules\People\Models\Staff;
use App\Modules\People\Models\StaffPosition;
use App\Platform\Authorization\AccessContext;
use App\Platform\Database\Transactions;
use App\Platform\Http\FieldError;
use App\Platform\Http\FieldInput;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\SchoolClock;
use Carbon\CarbonImmutable;

/**
 * Records a staff member's position from a date (P3, ruling T8). people.staff.manage, from a signed-in request only
 * (ruling T67: no console caller, so it fails closed). Keys of $input:
 *  - title: required, at most 100 characters (`people.staff.position.title_required`);
 *  - department: optional, at most 100 characters; blank means none;
 *  - effective_from: a Y-m-d date, at most 366 days after the school's today (`..._invalid`, `..._too_late`).
 * A row already dated that day for the staff member is updated (audited as a change); otherwise a new row is added.
 * Under the staff row FOR UPDATE (WithinOwnRoles::lock), so two changes on one date never race to insert.
 */
final readonly class ChangeStaffPosition
{
    /** The longest title or department. */
    public const int MAX = 100;

    /** How far ahead a change may be dated, in days from the school's today. */
    public const int MAX_DAYS_AHEAD = 366;

    public function __construct(private CurrentSchool $current, private SchoolClock $clock) {}

    /**
     * @param  array<string, mixed>  $input
     */
    public function handle(Staff $staff, array $input): StaffPosition
    {
        $this->current->require();
        AccessContext::require('people.staff.manage');

        $title = FieldInput::requiredText($input['title'] ?? null, new FieldError('title', 'people.staff.position.title_required'), self::MAX);
        $department = FieldInput::text($input['department'] ?? null, new FieldError('department', 'people.staff.position.department_invalid'), self::MAX);
        $from = self::effectiveFrom(
            $input['effective_from'] ?? null,
            $this->clock->today(),
            new FieldError('effective_from', 'people.staff.position.effective_from_invalid'),
            new FieldError('effective_from', 'people.staff.position.effective_from_too_late'),
        );

        return Transactions::run(function () use ($staff, $title, $department, $from): StaffPosition {
            WithinOwnRoles::lock($staff);

            $row = StaffPosition::query()->where('staff_id', $staff->id)->where('effective_from', $from)->first()
                ?? new StaffPosition(['staff_id' => $staff->id, 'effective_from' => $from]);
            $row->fill(['title' => $title, 'department' => $department])->save();

            return $row;
        });
    }

    /**
     * The date a change takes effect: required, a real date ($invalid), and not after $today plus MAX_DAYS_AHEAD days
     * ($tooLate). Shared with ChangeStaffBankAccount (ruling T68).
     */
    public static function effectiveFrom(mixed $value, CarbonImmutable $today, FieldError $invalid, FieldError $tooLate): string
    {
        $date = FieldInput::requiredDate($value, $invalid);

        return $date > $today->addDays(self::MAX_DAYS_AHEAD)->toDateString() ? throw $tooLate : $date;
    }
}
