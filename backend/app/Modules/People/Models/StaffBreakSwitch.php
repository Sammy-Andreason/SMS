<?php

declare(strict_types=1);

namespace App\Modules\People\Models;

use App\Modules\People\Database\Factories\StaffBreakSwitchFactory;
use App\Platform\Database\Classified;
use App\Platform\Database\DataClass;
use App\Platform\Tenancy\BelongsToSchool;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * One setting of a staff member's "works during student breaks", in force from effective_from until their next row
 * (staff working calendar, review I1). The value in force on a day is the row with the latest effective_from on or
 * before it, the latest written (by id) when two share a day; before the first row the person follows the school
 * days. Insert-only (a Fact), so not Auditable: the change itself is audited on the staff record. Written only by
 * SaveStaff, with staff.works_during_breaks; read by Leave's WorkingDays.
 *
 * @property string $id
 * @property string $school_id
 * @property string $staff_id
 * @property bool $works_during_breaks
 * @property CarbonImmutable $effective_from
 */
#[Fillable(['staff_id', 'works_during_breaks', 'effective_from'])]
#[Classified(DataClass::Fact)]
#[UseFactory(StaffBreakSwitchFactory::class)]
class StaffBreakSwitch extends Model
{
    /** @use HasFactory<StaffBreakSwitchFactory> */
    use BelongsToSchool, HasFactory;

    protected $table = 'staff_break_switches';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['works_during_breaks' => 'boolean', 'effective_from' => 'immutable_date'];
    }
}
