<?php

declare(strict_types=1);

namespace App\Modules\People\Import;

use App\Modules\People\Dzongkhag;
use App\Modules\People\Gender;
use App\Modules\People\Support\CidHasher;
use App\Platform\Http\FieldError;
use App\Platform\Http\FieldInput;
use Closure;

/**
 * Checks one data row of the student import before anything is saved (Task 16), with the parsers the Actions
 * use (FieldInput, CidHasher; Phone through FieldInput) and against what ImportContext read from this school only:
 *
 *  - required fields (ImportTemplate::REQUIRED), and text over FieldInput's limit;
 *  - at least one parent or guardian with a name and a phone or email; a name for every slot given;
 *  - a date, gender, dzongkhag, CID or passport number the student's record would refuse;
 *  - an emergency contact without a name or phone, or with a bad phone;
 *  - a class and section that is not a section of the current year a student can be placed in;
 *  - a bad guardian phone, email or CID;
 *  - an admission number, EMIS code, application number or CID given twice in the file, or already a student's
 *    in this school;
 *  - a guardian whose phone, email and CID point at different guardians (of the school, or of earlier rows), or
 *    at one guardian with another of them (SaveGuardian's rule); the same person in two slots of the row.
 *
 * Messages are translated and name the column; none quotes a cell's value, so a CID never reaches errors.
 */
final class StudentRowValidator
{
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

        foreach (ImportTemplate::COLUMNS as $column) {
            if (mb_strlen($row->get($column)) > FieldInput::MAX_TEXT) {
                $messages[] = (string) __('people.import.error.too_long', ['column' => $column, 'max' => FieldInput::MAX_TEXT]);
            }
        }

        $student = $row->student();
        array_push($messages, ...self::studentFields($student));
        array_push($messages, ...self::uniqueness($student, $rowNumber, $ctx));

        if ($row->get('class') !== '' && $row->get('section') !== '' && $ctx->section($row->get('class'), $row->get('section')) === null) {
            $messages[] = (string) __('people.import.error.unknown_section');
        }

        array_push($messages, ...self::emergency($row));
        array_push($messages, ...self::guardians($row, $ctx));

        return $messages;
    }

    /**
     * @param  array<string, string>  $student
     * @return list<string>
     */
    private static function studentFields(array $student): array
    {
        $dzongkhag = fn (string $column): Closure => fn (): mixed => $student[$column] === '' ? null
            : FieldInput::enum($student[$column], Dzongkhag::class, new FieldError($column, 'people.student.dzongkhag_invalid'));

        $checks = [
            fn (): mixed => FieldInput::date($student['date_of_birth'], new FieldError('date_of_birth', 'people.student.date_of_birth_invalid')),
            fn (): mixed => FieldInput::date($student['application_date'], new FieldError('application_date', 'people.student.application_date_invalid')),
            fn (): mixed => $student['gender'] === '' ? null : FieldInput::enum($student['gender'], Gender::class, new FieldError('gender', 'people.student.gender_invalid')),
            fn (): mixed => CidHasher::parse($student['cid'], new FieldError('cid', 'people.student.cid_invalid')),
            fn (): mixed => FieldInput::text($student['passport_no'], new FieldError('passport_no', 'people.student.passport_no_invalid'), CidHasher::MAX),
            $dzongkhag('present_dzongkhag'),
            $dzongkhag('permanent_dzongkhag'),
        ];

        return self::refusals($checks);
    }

    /**
     * @param  array<string, string>  $student
     * @return list<string>
     */
    private static function uniqueness(array $student, int $rowNumber, ImportContext $ctx): array
    {
        $messages = [];
        $taken = [
            'admission_no' => 'people.student.admission_no_taken',
            'emis_code' => 'people.student.emis_code_taken',
            'application_no' => 'people.student.application_no_taken',
            'cid' => 'people.student.cid_taken',
        ];

        foreach ($taken as $column => $messageKey) {
            $value = $column === 'cid'
                ? self::value(fn (): ?string => CidHasher::parse($student['cid'], new FieldError('cid', 'people.student.cid_invalid')))
                : $student[$column];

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
    private static function emergency(ImportRow $row): array
    {
        $contact = $row->emergency();
        if ($contact === null) {
            return [];
        }

        $messages = [];
        foreach (['name', 'phone'] as $field) {
            if ($contact[$field] === '') {
                $messages[] = self::required("emergency_{$field}");
            }
        }

        $phone = self::refusal(fn (): mixed => FieldInput::phone($contact['phone'], new FieldError('phone', 'people.emergency_contact.phone_invalid')), 'emergency_phone');

        return $phone === null ? $messages : [...$messages, $phone];
    }

    /**
     * @return list<string>
     */
    private static function guardians(ImportRow $row, ImportContext $ctx): array
    {
        $messages = [];
        $keys = [];
        $reachable = false;

        foreach ($row->guardians() as $guardian) {
            $slot = $guardian['role']->value;
            $fields = $guardian['fields'];

            if ($fields['name'] === '') {
                $messages[] = self::required("{$slot}_name");
            }
            $reachable = $reachable || ($fields['name'] !== '' && ($fields['phone'] !== '' || $fields['email'] !== ''));

            $refused = self::refusals([
                fn (): mixed => FieldInput::phone($fields['phone'], new FieldError("{$slot}_phone", 'people.guardian.phone_invalid')),
                fn (): mixed => FieldInput::email($fields['email'], new FieldError("{$slot}_email", 'people.guardian.email_invalid')),
                fn (): mixed => CidHasher::parse($fields['cid'], new FieldError("{$slot}_cid", 'people.guardian.cid_invalid')),
            ]);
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
     * Each parser's refusal as its field's message.
     *
     * @param  list<Closure(): mixed>  $parsers
     * @return list<string>
     */
    private static function refusals(array $parsers): array
    {
        $messages = [];
        foreach ($parsers as $parse) {
            $message = self::refusal($parse);
            if ($message !== null) {
                $messages[] = $message;
            }
        }

        return $messages;
    }

    /** The parser's refusal as the column's message, or null when it accepts the value. */
    private static function refusal(Closure $parse, ?string $column = null): ?string
    {
        try {
            $parse();

            return null;
        } catch (FieldError $e) {
            return self::invalid($column ?? $e->field, $e->messageKey);
        }
    }

    /** The parser's value, or null when it refuses it (reported elsewhere). */
    private static function value(Closure $parse): ?string
    {
        try {
            $value = $parse();

            return is_string($value) ? $value : null;
        } catch (FieldError) {
            return null;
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
