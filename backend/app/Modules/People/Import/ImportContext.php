<?php

declare(strict_types=1);

namespace App\Modules\People\Import;

use App\Modules\People\Models\Guardian;
use App\Modules\People\Models\Student;
use App\Modules\People\Support\CidHasher;
use App\Modules\School\AcademicYearStatus;
use App\Modules\School\Models\AcademicYear;
use App\Modules\School\Models\Section;
use App\Modules\School\SectionStatus;
use App\Platform\Http\FieldError;
use App\Platform\Http\FieldInput;
use Closure;
use Illuminate\Database\Eloquent\Builder;

/**
 * What the validation of one import file needs to know, read once for the whole file and only from the current
 * school (every query is scoped, and RLS stands behind the scope): the current year and its sections that can be
 * chosen, which of the file's admission numbers and CIDs the school already has, and the school's guardians the
 * file's phones and emails point at. It also remembers the file as it is read, so a number or CID given twice is
 * caught, and siblings' guardians on different rows resolve to one guardian.
 */
final class ImportContext
{
    /** @var array<string, int> admission number => the first row that gave it */
    private array $admissionRows = [];

    /** @var array<string, int> CID hash => the first row that gave it */
    private array $cidRows = [];

    /**
     * Guardians by key: a school guardian's id, or "new:N" for one the file adds.
     *
     * @var array<string, array{phone: string|null, email: string|null, existing: bool}>
     */
    private array $guardians = [];

    /** @var array<string, string> phone => guardian key */
    private array $byPhone = [];

    /** @var array<string, string> email => guardian key */
    private array $byEmail = [];

    /** @var array<string, true> the guardian keys some row uses */
    private array $used = [];

    /**
     * @param  array<string, Section>  $sections
     * @param  array<string, true>  $takenAdmissionNos
     * @param  array<string, true>  $takenCidHashes
     */
    private function __construct(
        public readonly ?AcademicYear $year,
        private readonly array $sections,
        private readonly array $takenAdmissionNos,
        private readonly array $takenCidHashes,
    ) {}

    /**
     * Reads, from the current school, what the given rows will be checked against.
     *
     * @param  list<ImportRow>  $rows
     */
    public static function forRows(array $rows): self
    {
        $year = self::currentYear();
        $admissionNos = $hashes = $phones = $emails = [];

        foreach ($rows as $row) {
            $admissionNos[] = $row->get('admission_no');
            $cid = self::cid($row->get('cid'));
            if ($cid !== null) {
                $hashes[] = CidHasher::hash($cid);
            }
            foreach ($row->guardians() as $guardian) {
                $phones[] = self::parsed(fn (FieldError $e) => FieldInput::phone($guardian['fields']['phone'], $e));
                $emails[] = self::parsed(fn (FieldError $e) => FieldInput::email($guardian['fields']['email'], $e));
            }
        }

        $phones = array_values(array_filter(array_unique($phones)));
        $emails = array_values(array_filter(array_unique($emails)));

        $context = new self(
            $year,
            $year === null ? [] : self::sectionsOf($year),
            self::taken('admission_no', $admissionNos),
            self::taken('cid_hash', $hashes),
        );

        if ($phones !== [] || $emails !== []) {
            $found = Guardian::query()
                ->where(fn (Builder $query) => $query->whereIn('phone', $phones)->orWhereIn('email', $emails))
                ->get(['id', 'phone', 'email']);

            foreach ($found as $guardian) {
                $context->remember($guardian->id, $guardian->phone, $guardian->email, true);
            }
        }

        return $context;
    }

    /**
     * Which of $values this school's students already have in $column.
     *
     * @param  list<string>  $values
     * @return array<string, true>
     */
    private static function taken(string $column, array $values): array
    {
        $taken = [];
        foreach (Student::query()->whereIn($column, array_values(array_unique(array_filter($values))))->pluck($column) as $value) {
            if (is_string($value)) {
                $taken[$value] = true;
            }
        }

        return $taken;
    }

    /** The school's current academic year, if it has one. */
    public static function currentYear(): ?AcademicYear
    {
        return AcademicYear::query()->where('status', AcademicYearStatus::Current)->first();
    }

