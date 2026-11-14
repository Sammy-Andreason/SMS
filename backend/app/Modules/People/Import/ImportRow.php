<?php

declare(strict_types=1);

namespace App\Modules\People\Import;

use App\Modules\People\GuardianRole;
use DateTimeImmutable;
use DateTimeZone;

/**
 * One data row of the student import, read the same way by the validator and by the commit: its cells by template
 * column, the student's fields as SaveStudent takes them, and its two guardians as SaveStudentGuardians' slots.
 */
final readonly class ImportRow
{
    /** The columns of guardian 1 and 2, by the field each fills. */
    private const array GUARDIAN_FIELDS = ['name', 'relation', 'email', 'phone'];

    /**
     * @param  array<string, string>  $fields  template column => cell text (a column missing from the file is blank)
     */
    public function __construct(public int $number, private array $fields) {}

    public function get(string $column): string
    {
        return $this->fields[$column] ?? '';
    }

    /**
     * SaveStudent's fields: the cells as given, except the date of birth as Y-m-d (DD/MM/YYYY is turned round, an
     * Excel serial converted; anything else is left for FieldInput::date to refuse) and the gender in lower case.
     *
     * @return array<string, string>
     */
    public function student(): array
    {
        return [
            'admission_no' => $this->get('admission_no'),
            'first_name' => $this->get('first_name'),
            'last_name' => $this->get('last_name'),
            'date_of_birth' => self::date($this->get('date_of_birth')),
            'gender' => mb_strtolower($this->get('gender')),
            'cid' => $this->get('cid'),
        ];
    }

    /**
     * The guardians whose columns are not all blank, in order: their number (1 or 2), slot (null when the relation
     * is blank or not Father, Mother or Guardian) and SaveGuardian's fields.
     *
     * @return list<array{number: int, role: GuardianRole|null, fields: array{name: string, email: string, phone: string}}>
     */
    public function guardians(): array
    {
        $guardians = [];

        foreach ([1, 2] as $number) {
            if (! $this->hasGuardian($number)) {
                continue;
            }

            $guardians[] = [
                'number' => $number,
                'role' => GuardianRole::tryFrom(mb_strtolower($this->get("guardian{$number}_relation"))),
                'fields' => [
                    'name' => $this->get("guardian{$number}_name"),
                    'email' => $this->get("guardian{$number}_email"),
                    'phone' => $this->get("guardian{$number}_phone"),
                ],
            ];
        }

        return $guardians;
    }

    public function hasGuardian(int $number): bool
    {
        foreach (self::GUARDIAN_FIELDS as $field) {
            if ($this->get("guardian{$number}_{$field}") !== '') {
                return true;
            }
        }

        return false;
    }

    /**
     * The column an Action's refused field stands for: a student field is its own column, a guardian slot's field
     * that guardian's column (`guardians.mother.phone` is guardian2_phone when guardian 2 is the mother), and the
     * enrolment's the section.
     */
    public function columnFor(string $field): string
    {
        if (in_array($field, ImportTemplate::COLUMNS, true)) {
            return $field;
        }

        $parts = explode('.', $field);
        if ($parts[0] === 'guardians') {
            foreach ($this->guardians() as $guardian) {
                if ($guardian['role']?->value === ($parts[1] ?? null)) {
                    $column = 'guardian'.$guardian['number'].'_'.($parts[2] ?? 'name');

                    return in_array($column, ImportTemplate::COLUMNS, true) ? $column : 'guardian'.$guardian['number'].'_name';
                }
            }

            return 'guardian1_relation';
        }

        return 'section';
    }

    /**
     * DD/MM/YYYY (or D/M/YYYY) as YYYY-MM-DD, and an Excel date serial (a date in a cell with no date format reads
     * as the number of days since 30 December 1899, Excel's 1900 date system) too; anything else as it is.
     */
    private static function date(string $value): string
    {
        if (preg_match('#^(\d{1,2})/(\d{1,2})/(\d{4})$#', $value, $m) === 1) {
            return sprintf('%04d-%02d-%02d', (int) $m[3], (int) $m[2], (int) $m[1]);
        }

        if (preg_match('/^\d{1,5}$/', $value) === 1 && (int) $value > 0) {
            return (new DateTimeImmutable('1899-12-30', new DateTimeZone('UTC')))->modify('+'.(int) $value.' days')->format('Y-m-d');
        }

        return $value;
    }
}
