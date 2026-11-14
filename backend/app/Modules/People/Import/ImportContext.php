<?php

declare(strict_types=1);

namespace App\Modules\People\Import;

use App\Modules\People\Actions\SaveGuardian;
use App\Modules\People\Actions\SaveStudent;
use App\Modules\People\Models\Guardian;
use App\Modules\People\Models\Student;
use App\Modules\People\Support\CidHasher;
use App\Modules\People\Support\GuardianMatch;
use App\Modules\School\AcademicYearStatus;
use App\Modules\School\Models\AcademicYear;
use App\Modules\School\Models\Section;
use App\Modules\School\SectionStatus;
use App\Platform\Tenancy\SchoolClock;
use Illuminate\Database\Eloquent\Builder;
use SensitiveParameter;

/**
 * What the validation of one import file needs to know, read once for the whole file and only from the current
 * school (every query is scoped, and RLS stands behind the scope): the current year and its sections that can be
 * chosen, which of the file's admission numbers, EMIS codes, application numbers and CIDs the school's students
 * already have, and the school's guardians the file's phones, emails and CIDs point at. It also remembers the file
 * as it is read, so a value given twice is caught, and siblings' parents on different rows resolve to one guardian.
 */
final class ImportContext
{
    /** @var array<string, array<string, int>> column => value (the CID's hash) => the first row that gave it */
    private array $firstRows = [];

    /**
     * Guardians by key: a school guardian's id, or "new:N" for one the file adds.
     *
     * @var array<string, array{phone: string|null, email: string|null, cid_hash: string|null, existing: bool}>
     */
    private array $guardians = [];

    /** @var array<string, array<string, string>> phone|email|cid_hash => value => guardian key */
    private array $byContact = ['phone' => [], 'email' => [], 'cid_hash' => []];

    /** @var array<string, true> the guardian keys some row uses */
    private array $used = [];

    /**
     * @param  array<string, Section>  $sections
     * @param  array<string, array<string, true>>  $taken  column => values the school's students have
     */
    private function __construct(
        public readonly ?AcademicYear $year,
        private readonly array $sections,
        private readonly array $taken,
    ) {}

