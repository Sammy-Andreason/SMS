<?php

declare(strict_types=1);

namespace App\Modules\People\Import;

use App\Modules\People\Dzongkhag;
use App\Modules\People\GuardianRole;
use App\Platform\Http\FieldError;
use Closure;

/**
 * One data row of the student import, read the same way by the validator and by the commit: its cells by template
 * column, the student's fields as SaveStudent takes them, the guardians as SaveStudentGuardians' slots, and the
 * emergency contact as SaveEmergencyContacts takes one.
 */
final readonly class ImportRow
{
    /**
     * @param  array<string, string>  $fields  template column => cell text (a column missing from the file is blank)
     */
    public function __construct(public int $number, private array $fields) {}

    public function get(string $column): string
    {
        return $this->fields[$column] ?? '';
    }

    /**
     * SaveStudent's fields: the cells as given, except dates as Y-m-d (DD/MM/YYYY turned round; anything else is
     * left for FieldInput::date to refuse), the gender in lower case, and a dzongkhag
     * written as its name ("Samdrup Jongkhar") as its code.
     *
     * @return array<string, string>
     */
    public function student(): array
    {
        $student = [];
        foreach (ImportTemplate::STUDENT as $column) {
            $student[$column] = $this->get($column);
        }

        $student['date_of_birth'] = self::date($this->get('date_of_birth'));
        $student['application_date'] = self::date($this->get('application_date'));
        $student['gender'] = mb_strtolower($this->get('gender'));
        $student['present_dzongkhag'] = self::dzongkhag($this->get('present_dzongkhag'));
        $student['permanent_dzongkhag'] = self::dzongkhag($this->get('permanent_dzongkhag'));

        return $student;
    }

    /**
     * The guardian slots with any column filled in, in the template's order (Father, Mother, Guardian), each with
     * SaveStudentGuardians' fields.
     *
     * @return list<array{role: GuardianRole, fields: array<string, string>}>
     */
    public function guardians(): array
    {
        $guardians = [];

        foreach (GuardianRole::cases() as $role) {
            $fields = [];
            foreach (ImportTemplate::GUARDIAN_FIELDS as $field) {
                $fields[$field] = $this->get("{$role->value}_{$field}");
            }

            if (implode('', $fields) !== '') {
                $guardians[] = ['role' => $role, 'fields' => $fields];
            }
        }

        return $guardians;
    }

    /**
     * The emergency contact, if any of its columns is filled in.
     *
     * @return array{name: string, relationship: string, phone: string}|null
     */
    public function emergency(): ?array
    {
        $contact = [
            'name' => $this->get('emergency_name'),
            'relationship' => $this->get('emergency_relationship'),
            'phone' => $this->get('emergency_phone'),
        ];

        return implode('', $contact) === '' ? null : $contact;
    }

    /**
     * The column an Action's refused field stands for: a student field is its own column, a guardian slot's field
     * its slot's column (`guardians.mother.phone` is mother_phone), an emergency contact's field its column, and
     * the enrolment's the section.
     */
    public function columnFor(string $field): string
    {
        if (in_array($field, ImportTemplate::COLUMNS, true)) {
            return $field;
        }

        $parts = explode('.', $field);
        $column = match ($parts[0]) {
            'guardians' => ($parts[1] ?? 'father').'_'.($parts[2] ?? 'name'),
            'emergency_contacts' => 'emergency_'.($parts[2] ?? 'name'),
            default => 'section',
        };

        return in_array($column, ImportTemplate::COLUMNS, true) ? $column : 'section';
    }

    /**
     * A parser's value as text, or null when it refuses it (the validator reports the refusal; a lookup matches
     * nothing) or gives something other than text.
     *
     * @param  Closure(): mixed  $parse
     */
    public static function parsedOrNull(Closure $parse): ?string
    {
        try {
            $value = $parse();

            return is_string($value) ? $value : null;
        } catch (FieldError) {
            return null;
        }
    }

    /**
     * DD/MM/YYYY (or D/M/YYYY) as YYYY-MM-DD; anything else as it is. (An Excel date, or a number in a date cell,
     * is already Y-m-d: StudentSheetReader.)
     */
    private static function date(string $value): string
    {
        if (preg_match('#^(\d{1,2})/(\d{1,2})/(\d{4})$#', $value, $m) === 1) {
            return sprintf('%04d-%02d-%02d', (int) $m[3], (int) $m[2], (int) $m[1]);
        }

        return $value;
    }

    /** A dzongkhag's name or code as its code ("Samdrup Jongkhar" is samdrup_jongkhar); anything else as it is. */
    private static function dzongkhag(string $value): string
    {
        $code = mb_strtolower((string) preg_replace('/[\s\-]+/u', '_', $value));

        return Dzongkhag::tryFrom($code)->value ?? $value;
    }
}