    /**
     * The sections of $year a student may be placed in (not void, of a class that is not archived), by
     * "class|section" in lower case.
     *
     * @return array<string, Section>
     */
    public static function sectionsOf(AcademicYear $year): array
    {
        $sections = [];

        Section::query()
            ->where('academic_year_id', $year->id)
            ->where('status', SectionStatus::Active)
            ->whereHas('schoolClass', fn (Builder $class) => $class->whereNull('archived_at'))
            ->with('schoolClass')
            ->get()
            ->each(function (Section $section) use (&$sections): void {
                $sections[self::sectionKey($section->schoolClass->name ?? '', $section->name)] = $section;
            });

        return $sections;
    }

    public static function sectionKey(string $class, string $section): string
    {
        return mb_strtolower(trim($class)).'|'.mb_strtolower(trim($section));
    }

    public function section(string $class, string $section): ?Section
    {
        return $this->sections[self::sectionKey($class, $section)] ?? null;
    }

    /** The earlier row of the file with this admission number (null: none, and this row is remembered). */
    public function earlierRowWithAdmissionNo(string $admissionNo, int $row): ?int
    {
        return $this->earlierRow($this->admissionRows, $admissionNo, $row);
    }

    /** The earlier row of the file with this CID (null: none, and this row is remembered). */
    public function earlierRowWithCid(string $cid, int $row): ?int
    {
        return $this->earlierRow($this->cidRows, CidHasher::hash($cid), $row);
    }

    public function admissionNoTaken(string $admissionNo): bool
    {
        return isset($this->takenAdmissionNos[$admissionNo]);
    }

    public function cidTaken(string $cid): bool
    {
        return isset($this->takenCidHashes[CidHasher::hash($cid)]);
    }

    /**
     * The guardian a row's phone and email (normalised, null when blank) stand for, as SaveGuardian will find
     * them: a school guardian or one an earlier row adds, matched by phone or email, or else a new one. False
     * when they point at two different guardians, or the match has another phone or email. A contact the match
     * lacks is filled in (SaveGuardian does the same), so a later row can match on it.
     */
    public function guardian(?string $phone, ?string $email): string|false
    {
        $byPhone = $phone === null ? null : ($this->byPhone[$phone] ?? null);
        $byEmail = $email === null ? null : ($this->byEmail[$email] ?? null);

        if ($byPhone !== null && $byEmail !== null && $byPhone !== $byEmail) {
            return false;
        }

        $key = $byPhone ?? $byEmail;

        if ($key === null) {
            $key = 'new:'.count($this->guardians);
            $this->remember($key, $phone, $email, false);
        } else {
            $match = $this->guardians[$key];
            if (($phone !== null && $match['phone'] !== null && $match['phone'] !== $phone)
                || ($email !== null && $match['email'] !== null && $match['email'] !== $email)) {
                return false;
            }

            $this->remember($key, $match['phone'] ?? $phone, $match['email'] ?? $email, $match['existing']);
        }

        $this->used[$key] = true;

        return $key;
    }

    /**
     * How many of the guardians the rows use are new, and how many the school already has.
     *
     * @return array{guardians_new: int, guardians_reused: int}
     */
    public function guardianCounts(): array
    {
        $reused = count(array_filter(array_keys($this->used), fn (string $key): bool => $this->guardians[$key]['existing']));

        return ['guardians_new' => count($this->used) - $reused, 'guardians_reused' => $reused];
    }

    private function remember(string $key, ?string $phone, ?string $email, bool $existing): void
    {
        $this->guardians[$key] = ['phone' => $phone, 'email' => $email, 'existing' => $existing];

        if ($phone !== null) {
            $this->byPhone[$phone] = $key;
        }
        if ($email !== null) {
            $this->byEmail[$email] = $key;
        }
    }

    /**
     * @param  array<string, int>  $seen
     */
    private function earlierRow(array &$seen, string $value, int $row): ?int
    {
        if (isset($seen[$value])) {
            return $seen[$value];
        }

        $seen[$value] = $row;

        return null;
    }

    /** The CID as stored, or null when blank or not one. */
    private static function cid(string $value): ?string
    {
        return self::parsed(fn (FieldError $e): ?string => CidHasher::parse($value, $e));
    }

    /**
     * A parser's value, or null where it refuses (the validator reports that row; here it matches nothing).
     *
     * @param  Closure(FieldError): ?string  $parse
     */
    private static function parsed(Closure $parse): ?string
    {
        try {
            return $parse(new FieldError('value', 'people.import.error.unreadable'));
        } catch (FieldError) {
            return null;
        }
    }
}
