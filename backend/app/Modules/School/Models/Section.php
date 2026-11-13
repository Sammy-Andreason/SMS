<?php

declare(strict_types=1);

namespace App\Modules\School\Models;

use App\Modules\School\Database\Factories\SectionFactory;
use App\Platform\Audit\Auditable;
use App\Platform\Database\Classified;
use App\Platform\Database\DataClass;
use App\Platform\Tenancy\BelongsToSchool;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A class's section in one academic year ("5A of 2026" and "5A of 2027" are two rows). Saved by SaveSection.
 * The class facilitator is a staff member (People) held by id only; the database keeps it within the school.
 *
 * @property string $id
 * @property string $school_id
 * @property string $academic_year_id
 * @property string $class_id
 * @property string $name
 * @property string|null $class_facilitator_staff_id
 */
#[Fillable(['academic_year_id', 'class_id', 'name', 'class_facilitator_staff_id'])]
#[Classified(DataClass::Master)]
#[UseFactory(SectionFactory::class)]
class Section extends Model
{
    /** @use HasFactory<SectionFactory> */
    use Auditable, BelongsToSchool, HasFactory;

    protected $table = 'sections';

    /**
     * @return BelongsTo<AcademicYear, $this>
     */
    public function academicYear(): BelongsTo
    {
        return $this->belongsTo(AcademicYear::class);
    }

    /**
     * @return BelongsTo<SchoolClass, $this>
     */
    public function schoolClass(): BelongsTo
    {
        return $this->belongsTo(SchoolClass::class, 'class_id');
    }
}