    /**
     * Reads, from the current school, what the given rows will be checked against.
     *
     * @param  list<ImportRow>  $rows
     */
    public static function forRows(array $rows): self
    {
        $year = self::currentYear();
        $values = array_fill_keys(array_keys(SaveStudent::uniqueFields()), []);
        $contacts = ['phone' => [], 'email' => [], 'cid_hash' => []];

        foreach ($rows as $row) {
            foreach (array_keys($values) as $column) {
                $values[$column][] = $column === 'cid' ? self::cidHash($row->get('cid')) : $row->get($column);
            }

            foreach ($row->guardians() as $guardian) {
                [$phone, $email, $cidHash] = self::contacts($guardian['fields']);
                $contacts['phone'][] = $phone;
                $contacts['email'][] = $email;
                $contacts['cid_hash'][] = $cidHash;
            }
        }

        $taken = [];
        foreach ($values as $column => $given) {
            $taken[$column] = self::takenIn($column === 'cid' ? 'cid_hash' : $column, $given);
        }

        $context = new self($year, $year === null ? [] : self::sectionsOf($year), $taken);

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
                $context->remember($guardian->id, ['phone' => $guardian->phone, 'email' => $guardian->email, 'cid_hash' => $guardian->cid_hash], true);
            }
        }

        return $context;
    }

    /**
     * Why rows cannot go into $year (the current year) today, as the import's header-row message, or null when they
     * can: there is no current year, or the school's today is after its last day (the new year must be made current
     * first). A today before its first day is fine: the joining date is then its first day (AcademicYear::clamp).
     */
    public static function yearProblem(?AcademicYear $year, SchoolClock $clock): ?string
    {
        return match (true) {
            $year === null => (string) __('people.import.error.no_current_year'),
            $clock->today()->toDateString() > $year->ends_on->toDateString() => (string) __('people.import.error.year_ended'),
            default => null,
        };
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

    /**
     * For a unique column's value (SaveStudent::uniqueFields()) (the CID as stored): the earlier row of the file with it, else null and this row
     * is remembered.
     */
    public function earlierRow(string $column, #[SensitiveParameter] string $value, int $row): ?int
    {
        $key = $column === 'cid' ? CidHasher::hash($value) : $value;

        if (isset($this->firstRows[$column][$key])) {
            return $this->firstRows[$column][$key];
        }

        $this->firstRows[$column][$key] = $row;

        return null;
    }

    /** Whether a student of this school already has this unique column's value (the CID as stored). */
    public function taken(string $column, #[SensitiveParameter] string $value): bool
    {
        return isset($this->taken[$column][$column === 'cid' ? CidHasher::hash($value) : $value]);
    }

    /**
     * The guardian a slot's phone, email and CID (as stored, null when blank) stand for, as SaveGuardian will find
     * them: a school guardian, or one an earlier row adds, matched by phone, email or CID, or else a new one. The
     * key, or the field the mismatch is on: phone when the phone and email point at two guardians or the match
     * has another phone or email, cid when the CID points at another guardian than they do or the match has
     * another CID. Whatever the match lacks is filled in (SaveGuardian does the same), so a later row can match it.
     *
     * @return array{key: string|null, mismatch: 'phone'|'cid'|null}
     */
    public function guardian(?string $phone, ?string $email, #[SensitiveParameter] ?string $cid): array
    {
        $given = ['phone' => $phone, 'email' => $email, 'cid_hash' => $cid === null ? null : CidHasher::hash($cid)];

        // The guardians any of the given values already belong to, as GuardianMatch compares them.
        $candidates = [];
        foreach ($given as $column => $value) {
            $key = $value === null ? null : ($this->byContact[$column][$value] ?? null);
            if ($key !== null) {
                $candidates[$key] = $this->guardians[$key];
            }
        }

        $decision = GuardianMatch::decide($phone, $email, $given['cid_hash'], $candidates);
        if ($decision['mismatch'] !== null) {
            return ['key' => null, 'mismatch' => $decision['mismatch']];
        }

        $key = $decision['key'];
        if ($key === null) {
            $key = 'new:'.count($this->guardians);
            $this->remember($key, $given, false);
        } else {
            $match = $this->guardians[$key];
            $this->remember($key, [
                'phone' => $match['phone'] ?? $given['phone'],
                'email' => $match['email'] ?? $given['email'],
                'cid_hash' => $match['cid_hash'] ?? $given['cid_hash'],
            ], $match['existing']);
        }

        $this->used[$key] = true;

        return ['key' => $key, 'mismatch' => null];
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

    /**
     * A slot's phone, email and CID as stored, each null when blank or not valid (the validator reports those).
     *
     * @param  array<string, string>  $fields
     * @return array{string|null, string|null, string|null}
     */
    public static function contacts(array $fields): array
    {
        $parsers = SaveGuardian::fieldParsers();

        return [
            ImportRow::parsedOrNull(fn (): mixed => $parsers['phone']($fields['phone'] ?? '')),
            ImportRow::parsedOrNull(fn (): mixed => $parsers['email']($fields['email'] ?? '')),
            ImportRow::parsedOrNull(fn (): mixed => $parsers['cid']($fields['cid'] ?? '')),
        ];
    }

    /**
     * @param  array{phone: string|null, email: string|null, cid_hash: string|null}  $contacts
     */
    private function remember(string $key, array $contacts, bool $existing): void
    {
        $this->guardians[$key] = [...$contacts, 'existing' => $existing];

        foreach ($contacts as $column => $value) {
            if ($value !== null) {
                $this->byContact[$column][$value] = $key;
            }
        }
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

    private static function cidHash(#[SensitiveParameter] string $value): ?string
    {
        $cid = ImportRow::parsedOrNull(fn (): mixed => SaveStudent::fieldParsers()['cid']($value));

        return $cid === null ? null : CidHasher::hash($cid);
    }
}
