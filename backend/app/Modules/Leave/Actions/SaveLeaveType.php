<?php

declare(strict_types=1);

namespace App\Modules\Leave\Actions;

use App\Modules\Leave\LeaveCounting;
use App\Modules\Leave\LeavePermission;
use App\Modules\Leave\Models\LeavePolicyVersion;
use App\Modules\Leave\Models\LeaveType;
use App\Modules\Leave\Queries\LeavePolicies;
use App\Platform\Authorization\AccessContext;
use App\Platform\Database\Transactions;
use App\Platform\Database\Violation;
use App\Platform\Http\FieldError;
use App\Platform\Http\FieldInput;
use App\Platform\Tenancy\CurrentSchool;
use Illuminate\Database\QueryException;

/**
 * Creates or changes a leave type of the current school and its policy for one leave year (plan L1, T14). Keys of
 * $input: `name` (required, at most 60 characters, unique in the school whatever its case), `is_paid`, `counting`
 * (LeaveCounting), and the policy: `yearly_days` (0 to 366, a multiple of 0.5), `carries_forward`,
 * `carry_forward_cap` (blank: no cap; only with carry-forward) and `effective_year` (the current leave year or the
 * next). That year's own version is changed, or one is added, until that year is opened for the type
 * (`leave.policy.year_opened`, ruling T113), unless the policy in force then already says the same.
 * A policy left as it is changes nothing, so a rename is never refused. Audited. Needs leave.types.manage.
 *
 * The leave year start is held still first (LeavePolicies::holdStartMonth), as an opening holds it, so the year is
 * "this" or "next" under the start that is in force when it is saved. `start_month`, when given, is the start the
 * form was drawn on: once it changed, or changed since the year was checked here, the save is refused
 * (`leave.policy.year_start_changed`, T212), as the year number may no longer be the one meant.
 */
