<?php

declare(strict_types=1);

namespace App\Modules\People\Import;

use App\Modules\People\Actions\SaveEmergencyContacts;
use App\Modules\People\Actions\SaveGuardian;
use App\Modules\People\Actions\SaveStudent;
use App\Modules\People\GuardianRole;
use App\Platform\Http\FieldError;
use App\Platform\Http\FieldInput;
use Closure;

/**
 * Checks one data row of the student import before anything is saved (Task 16), with the Actions' own field
 * parsers (SaveStudent, SaveGuardian and SaveEmergencyContacts::fieldParsers, and SaveStudent::uniqueFields), so a
 * cell the commit would refuse is refused here with the same message, and against what ImportContext read from
 * this school only:
 *
 *  - required fields (ImportTemplate::REQUIRED), and text over FieldInput's limit in a column no parser checks;
 *  - at least one parent or guardian with a name and a phone or email; a name and an email for every slot given;
 *  - a value the student's record, a guardian or the emergency contact would refuse;
 *  - a class and section that is not a section of the current year a student can be placed in;
 *  - a joining date that is not a date, is after the school's today, or is outside the current year;
 *  - a unique student value (admission number, EMIS code, application number, CID) given twice in the file, or
 *    already a student's in this school;
 *  - a guardian whose phone, email and CID point at different guardians (of the school, or of earlier rows), or
 *    at one guardian with another of them (GuardianMatch, SaveGuardian's rule); the same person in two slots.
 *
 * Messages are translated and name the column; none quotes a cell's value, so a CID never reaches errors.
 */
final class StudentRowValidator
{
    /** The guardian fields SaveGuardian parses; the name and relationship are checked here (required, length). */
    private const array GUARDIAN_PARSED = ['phone', 'email', 'cid', 'occupation'];

    /**
     * @return list<string>
     */
    public function validate(ImportRow $row, ImportContext $ctx): array
    {
        $messages = [];

        foreach (ImportTemplate::REQUIRED as $column) {
            if ($row->get($column) === '') {
                $messages[] = self::required($column);
            }
        }

        foreach (self::unparsedColumns() as $column) {
            if (mb_strlen($row->get($column)) > FieldInput::MAX_TEXT) {
                $messages[] = (string) __('people.import.error.too_long', ['column' => $column, 'max' => FieldInput::MAX_TEXT]);
            }
        }

        $student = $row->student();
        foreach (SaveStudent::fieldParsers() as $field => $parse) {
            if (array_key_exists($field, $student)) {
                $messages[] = self::refusal(fn (): mixed => $parse($student[$field]), $field);
            }
        }
        array_push($messages, ...self::uniqueness($row, $ctx));

        if ($row->get('class') !== '' && $row->get('section') !== '' && $ctx->section($row) === null) {
            $messages[] = (string) __('people.import.error.unknown_section');
        }

        $messages[] = self::joiningDate($row, $ctx);

        $emergency = $row->emergency();
        if ($emergency !== null) {
            foreach (SaveEmergencyContacts::fieldParsers() as $field => $parse) {
                $messages[] = self::refusal(fn (): mixed => $parse($emergency[$field]), "emergency_{$field}");
            }
        }

        array_push($messages, ...self::guardians($row, $ctx));

        return array_values(array_filter($messages, fn (?string $message): bool => $message !== null));
    }

    /**
     * The joining date, when given (full test walk 1 M5): a date, not after the school's today, within the current year
     * (EnrolStudent's own rule, said here so the commit never meets it). Blank is the day of the import.
     */
    private static function joiningDate(ImportRow $row, ImportContext $ctx): ?string
    {
        $day = $row->joiningDate();

        return match (true) {
            $day === '' => null,
            ! FieldInput::isDate($day) => self::invalid(ImportTemplate::JOINING_DATE, 'people.import.joining_date_invalid'),
            $day > $ctx->today => self::invalid(ImportTemplate::JOINING_DATE, 'people.import.joining_date_future'),
            $ctx->year !== null && ! $ctx->year->contains($day) => self::invalid(ImportTemplate::JOINING_DATE, 'people.enrolment.date_outside_year'),
            default => null,
        };
    }

