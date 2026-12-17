<?php

declare(strict_types=1);

namespace App\Modules\Leave\Models;

use App\Modules\Leave\Database\Factories\LeaveYearOpeningFactory;
use App\Platform\Database\Classified;
use App\Platform\Database\DataClass;
use App\Platform\Tenancy\BelongsToSchool;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * A leave year opened for one staff member and one leave type (plan L2, T19 to T21): the policy version it used, the
 * days granted and the days carried in. Once per staff member, type and year. Insert-only (a Fact), so not
 * Auditable: its ledger lines are its record. Written by OpenLeaveYear only.
 *
 * @property string $id
 * @property string $school_id
 * @property string $staff_id
 * @property string $leave_type_id
 * @property int $leave_year
 * @property string $policy_version_id
 * @property float $granted_days
 * @property float $carried_days the days carried in when it was opened; a late record against the year before counts
 *                               that close again (D27) in the ledger only, so the ledger, not this, is the carry (review M5)
 * @property CarbonImmutable $opened_at
 */
#[Fillable(['staff_id', 'leave_type_id', 'leave_year', 'policy_version_id', 'granted_days', 'carried_days', 'opened_at'])]
#[Classified(DataClass::Fact)]
#[UseFactory(LeaveYearOpeningFactory::class)]
class LeaveYearOpening extends Model
{
    /** @use HasFactory<LeaveYearOpeningFactory> */
    use BelongsToSchool, HasFactory;

    protected $table = 'leave_year_openings';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'leave_year' => 'integer',
            'granted_days' => 'float',
            'carried_days' => 'float',
            'opened_at' => 'immutable_datetime',
        ];
    }
}
