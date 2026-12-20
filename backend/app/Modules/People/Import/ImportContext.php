<?php

declare(strict_types=1);

namespace App\Modules\People\Import;

use App\Modules\People\Actions\SaveStudent;
use App\Modules\People\GuardianRole;
use App\Modules\People\Models\Guardian;
use App\Modules\People\Models\Student;
use App\Modules\School\Models\AcademicYear;
use App\Modules\School\Models\Section;
use App\Platform\Tenancy\SchoolClock;
use Illuminate\Database\Eloquent\Builder;
use SensitiveParameter;

/**
 * What the validation of one import file needs to know, read once for the whole file and only from the current
 * school (every query is scoped, and RLS stands behind the scope): the current year and its placeable sections,
 * which of the file's unique student values (SaveStudent::uniqueFields, the CID by its blind index) the school's
 * students already have, and the guardians (GuardianLedger). It also remembers the file as it is read, so a value
 * given twice is caught.
 */
final class ImportContext
{
    /** The students column each unique field is compared on: the CID by its blind index. */
    private const array COMPARED_ON = ['cid' => 'cid_hash'];

    /** @var array<string, array<string, int>> field => value => the first row that gave it */
    private array $firstRows = [];

    /**
     * @param  array<string, Section>  $sections
     * @param  array<string, array<string, true>>  $taken  field => values the school's students have
     */
    private function __construct(
        public readonly ?AcademicYear $year,
        private readonly array $sections,
        private readonly array $taken,
        public readonly GuardianLedger $guardians,
        /** The school's today (Y-m-d): the last joining date a row may give. */
        public readonly string $today,
    ) {}

    /**
     * Reads, from the current school, what the given rows will be checked against.
     *
     * @param  list<ImportRow>  $rows
     */
    public static function forRows(array $rows): self
    {
        $year = AcademicYear::current();
        $values = [];
        $contacts = ['phone' => [], 'email' => [], 'cid_hash' => []];

        foreach ($rows as $row) {
            foreach ($row->uniqueValues() as $field => $value) {
                $values[$field][] = $value;
            }
            foreach ($row->guardians() as $guardian) {
                $parsed = $row->contacts($guardian['role']);
                foreach (array_keys($contacts) as $column) {
                    $contacts[$column][] = $parsed[$column];
                }
            }
        }

        $taken = [];
        foreach ($values as $field => $given) {
            $taken[$field] = self::takenIn(self::COMPARED_ON[$field] ?? $field, $given);
        }

        $ledger = new GuardianLedger;
        $contacts = array_map(fn (array $given): array => array_values(array_unique(array_filter($given))), $contacts);
        if (array_merge(...array_values($contacts)) !== []) {
            $found = Guardian::query()
                ->where(function (Builder $query) use ($contacts): void {
                    foreach ($contacts as $column => $given) {
                        $query->orWhereIn($column, $given);
                    }
                })
                ->get(['id', 'phone', 'email', 'cid_hash']);

            foreach ($found as $guardian) {
                $ledger->addExisting($guardian->id, ['phone' => $guardian->phone, 'email' => $guardian->email, 'cid_hash' => $guardian->cid_hash]);
            }
        }

        return new self($year, $year === null ? [] : self::sectionsOf($year), $taken, $ledger, app(SchoolClock::class)->today()->toDateString());
    }

    /**
     * Why rows cannot go into $year (the current year) today, as the import's header-row message, or null when they
     * can: there is no current year, or the school's today is after its last day (the new year must be made current
     * first). A today before its first day is fine: the joining date is then its first day (AcademicYear::clamp).
     * With $validatedFor (the commit), also when another year has been made current since validation.
     */
    public static function yearProblem(?AcademicYear $year, SchoolClock $clock, ?string $validatedFor = null): ?string
    {
        return match (true) {
            $year === null => (string) __('people.import.error.no_current_year'),
            $clock->today()->toDateString() > $year->ends_on->toDateString() => (string) __('people.import.error.year_ended'),
            $validatedFor !== null && $validatedFor !== $year->id => (string) __('people.import.error.year_changed'),
            default => null,
        };
    }

    /**
     * $year's placeable sections (Section::placeableIn), by "class|section" in lower case.
     *
     * @return array<string, Section>
     */
    public static function sectionsOf(AcademicYear $year): array
    {
        $sections = [];
        foreach (Section::query()->placeableIn($year)->with('schoolClass')->get() as $section) {
            $sections[self::sectionKey($section->schoolClass->name ?? '', $section->name)] = $section;
        }

        return $sections;
    }

    /**
     * The section a row names, from $sections (sectionsOf), or null.
     *
     * @param  array<string, Section>  $sections
     */
    public static function sectionFor(ImportRow $row, array $sections): ?Section
    {
        return $sections[self::sectionKey($row->get('class'), $row->get('section'))] ?? null;
    }

    public function section(ImportRow $row): ?Section
    {
        return self::sectionFor($row, $this->sections);
    }

    /**
     * For a unique field's value as compared (ImportRow::uniqueValues): the earlier row of the file with it, else
     * null and this row is remembered.
     */
    public function earlierRow(string $field, #[SensitiveParameter] string $value, int $row): ?int
    {
        if (isset($this->firstRows[$field][$value])) {
            return $this->firstRows[$field][$value];
        }

        $this->firstRows[$field][$value] = $row;

        return null;
    }

    /** Whether a student of this school already has this unique field's value (as compared). */
    public function taken(string $field, #[SensitiveParameter] string $value): bool
    {
        return isset($this->taken[$field][$value]);
    }

    /**
     * The guardian a row's slot stands for (GuardianLedger::resolve).
     *
     * @return array{key: string|null, mismatch: 'phone'|'cid'|null}
     */
    public function guardian(ImportRow $row, GuardianRole $role): array
    {
        $contacts = $row->contacts($role);

        return $this->guardians->resolve(['phone' => $contacts['phone'], 'email' => $contacts['email'], 'cid_hash' => $contacts['cid_hash']]);
    }

    private static function sectionKey(string $class, string $section): string
    {
        return mb_strtolower(trim($class)).'|'.mb_strtolower(trim($section));
    }

    /**
     * Which of $values this school's students already have in $column.
     *
     * @param  list<string|null>  $values
     * @return array<string, true>
     */
    private static function takenIn(string $column, array $values): array
    {
        $values = array_values(array_unique(array_filter($values, fn (?string $value): bool => $value !== null && $value !== '')));
        if ($values === []) {
            return [];
        }

        $taken = [];
        foreach (Student::query()->whereIn($column, $values)->pluck($column) as $value) {
            if (is_string($value)) {
                $taken[$value] = true;
            }
        }

        return $taken;
    }
}