    /**
     * @return list<string>
     */
    private static function uniqueness(ImportRow $row, ImportContext $ctx): array
    {
        $messages = [];
        $values = $row->uniqueValues();

        foreach (SaveStudent::uniqueFields() as $field => $messageKey) {
            $value = $values[$field] ?? null;

            if ($value === null || $value === '' || mb_strlen($value) > FieldInput::MAX_TEXT) {
                continue;
            }

            $earlier = $ctx->earlierRow($field, $value, $row->number);
            if ($earlier !== null) {
                $messages[] = (string) __('people.import.error.duplicate_in_file', ['column' => $field, 'row' => $earlier]);
            } elseif ($ctx->taken($field, $value)) {
                $messages[] = self::invalid($field, $messageKey);
            }
        }

        return $messages;
    }

    /**
     * @return list<string>
     */
    private static function guardians(ImportRow $row, ImportContext $ctx): array
    {
        $messages = [];
        $keys = [];
        $reachable = false;
        $parsers = SaveGuardian::fieldParsers();

        foreach ($row->guardians() as $guardian) {
            $slot = $guardian['role']->value;
            $fields = $guardian['fields'];

            if ($fields['name'] === '') {
                $messages[] = self::required("{$slot}_name");
            }
            $reachable = $reachable || ($fields['name'] !== '' && ($fields['phone'] !== '' || $fields['email'] !== ''));

            // Every parent has an email (SaveGuardian's rule): a slot given without one is refused on its column.
            $refused = $fields['email'] === '' ? [self::invalid("{$slot}_email", 'people.guardian.email_required')] : [];
            foreach (self::GUARDIAN_PARSED as $field) {
                $refused[] = self::refusal(fn (): mixed => $parsers[$field]($fields[$field]), "{$slot}_{$field}");
            }
            $refused = array_values(array_filter($refused, fn (?string $message): bool => $message !== null));
            if ($refused !== []) {
                array_push($messages, ...$refused);

                continue;
            }

            ['phone' => $phone, 'email' => $email, 'cid' => $cid] = $row->contacts($guardian['role']);
            $found = $ctx->guardian($row, $guardian['role']);
            $contactColumn = $phone !== null || $email === null ? "{$slot}_phone" : "{$slot}_email";

            if ($found['mismatch'] === 'phone') {
                $messages[] = self::invalid($contactColumn, 'people.guardian.contact_mismatch');
            } elseif ($found['mismatch'] === 'cid') {
                $messages[] = self::invalid("{$slot}_cid", 'people.guardian.cid_mismatch');
            } elseif (($phone !== null || $email !== null || $cid !== null) && in_array($found['key'], $keys, true)) {
                $messages[] = self::invalid($phone !== null || $email !== null ? $contactColumn : "{$slot}_cid", 'people.guardian.same_as_other_slot');
            } else {
                $keys[] = $found['key'];
            }
        }

        if (! $reachable) {
            $messages[] = (string) __('people.import.error.guardian_required');
        }

        return $messages;
    }

    /**
     * The template columns no Action parser checks (identifiers, names, class and section, relationships): only
     * their length is checked here.
     *
     * @return list<string>
     */
    private static function unparsedColumns(): array
    {
        $parsed = array_keys(SaveStudent::fieldParsers());
        foreach (GuardianRole::cases() as $role) {
            foreach (self::GUARDIAN_PARSED as $field) {
                $parsed[] = "{$role->value}_{$field}";
            }
        }
        foreach (array_keys(SaveEmergencyContacts::fieldParsers()) as $field) {
            $parsed[] = "emergency_{$field}";
        }

        return array_values(array_diff(ImportTemplate::columns(), $parsed));
    }

    /** The parser's refusal as the column's message, or null when it accepts the value. */
    private static function refusal(Closure $parse, string $column): ?string
    {
        try {
            $parse();

            return null;
        } catch (FieldError $e) {
            return self::refused($column, $e);
        }
    }

    /** A rule's message ($messageKey, with no placeholders), for $column. */
    public static function invalid(string $column, string $messageKey): string
    {
        return self::forColumn($column, (string) __($messageKey));
    }

    /** An Action's refusal, for $column: its message with its placeholders filled (FieldError::message()). */
    public static function refused(string $column, FieldError $error): string
    {
        return self::forColumn($column, $error->message());
    }

    private static function forColumn(string $column, string $message): string
    {
        return (string) __('people.import.error.invalid', ['column' => $column, 'message' => $message]);
    }

    private static function required(string $column): string
    {
        return (string) __('people.import.error.required', ['column' => $column]);
    }
}
