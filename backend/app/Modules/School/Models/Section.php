<?php

declare(strict_types=1);

namespace App\Modules\School\Models;

use App\Modules\School\AcademicYearStatus;
use App\Modules\School\Database\Factories\SectionFactory;
use App\Modules\School\SectionStatus;
use App\Platform\Audit\Auditable;
use App\Platform\Database\Classified;
use App\Platform\Database\DataClass;
use App\Platform\Tenancy\BelongsToSchool;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A class's section in one academic year ("5A of 2026" and "5A of 2027" are two rows). Saved by SaveSection,
 * voided by VoidSection (owner decision O12; never deleted). The class facilitator is a staff member (People) held
 * by id only; the database keeps it within the school.
 *
 * @property string $id
 * @property string $school_id
 * @property string $academic_year_id
 * @property string $class_id
 * @property string $name
 * @property string|null $class_facilitator_staff_id
 * @property SectionStatus $status
 */
#[Fillable(['academic_year_id', 'class_id', 'name', 'class_facilitator_staff_id'])]
#[Classified(DataClass::Master)]
#[UseFactory(SectionFactory::class)]
class Section extends Model
{
    /** @use HasFactory<SectionFactory> */
    use Auditable, BelongsToSchool, HasFactory;

    protected $table = 'sections';

    /** The column's default, so a new model reads as the row will. */
    protected $attributes = ['status' => 'active'];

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

    /** "V · A", or with $withYear "2026 · V · A" (the class, and the year, loaded or read here). */
    public function label(bool $withYear = false): string
    {
        $parts = [$this->schoolClass->name ?? '', $this->name];

        return implode(' · ', $withYear ? [$this->academicYear->name ?? '', ...$parts] : $parts);
    }

    /**
     * The sections of $year a student may be placed in: not void, of a class that is not archived, in the classes'
     * order (the student import's choice of section).
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function placeableIn(Builder $query, AcademicYear $year): void
    {
        $query->where('academic_year_id', $year->id)
            ->where('status', SectionStatus::Active)
            ->whereHas('schoolClass', fn (Builder $class) => $class->whereNull('archived_at'))
            ->inClassOrder();
    }

    /**
     * Not void, and of the current academic year.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function currentActive(Builder $query): void
    {
        $query->where('status', SectionStatus::Active)
            ->whereHas('academicYear', fn (Builder $year): Builder => $year->where('status', AcademicYearStatus::Current));
    }

    /**
     * In the classes' order (position, then name, M9), then by the section's name.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function inClassOrder(Builder $query): void
    {
        $class = fn (string $column): Builder => SchoolClass::query()->select($column)->whereColumn('classes.id', 'sections.class_id');

        $query->orderBy($class('position'))->orderBy($class('name'))->orderBy('sections.name');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => SectionStatus::class,
        ];
    }
}
