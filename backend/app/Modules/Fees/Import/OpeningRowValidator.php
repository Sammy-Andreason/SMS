<?php

declare(strict_types=1);

namespace App\Modules\Fees\Import;

use App\Modules\Fees\Posting\DepositReceived;
use App\Modules\Fees\Queries\NewestEnrolments;
use App\Modules\Fees\Queries\OpeningBalances;
use App\Modules\Fees\Support\OpeningBalancesLock;
use App\Modules\Ledger\Contracts\ChartAccounts;
use App\Modules\People\EnrolmentStatus;
use App\Modules\People\Models\Enrolment;
use App\Platform\Http\FieldInput;
use App\Platform\Money\InvalidAmount;
use App\Platform\Money\Money;
use Carbon\CarbonImmutable;

/**
 * Checks the rows of an opening balances import (C15) before anything is saved, every row at once, and reads them
 * into OpeningRows. Each row names a student of the school by admission number, once in the file; it has an owed
 * amount (with its original due date, `Y-m-d`, from 2000 to the switch-over date: review M8) or a credit amount, never
 * both, and a security deposit held (`deposit`, pilot plan B2.3) or not: at least one of the three (0 reads as blank:
 * C16 review M10), each an amount in ngultrum above nothing (at most two decimals); `not_billed` is blank, yes or no.
 * Then, as the Actions would refuse it: a student with no enrolment (enrol them in People first), with their opening
 * balance already entered (when the row has arrears or a credit), with their opening deposit already entered (when
 * it has a deposit, named on that column), a deposit in a school with no account for deposits, or marked not billed
 * while still active (read for every row in a few statements: simplify #16). Messages name the column, never quote
 * a cell.
 */
final class OpeningRowValidator
{
    private const array YES = ['yes', 'y', 'true', '1'];

    private const array NO = ['', 'no', 'n', 'false', '0'];

    /**
     * Every row's messages (sheet row => messages; none for a row that passes), and the rows read.
     *
     * @param  list<array{row: int, fields: array<string, string>}>  $rows
     * @return array{errors: array<int, list<string>>, rows: list<OpeningRow>}
     */
    public static function check(array $rows, CarbonImmutable $switchOver): array
    {
        $students = self::students($rows);
        $ids = array_values($students);
        $newest = NewestEnrolments::forStudents($ids);
        $entered = OpeningBalances::enteredAmong($ids);
        $deposits = OpeningBalances::depositsEnteredAmong($ids);
        $depositsSetUp = app(ChartAccounts::class)->idForMapping(DepositReceived::HELD) !== null;
        $seen = [];
        $errors = [];
        $read = [];
        foreach ($rows as $stored) {
            [$messages, $row] = self::parse($stored['row'], $stored['fields'], $students, $switchOver);
            if ($row !== null) {
                $messages = self::state($row, $newest, $entered, $deposits, $depositsSetUp);
            }
            $number = $stored['fields']['admission_no'] ?? '';
            if ($number !== '' && isset($seen[$number])) {
                $messages[] = (string) __('fees.opening.import.error.repeated');
            }
            $seen[$number] = true;
            if ($messages !== []) {
                $errors[$stored['row']] = $messages;
            } elseif ($row !== null) {
                $read[] = $row;
            }
        }

        return ['errors' => $errors, 'rows' => $read];
    }

    /**
     * The rows read again at the commit (their student found afresh), without the checks of the students' state,
     * which the Actions make under their locks; a row that no longer reads is an OpeningRowRefused.
     *
     * @param  list<array{row: int, fields: array<string, string>}>  $rows
     * @return list<OpeningRow>
     */
    public static function read(array $rows, CarbonImmutable $switchOver): array
    {
        $students = self::students($rows);
        $read = [];
        foreach ($rows as $stored) {
            [$messages, $row] = self::parse($stored['row'], $stored['fields'], $students, $switchOver);
            $read[] = $row ?? throw new OpeningRowRefused($stored['row'], $messages[0] ?? self::invalid('admission_no', (string) __('fees.opening.import.error.unknown_student')));
        }

        return $read;
    }

    /** A message for a column: the column's name and what is wrong. */
    public static function invalid(string $column, string $message): string
    {
        return (string) __('fees.opening.import.error.invalid', ['column' => $column, 'message' => $message]);
    }

    /**
     * The school's students the rows name, by admission number.
     *
     * @param  list<array{row: int, fields: array<string, string>}>  $rows
     * @return array<string, string> admission number => student id
     */
    private static function students(array $rows): array
    {
        return OpeningBalances::studentsByAdmissionNo(array_map(fn (array $row): string => $row['fields']['admission_no'] ?? '', $rows));
    }

