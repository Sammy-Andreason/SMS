<?php

declare(strict_types=1);

namespace App\Modules\People\Import;

use App\Modules\People\Actions\SaveGuardian;
use App\Modules\People\Actions\SaveStudent;
use App\Modules\People\Dzongkhag;
use App\Modules\People\GuardianRole;
use App\Modules\People\Support\CidHasher;
use App\Platform\Http\FieldError;
use Closure;

/**
 * One data row of the student import, read the same way by the validator and by the commit: its cells by template
 * column, the student's fields as SaveStudent takes them, the guardians as SaveStudentGuardians' slots, and the
 * emergency contact as SaveEmergencyContacts takes one. What is parsed (contacts, CIDs and their blind index) is
 * parsed once per row.
 */
final class ImportRow
{
    /** @var array<string, array{phone: string|null, email: string|null, cid: string|null, cid_hash: string|null}> slot => its contacts, parsed */
    private array $contacts = [];

    /** @var array<string, string|null>|null */
    private ?array $unique = null;

    /**
     * @param  array<string, string>  $fields  template column => cell text (a column missing from the file is blank)
     */
    public function __construct(public readonly int $number, private readonly array $fields) {}

    public function get(string $column): string
    {
        return $this->fields[$column] ?? '';
    }

    /**
     * SaveStudent's fields: the cells as given, except dates as Y-m-d (DD/MM/YYYY turned round; anything else is
     * left for FieldInput::date to refuse), the gender in lower case, and a dzongkhag by its code.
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
        foreach (['present_dzongkhag', 'permanent_dzongkhag'] as $column) {
            $student[$column] = Dzongkhag::fromInput($this->get($column))->value ?? $this->get($column);
        }

        return $student;
    }

    /**
     * The joining date cell as Y-m-d (DD/MM/YYYY turned round, as the other dates); '' when blank, and anything else
     * as it is, for the validator to refuse.
     */
    public function joiningDate(): string
    {
        return self::date($this->get(ImportTemplate::JOINING_DATE));
    }

    /**
     * The values of SaveStudent's unique fields as compared: as stored, the CID by its blind index (null when blank
     * or not valid).
     *
     * @return array<string, string|null> field => value
     */
    public function uniqueValues(): array
    {
        if ($this->unique === null) {
            $this->unique = [];
            foreach (array_keys(SaveStudent::uniqueFields()) as $field) {
                $this->unique[$field] = $field === 'cid' ? self::cidHash(SaveStudent::fieldParsers()['cid'], $this->get('cid')) : $this->get($field);
            }
        }

        return $this->unique;
    }

    /**
     * The guardian slots with any column filled in, by slot, in the template's order (Father, Mother, Guardian),
     * each with SaveStudentGuardians' fields.
     *
     * @return array<string, array{role: GuardianRole, fields: array<string, string>}>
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
                $guardians[$role->value] = ['role' => $role, 'fields' => $fields];
            }
        }

        return $guardians;
    }

    /** The primary guardian's slot: the first, in the template's order, with a phone or email; else the first given. */
    public function primaryRole(): ?string
    {
        $guardians = $this->guardians();

        foreach ($guardians as $slot => $guardian) {
            if ($guardian['fields']['phone'] !== '' || $guardian['fields']['email'] !== '') {
                return $slot;
            }
        }

        return array_key_first($guardians);
    }

    /**
     * A slot's phone, email and CID as stored, and the CID's blind index, each null when blank or not valid (the
     * validator reports those).
     *
     * @return array{phone: string|null, email: string|null, cid: string|null, cid_hash: string|null}
     */
    public function contacts(GuardianRole $role): array
    {
        if (! isset($this->contacts[$role->value])) {
            $parsers = SaveGuardian::fieldParsers();
            $get = fn (string $field): string => $this->get("{$role->value}_{$field}");
            $cid = self::parsedOrNull(fn (): mixed => $parsers['cid']($get('cid')));

            $this->contacts[$role->value] = [
                'phone' => self::parsedOrNull(fn (): mixed => $parsers['phone']($get('phone'))),
                'email' => self::parsedOrNull(fn (): mixed => $parsers['email']($get('email'))),
                'cid' => $cid,
                'cid_hash' => $cid === null ? null : CidHasher::hash($cid),
            ];
        }

        return $this->contacts[$role->value];
    }

    /**
     * The emergency contact, if any of its columns is filled in.
     *
     * @return array{name: string, relationship: string, phone: string}|null
     */
    public function emergency(): ?array
    {
        $contact = [];
        foreach (ImportTemplate::EMERGENCY_FIELDS as $field) {
            $contact[$field] = $this->get("emergency_{$field}");
        }

        return implode('', $contact) === '' ? null : ['name' => $contact['name'], 'relationship' => $contact['relationship'], 'phone' => $contact['phone']];
    }

    /**
     * The column an Action's refused field stands for: a student field is its own column, a guardian slot's field
     * its slot's column (`guardians.mother.phone` is mother_phone), an emergency contact's field its column
     * (`emergency_contacts.0.phone`), and anything else (the enrolment's) the section.
     */
    public function columnFor(string $field): string
    {
        $parts = explode('.', $field);
        $column = match ($parts[0]) {
            'guardians' => ($parts[1] ?? '').'_'.($parts[2] ?? 'name'),
            'emergency_contacts' => 'emergency_'.($parts[2] ?? 'name'),
            // The enrolment's joining day is the row's joining date (blank: the day of the import).
            'joined_on' => ImportTemplate::JOINING_DATE,
            default => $field,
        };

        return in_array($column, ImportTemplate::columns(), true) ? $column : 'section';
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
     * A CID's blind index, after $parse (a CID field's parser), or null when blank or not valid.
     *
     * @param  Closure(mixed): mixed  $parse
     */
    private static function cidHash(Closure $parse, string $value): ?string
    {
        $cid = self::parsedOrNull(fn (): mixed => $parse($value));

        return $cid === null ? null : CidHasher::hash($cid);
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
}
