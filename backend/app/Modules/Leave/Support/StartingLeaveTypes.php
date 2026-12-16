<?php

declare(strict_types=1);

namespace App\Modules\Leave\Support;

use App\Modules\Leave\LeaveCounting;
use App\Modules\Leave\LeaveSystemKey;
use App\Modules\Leave\Models\LeavePolicyVersion;
use App\Modules\Leave\Models\LeaveType;
use App\Modules\Leave\Queries\LeavePolicies;
use App\Platform\Database\Transactions;
use App\Platform\Database\Violation;
use App\Platform\Tenancy\CurrentSchool;
use Illuminate\Database\QueryException;

/**
 * The five leave types a school starts with, each with one policy version at the current leave year (plan L1).
 * Seeded on first need, never when a school is created (T50): when a holder of leave.types.manage opens the Leave
 * types screen, by the Balances screen's Grant now before it opens a year, and by L2's daily job.
 */
final readonly class StartingLeaveTypes
{
    /** The indexes a second seeder's insert meets when another seeded first. */
    private const array SEEDED_INDEXES = ['leave_types_school_id_system_key_unique', 'leave_types_school_id_name_key_unique'];

    /**
     * Each starting type: key, paid, counting, days a year, carries forward, cap (T21: earned leave carries up to 90).
     *
     * @var list<array{LeaveSystemKey, bool, LeaveCounting, float, bool, float|null}>
     */
    private const array TYPES = [
        [LeaveSystemKey::Casual, true, LeaveCounting::SchoolDays, 10.0, false, null],
        [LeaveSystemKey::Medical, true, LeaveCounting::SchoolDays, 10.0, false, null],
        [LeaveSystemKey::Earned, true, LeaveCounting::SchoolDays, 12.0, true, 90.0],
        [LeaveSystemKey::Paternity, true, LeaveCounting::SchoolDays, 10.0, false, null],
        [LeaveSystemKey::Maternity, true, LeaveCounting::CalendarDays, 180.0, false, null],
    ];

    public function __construct(private CurrentSchool $current, private LeavePolicies $policies) {}

    /**
     * Seeds the current school's starting types when it has no leave type at all, archived ones included; true when
     * it did. Its callers can run at once: the inserts run in their own savepoint, and a unique violation on the
     * system key (or on the name, the first index the same row meets) means another caller seeded first. That
     * savepoint is rolled back and the answer is false, never an error.
     */
    public function seedIfNone(): bool
    {
        // Said first for the reader; with no school the query below refuses the same way, so the removal mutant is
        // ignored.
        $this->current->require(); // @pest-mutate-ignore: RemoveMethodCall

        if (LeaveType::query()->exists()) {
            return false;
        }

        $year = $this->policies->currentYear();

        try {
            Transactions::run(function () use ($year): void {
                foreach (self::TYPES as $index => [$key, $paid, $counting, $days, $carries, $cap]) {
                    $type = LeaveType::query()->create([
                        'name' => __('leave.type.starting.'.$key->value),
                        'system_key' => $key,
                        'is_paid' => $paid,
                        'counting' => $counting,
                        'position' => $index + 1,
                    ]);
                    LeavePolicyVersion::query()->create([
                        'leave_type_id' => $type->id,
                        'effective_year' => $year,
                        'yearly_days' => $days,
                        'carries_forward' => $carries,
                        'carry_forward_cap' => $cap,
                    ]);
                }
            });
        } catch (QueryException $e) {
            if (! Violation::is($e, ...self::SEEDED_INDEXES)) {
                throw $e;
            }

            return false;
        }

        return true;
    }
}