    /**
     * One row's messages about its own cells, in the columns' order, and the row read when it has none.
     *
     * @param  array<string, string>  $fields
     * @param  array<string, string>  $students
     * @return array{list<string>, OpeningRow|null}
     */
    private static function parse(int $number, array $fields, array $students, CarbonImmutable $switchOver): array
    {
        $messages = [];
        $admission = $fields['admission_no'] ?? '';
        $studentId = $students[$admission] ?? null;
        if ($admission === '') {
            $messages[] = self::invalid('admission_no', (string) __('fees.opening.import.error.required'));
        } elseif ($studentId === null) {
            $messages[] = self::invalid('admission_no', (string) __('fees.opening.import.error.unknown_student'));
        }

        // An amount of nothing is a column not used (C16 review M10): an accountant's sheet holds zeros there.
        $owedText = self::blankIfNothing($fields['owed_amount'] ?? '');
        $creditText = self::blankIfNothing($fields['credit_amount'] ?? '');
        $depositText = self::blankIfNothing($fields['deposit'] ?? '');
        if ($owedText !== '' && $creditText !== '') {
            $messages[] = (string) __('fees.opening.import.error.both');
        } elseif ($owedText === '' && $creditText === '' && $depositText === '') {
            $messages[] = (string) __('fees.opening.import.error.neither');
        }
        $owed = self::amount('owed_amount', $owedText, $messages);
        $credit = self::amount('credit_amount', $creditText, $messages);
        $deposit = self::amount('deposit', $depositText, $messages);

        // A due date is the arrears' only: one beside a credit is not read.
        $dueOn = null;
        $dueText = $owedText === '' ? '' : ($fields['original_due_on'] ?? '');
        if ($owedText !== '' && $dueText === '') {
            $messages[] = self::invalid('original_due_on', (string) __('fees.opening.import.error.required'));
        } elseif ($dueText !== '' && ! FieldInput::isDate($dueText)) {
            $messages[] = self::invalid('original_due_on', (string) __('fees.opening.import.error.date'));
        } elseif ($dueText !== '') {
            $dueOn = CarbonImmutable::parse($dueText)->startOfDay();
            if (! OpeningBalancesLock::dueOnTaken($dueOn, $switchOver)) {
                $messages[] = self::invalid('original_due_on', (string) __('fees.opening.due_on_out_of_range'));
            }
        }

        $billed = mb_strtolower($fields['not_billed'] ?? '');
        $notBilled = in_array($billed, self::YES, true);
        if (! $notBilled && ! in_array($billed, self::NO, true)) {
            $messages[] = self::invalid('not_billed', (string) __('fees.opening.import.error.yes_no'));
        }

        $amount = $owed ?? $credit;
        if ($messages !== [] || $studentId === null || ($amount === null && $deposit === null)) {
            return [$messages, null];
        }

        return [[], new OpeningRow($number, $studentId, $amount, $dueOn, $notBilled, $deposit)];
    }

    /**
     * What the Actions would refuse of the row's student now: no enrolment; an opening balance already, for a row with
     * arrears or a credit; an opening deposit already, or no account for deposits, for a row with a deposit; not billed
     * while active. Read without locks: the commit's Actions check again under them.
     *
     * @param  array<string, Enrolment>  $newest
     * @param  array<string, true>  $entered
     * @param  array<string, true>  $deposits
     * @return list<string>
     */
    private static function state(OpeningRow $row, array $newest, array $entered, array $deposits, bool $depositsSetUp): array
    {
        $enrolment = $newest[$row->studentId] ?? null;
        if ($enrolment === null) {
            return [self::invalid('admission_no', (string) __('fees.opening.no_enrolment'))];
        }
        $messages = [];
        if ($row->amount !== null && isset($entered[$row->studentId])) {
            $messages[] = self::invalid('admission_no', (string) __('fees.opening.already_entered'));
        }
        if ($row->deposit !== null && ! $depositsSetUp) {
            $messages[] = self::invalid('deposit', (string) __('fees.deposit.not_set_up'));
        } elseif ($row->deposit !== null && isset($deposits[$row->studentId])) {
            $messages[] = self::invalid('deposit', (string) __('fees.deposit.opening.already_entered'));
        }
        if ($row->notBilled && $enrolment->status === EnrolmentStatus::Active) {
            $messages[] = self::invalid('not_billed', (string) __('fees.opening.not_billed_active'));
        }

        return $messages;
    }

    /** $text, or blank when it is an amount of nothing (0, 0.00, 0,000.00). */
    private static function blankIfNothing(string $text): string
    {
        return preg_match('/^0[0,]*(\.0*)?$/', trim($text)) === 1 ? '' : $text;
    }

    /**
     * An amount column read, or null when blank or unreadable; one that is not ngultrum above nothing adds its message.
     *
     * @param  list<string>  $messages
     */
    private static function amount(string $column, string $text, array &$messages): ?Money
    {
        if ($text === '') {
            return null;
        }
        try {
            $amount = Money::parse($text);
        } catch (InvalidAmount) {
            $amount = Money::zero();
        }
        if ($amount->isPositive()) {
            return $amount;
        }
        $messages[] = self::invalid($column, (string) __('fees.opening.import.error.amount'));

        return null;
    }
}
