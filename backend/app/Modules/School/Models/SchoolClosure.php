<?php

declare(strict_types=1);

namespace App\Modules\School\Models;

use App\Modules\School\ClosedFor;
use App\Modules\School\ClosureKind;
use App\Modules\School\Database\Factories\SchoolClosureFactory;
use App\Platform\Audit\Auditable;
use App\Platform\Database\Classified;
use App\Platform\Database\DataClass;
use App\Platform\Tenancy\BelongsToSchool;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A holiday or a break: the school is closed from its first day to its last, both included. A calendar entry, not a
 * record anything references, so it is deleted (audited) rather than archived. Saved by SaveClosure, removed by
 * DeleteClosure; read by SchoolDayCalendar (every closure: none holds a school day) and by StaffWorkingCalendar (only
 * those for everyone: staff who work during student breaks come in on a students-only one).
 *
 * @property string $id
 * @property string $school_id
 * @property string $name
 * @property ClosureKind $kind
 * @property ClosedFor $closed_for who is off: everyone unless said
 * @property Carbon $first_day
 * @property Carbon $last_day
 */
#[Fillable(['name', 'kind', 'closed_for', 'first_day', 'last_day'])]
#[Classified(DataClass::Config)]
#[UseFactory(SchoolClosureFactory::class)]
class SchoolClosure extends Model
{
    /** @use HasFactory<SchoolClosureFactory> */
    use Auditable, BelongsToSchool, HasFactory;

    protected $table = 'school_closures';

    /** A closure is for everyone unless it says otherwise (the column's default too). */
    protected $attributes = ['closed_for' => ClosedFor::Everyone->value];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'kind' => ClosureKind::class,
            'closed_for' => ClosedFor::class,
            'first_day' => 'date',
            'last_day' => 'date',
        ];
    }
}