final readonly class SaveLeaveType
{
    public const int MAX_NAME = 60;

    /** The index that keeps a name once per school, whatever its case (T53). */
    private const string NAME_INDEX = 'leave_types_school_id_name_key_unique';

    /** The index that keeps one policy version a type and year (its name cut to Postgres's 63 characters). */
    private const string VERSION_INDEX = 'leave_policy_versions_school_id_leave_type_id_effective_year_un';

    public function __construct(private CurrentSchool $current, private LeavePolicies $policies) {}

    /**
     * @param  array<string, mixed>  $input
     */
    public function handle(?LeaveType $type, array $input): LeaveType
    {
        $this->current->require();
        AccessContext::require(LeavePermission::TYPES_MANAGE);

        $nameRequired = new FieldError('name', 'leave.type.name_required');
        $name = FieldInput::text($input['name'] ?? null, $nameRequired, self::MAX_NAME) ?? throw $nameRequired;
        $paid = FieldInput::bool($input['is_paid'] ?? null, new FieldError('is_paid', 'leave.type.paid_invalid'));
        $counting = FieldInput::enum($input['counting'] ?? null, LeaveCounting::class, new FieldError('counting', 'leave.type.counting_invalid'));
        $policy = $this->policy($input);
        $year = $this->year($input['effective_year'] ?? null);
        $checkedMonth = $this->policies->startMonth();
        $drawnMonth = $input['start_month'] ?? null;

        $sameName = LeaveType::query()->where('name_key', mb_strtolower($name));
        if ($type !== null && $type->exists) {
            $sameName->whereKeyNot($type->id);
        }
        if ($sameName->exists()) {
            throw new FieldError('name', 'leave.type.name_taken');
        }

        try {
            return Transactions::run(function () use ($type, $name, $paid, $counting, $policy, $year, $checkedMonth, $drawnMonth): LeaveType {
                // The leave year start first, as every opening takes it (Phase L re-review minor 1).
                $month = $this->policies->holdStartMonth();
                if ($month !== $checkedMonth || ($drawnMonth !== null && $drawnMonth !== $month)) {
                    throw new FieldError('effective_year', 'leave.policy.year_start_changed');
                }

                // Then the type's row: two saves of one type take turns over its versions.
                $saved = $type?->exists
                    ? LeaveType::query()->whereKey($type->id)->lockForUpdate()->firstOrFail()
                    : new LeaveType(['position' => self::lastPosition() + 1]);
                $saved->fill(['name' => $name, 'is_paid' => $paid, 'counting' => $counting])->save();

                $this->savePolicy($saved, $year, $policy);

                return $saved;
            });
        } catch (QueryException $e) {
            if (Violation::is($e, self::NAME_INDEX)) {
                throw new FieldError('name', 'leave.type.name_taken');
            }
            // A version put on the year by another writer between this save's read and its insert.
            if (Violation::is($e, self::VERSION_INDEX)) {
                throw new FieldError('effective_year', 'leave.policy.changed_meanwhile');
            }

            throw $e;
        }
    }

    /** The place of the school's last leave type in the list, 0 with none. */
    private static function lastPosition(): int
    {
        $last = LeaveType::query()->max('position');

        return is_int($last) ? $last : 0;
    }

    /**
     * @param  array{yearly_days: float, carries_forward: bool, carry_forward_cap: float|null}  $policy
     */
    private function savePolicy(LeaveType $type, int $year, array $policy): void
    {
        $version = LeavePolicyVersion::query()->where('leave_type_id', $type->id)->where('effective_year', $year)->lockForUpdate()->first();

        // The policy in force that year (its own version when it has one) already says this: nothing changes, so
        // nothing is refused (T103).
        $inForce = $this->policies->for($type, $year);
        if ($inForce !== null && self::says($inForce, $policy)) {
            return;
        }

        // Once the year was opened for this type (for anyone), its grants are made on the policy in force then, its
        // own or one carried from an earlier year (ruling T113): a change goes to next year.
        if ($this->policies->isOpened($type, $year) || $version?->used_at !== null) {
            throw new FieldError('effective_year', 'leave.policy.year_opened');
        }

        if ($version === null) {
            LeavePolicyVersion::query()->create(['leave_type_id' => $type->id, 'effective_year' => $year, ...$policy]);

            return;
        }

        $version->fill($policy)->save();
    }

    /**
     * @param  array{yearly_days: float, carries_forward: bool, carry_forward_cap: float|null}  $policy
     */
    private static function says(LeavePolicyVersion $version, array $policy): bool
    {
        return $version->yearly_days === $policy['yearly_days']
            && $version->carries_forward === $policy['carries_forward']
            && $version->carry_forward_cap === $policy['carry_forward_cap'];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{yearly_days: float, carries_forward: bool, carry_forward_cap: float|null}
     */
    private function policy(array $input): array
    {
        $days = self::days($input['yearly_days'] ?? null) ?? throw new FieldError('yearly_days', 'leave.policy.days_invalid');
        $carries = FieldInput::bool($input['carries_forward'] ?? null, new FieldError('carries_forward', 'leave.policy.carries_invalid'));

        $capInput = $input['carry_forward_cap'] ?? null;
        $cap = null;
        if ($capInput !== null && ! (is_string($capInput) && trim($capInput) === '')) {
            $cap = self::days($capInput) ?? throw new FieldError('carry_forward_cap', 'leave.policy.cap_invalid');
            if (! $carries) {
                throw new FieldError('carry_forward_cap', 'leave.policy.cap_without_carry');
            }
        }

        return ['yearly_days' => $days, 'carries_forward' => $carries, 'carry_forward_cap' => $cap];
    }

    /** The current leave year or the next, given as a number or its digits. */
    private function year(mixed $value): int
    {
        $year = match (true) {
            is_int($value) => $value,
            is_string($value) && preg_match('/^\d{4}$/', trim($value)) === 1 => (int) trim($value),
            default => null,
        };
        $current = $this->policies->currentYear();

        return $year === $current || $year === $current + 1 ? $year : throw new FieldError('effective_year', 'leave.policy.year_invalid');
    }

    /** A number of days from 0 to 366 that is a multiple of 0.5 (a number, or digits with one decimal), or null. */
    private static function days(mixed $value): ?float
    {
        $days = match (true) {
            is_int($value), is_float($value) => $value,
            // Cast what was checked: trim() takes off a leading NUL byte, which a numeric string may not hold.
            is_string($value) && preg_match('/^\d{1,3}(\.\d)?$/', trim($value)) === 1 => (float) trim($value),
            default => null,
        };

        // An int is returned as a float (the return type converts it).
        return $days !== null && $days >= 0 && $days <= 366 && fmod($days * 2, 1.0) === 0.0 ? $days : null;
    }
}
