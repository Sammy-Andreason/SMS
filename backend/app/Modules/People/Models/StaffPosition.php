<?php

declare(strict_types=1);

namespace App\Modules\People\Models;

use App\Modules\People\Database\Factories\StaffPositionFactory;
use App\Platform\Audit\Auditable;
use App\Platform\Database\Classified;
use App\Platform\Database\DataClass;
use App\Platform\Tenancy\BelongsToSchool;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A staff member's position from a date (P3, ruling T8): in force from effective_from until the next row's date.
 * Written only by ChangeStaffPosition; Auditable writes `people.staff_position.created` and `.updated`.
 *
 * @property string $id
 * @property string $school_id
 * @property string $staff_id
 * @property string $title at most 100 characters
 * @property string|null $department at most 100 characters
 * @property CarbonImmutable $effective_from
 * @property-read Staff $staff
 */
#[Fillable(['staff_id', 'title', 'department', 'effective_from'])]
#[Classified(DataClass::Master)]
#[UseFactory(StaffPositionFactory::class)]
class StaffPosition extends Model
{
    /** @use HasFactory<StaffPositionFactory> */
    use Auditable, BelongsToSchool, HasFactory;

    protected $table = 'staff_positions';

    /**
     * @return BelongsTo<Staff, $this>
     */
    public function staff(): BelongsTo
    {
        return $this->belongsTo(Staff::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['effective_from' => 'immutable_date'];
    }
}
