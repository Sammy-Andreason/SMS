<?php

declare(strict_types=1);

namespace App\Modules\People\Import;

use App\Modules\People\Actions\SaveEmergencyContacts;
use App\Modules\People\Actions\SaveGuardian;
use App\Modules\People\Actions\SaveStudent;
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
 *  - at least one parent or guardian with a name and a phone or email; a name for every slot given;
 *  - a value the student's record, a guardian or the emergency contact would refuse;
 *  - a class and section that is not a section of the current year a student can be placed in;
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
     * @param  array<string, string>  $row  template column => cell text
     * @return list<string>
     */
    public function validate(array $row, int $rowNumber, ImportContext $ctx): array
    {
        $row = new ImportRow($rowNumber, $row);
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
        array_push($messages, ...self::uniqueness($student, $rowNumber, $ctx));

        if ($row->get('class') !== '' && $row->get('section') !== '' && $ctx->section($row->get('class'), $row->get('section')) === null) {
            $messages[] = (string) __('people.import.error.unknown_section');
        }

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
     * @param  array<string, string>  $student
     * @return list<string>
     */
    private static function uniqueness(array $student, int $rowNumber, ImportContext $ctx): array
    {
        $messages = [];
        $cid = SaveStudent::fieldParsers()['cid'];

        foreach (SaveStudent::uniqueFields() as $column => $messageKey) {
            $value = $column === 'cid' ? ImportRow::parsedOrNull(fn (): mixed => $cid($student['cid'])) : $student[$column];

            if ($value === null || $value === '' || mb_strlen($value) > FieldInput::MAX_TEXT) {
                continue;
            }

            $earlier = $ctx->earlierRow($column, $value, $rowNumber);
            if ($earlier !== null) {
                $messages[] = (string) __('people.import.error.duplicate_in_file', ['column' => $column, 'row' => $earlier]);
            } elseif ($ctx->taken($column, $value)) {
                $messages[] = self::invalid($column, $messageKey);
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

            $refused = [];
            foreach (self::GUARDIAN_PARSED as $field) {
                $refused[] = self::refusal(fn (): mixed => $parsers[$field]($fields[$field]), "{$slot}_{$field}");
            }
            $refused = array_values(array_filter($refused, fn (?string $message): bool => $message !== null));
            if ($refused !== []) {
                array_push($messages, ...$refused);

                continue;
            }

            [$phone, $email, $cid] = ImportContext::contacts($fields);
            $found = $ctx->guardian($phone, $email, $cid);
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
        foreach (['father', 'mother', 'guardian'] as $slot) {
            foreach (self::GUARDIAN_PARSED as $field) {
                $parsed[] = "{$slot}_{$field}";
            }
        }
        foreach (array_keys(SaveEmergencyContacts::fieldParsers()) as $field) {
            $parsed[] = "emergency_{$field}";
        }

        return array_values(array_diff(ImportTemplate::COLUMNS, $parsed));
    }

    /** The parser's refusal as the column's message, or null when it accepts the value. */
    private static function refusal(Closure $parse, string $column): ?string
    {
        try {
            $parse();

            return null;
        } catch (FieldError $e) {
            return self::invalid($column, $e->messageKey);
        }
    }

    /** An Action's message, for $column. */
    public static function invalid(string $column, string $messageKey): string
    {
        return (string) __('people.import.error.invalid', ['column' => $column, 'message' => __($messageKey)]);
    }

    private static function required(string $column): string
    {
        return (string) __('people.import.error.required', ['column' => $column]);
    }
}
