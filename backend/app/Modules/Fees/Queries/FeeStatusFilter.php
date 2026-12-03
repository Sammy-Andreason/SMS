<?php

declare(strict_types=1);

namespace App\Modules\Fees\Queries;

use App\Modules\Fees\FeePlan;
use App\Modules\School\Models\AcademicYear;
use App\Modules\School\Models\SchoolClass;
use App\Modules\School\Models\Section;
use Illuminate\Support\Str;

/**
 * What the fee status screen (design 7.1) is filtered by: the academic year (always one), a class, a section, a
 * status (`nothing_owed`: nothing owed, a student with no charge too (review M8); `due`: owed, nothing overdue; `overdue`: something overdue) and a plan (FeePlan
 * value: the plan in force in today's month, or the year's last month for a year past). The level shown follows
 * from it (FeeStatus::level()): the school (its classes) without a class or section, a class (its sections) with a
 * class, a section (its students) with a section. Ids come from the browser: FeeStatus reads only what is of the year.
 */
final readonly class FeeStatusFilter
{
    public const array STATUSES = ['nothing_owed', 'due', 'overdue'];

    public function __construct(
        public string $yearId,
        public ?string $classId = null,
        public ?string $sectionId = null,
        public ?string $status = null,
        public ?string $plan = null,
        private ?AcademicYear $resolvedYear = null,
        private ?SchoolClass $resolvedClass = null,
        private ?Section $resolvedSection = null,
    ) {}

    /** The year, read once (from() already has it: simplify C12 #4). */
    public function year(): AcademicYear
    {
        return $this->resolvedYear ?? AcademicYear::query()->findOrFail($this->yearId);
    }

    public function schoolClass(): ?SchoolClass
    {
        return $this->classId === null ? null : ($this->resolvedClass ?? SchoolClass::query()->find($this->classId));
    }

    public function section(): ?Section
    {
        return $this->sectionId === null ? null : ($this->resolvedSection ?? Section::query()->with('schoolClass')->find($this->sectionId));
    }

    /** Whether it is the whole school with no status or plan chosen: what the reconciliation to the books is for. */
    public function isWholeSchool(): bool
    {
        return $this->classId === null && $this->sectionId === null && $this->status === null && $this->plan === null;
    }

    /**
     * The filter $params ask for, checked (they come from the browser, or a report run's params): the year one of
     * the school's (else the current year, else the latest: AcademicYear::resolve), the section one of that year's
     * (its class then the class), the class one of the school's, the status and plan known ones; anything else is
     * left out. Null when the school has no year.
     *
     * @param  array<array-key, mixed>  $params  year, class, section, status, plan
     */
    public static function from(array $params): ?self
    {
        $text = fn (string $key): ?string => is_string($params[$key] ?? null) && $params[$key] !== '' ? $params[$key] : null;
        $year = AcademicYear::resolve($text('year'));
        if ($year === null) {
            return null;
        }
        $uuid = fn (string $key): ?string => Str::isUuid((string) $text($key)) ? $text($key) : null;
        $section = $uuid('section') === null ? null : Section::query()->with('schoolClass')->whereKey($uuid('section'))->where('academic_year_id', $year->id)->first();
        $class = $section !== null ? $section->schoolClass : ($uuid('class') === null ? null : SchoolClass::query()->find($uuid('class')));
        $status = in_array($text('status'), self::STATUSES, true) ? $text('status') : null;
        $plan = FeePlan::tryFrom((string) $text('plan'))?->value;

        return new self($year->id, $class?->id, $section?->id, $status, $plan, $year, $class, $section);
    }

    /** @return array<string, string|null> the filter as report params (FeeStatusReport) */
    public function params(): array
    {
        return ['year' => $this->yearId, 'class' => $this->classId, 'section' => $this->sectionId, 'status' => $this->status, 'plan' => $this->plan];
    }
}
