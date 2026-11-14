<?php

declare(strict_types=1);

namespace App\Modules\People\Import;

use App\Modules\People\Gender;
use App\Modules\People\Support\CidHasher;
use App\Platform\Http\FieldError;
use App\Platform\Http\FieldInput;

/**
 * Checks one data row of the student import before anything is saved (Task 16), with the parsers the Actions
 * use (FieldInput, CidHasher; Phone through FieldInput) and against what ImportContext read from this school only:
 *
 *  - required fields (ImportTemplate::REQUIRED; a second guardian's name and relation once any of its columns is
 *    given), and text over FieldInput's limit;
 *  - a date of birth, gender or CID the student's record would refuse;
 *  - a class and section that is not a section of the current year a student can be placed in;
 *  - a bad guardian phone or email; a relation that is not Father, Mother or Guardian (any case), or both guardians
 *    in one slot;
 *  - an admission number or CID given twice in the file, or already the school's;
 *  - a guardian phone and email that point at two different guardians (of the school, or of earlier rows), or at
 *    one guardian with another phone or email; the same person in both slots of the row.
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

        if ($row->hasGuardian(2)) {
            foreach (['guardian2_name', 'guardian2_relation'] as $column) {
                if ($row->get($column) === '') {
                    $messages[] = self::required($column);
                }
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
            $messages[] = (string) __('people.import.error.unknown_section', ['class' => $row->get('class'), 'section' => $row->get('section')]);
        }

        array_push($messages, ...self::guardians($row, $ctx));

        return $messages;
    }

    /**
     * @param  array<string, string>  $student
     * @return list<string>
     */
    private static function studentFields(array $student): array
    {
        $checks = [
            'date_of_birth' => fn (): mixed => FieldInput::date($student['date_of_birth'], new FieldError('date_of_birth', 'people.student.date_of_birth_invalid')),
            'gender' => fn (): mixed => $student['gender'] === '' ? null : FieldInput::enum($student['gender'], Gender::class, new FieldError('gender', 'people.student.gender_invalid')),
            'cid' => fn (): mixed => CidHasher::parse($student['cid'], new FieldError('cid', 'people.student.cid_invalid')),
        ];

        $messages = [];
        foreach ($checks as $check) {
            $message = self::refusal($check);
            if ($message !== null) {
                $messages[] = $message;
            }
        }

        return $messages;
    }

    /**
     * @param  array<string, string>  $student
     * @return list<string>
     */
    private static function uniqueness(array $student, int $rowNumber, ImportContext $ctx): array
    {
        $messages = [];

        $admissionNo = $student['admission_no'];
        if ($admissionNo !== '' && mb_strlen($admissionNo) <= FieldInput::MAX_TEXT) {
            $earlier = $ctx->earlierRowWithAdmissionNo($admissionNo, $rowNumber);
            if ($earlier !== null) {
                $messages[] = self::duplicate('admission_no', $earlier);
            } elseif ($ctx->admissionNoTaken($admissionNo)) {
                $messages[] = self::invalid('admission_no', 'people.student.admission_no_taken');
            }
        }

        $cid = self::value(fn (): ?string => CidHasher::parse($student['cid'], new FieldError('cid', 'people.student.cid_invalid')));
        if ($cid !== null) {
            $earlier = $ctx->earlierRowWithCid($cid, $rowNumber);
            if ($earlier !== null) {
                $messages[] = self::duplicate('cid', $earlier);
            } elseif ($ctx->cidTaken($cid)) {
                $messages[] = self::invalid('cid', 'people.student.cid_taken');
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
        $roles = [];
        $keys = [];

        foreach ($row->guardians() as $guardian) {
            $number = $guardian['number'];
            $relation = $row->get("guardian{$number}_relation");

            if ($guardian['role'] === null && $relation !== '') {
                $messages[] = (string) __('people.import.error.relation_invalid', ['column' => "guardian{$number}_relation"]);
            } elseif ($guardian['role'] !== null && in_array($guardian['role'], $roles, true)) {
                $messages[] = (string) __('people.import.error.same_slot');
            } elseif ($guardian['role'] !== null) {
                $roles[] = $guardian['role'];
            }

            $phoneColumn = "guardian{$number}_phone";
            $emailColumn = "guardian{$number}_email";
            $phoneError = self::refusal(fn (): mixed => FieldInput::phone($guardian['fields']['phone'], new FieldError('phone', 'people.guardian.phone_invalid')), $phoneColumn);
            $emailError = self::refusal(fn (): mixed => FieldInput::email($guardian['fields']['email'], new FieldError('email', 'people.guardian.email_invalid')), $emailColumn);

            if ($phoneError !== null || $emailError !== null) {
                array_push($messages, ...array_values(array_filter([$phoneError, $emailError])));

                continue;
            }

            $phone = FieldInput::phone($guardian['fields']['phone'], new FieldError('phone', 'people.guardian.phone_invalid'));
            $email = FieldInput::email($guardian['fields']['email'], new FieldError('email', 'people.guardian.email_invalid'));
            $contactColumn = $phone !== null || $email === null ? $phoneColumn : $emailColumn;

            $key = $ctx->guardian($phone, $email);
            if ($key === false) {
                $messages[] = self::invalid($contactColumn, 'people.guardian.contact_mismatch');
            } elseif (($phone !== null || $email !== null) && in_array($key, $keys, true)) {
                $messages[] = self::invalid($contactColumn, 'people.guardian.same_as_other_slot');
            } else {
                $keys[] = $key;
            }
        }

        return $messages;
    }

    /** The parser's refusal as the column's message, or null when it accepts the value. */
    private static function refusal(\Closure $parse, ?string $column = null): ?string
    {
        try {
            $parse();

            return null;
        } catch (FieldError $e) {
            return self::invalid($column ?? $e->field, $e->messageKey);
        }
    }

    /** The parser's value, or null when it refuses it (reported elsewhere). */
    private static function value(\Closure $parse): ?string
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

    private static function duplicate(string $column, int $row): string
    {
        return (string) __('people.import.error.duplicate_in_file', ['column' => $column, 'row' => $row]);
    }
}
