<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Modules\Fees\Actions\Input\PaymentLineInput;
use App\Modules\Fees\Actions\Input\RecordPaymentInput;
use App\Modules\Fees\Actions\RecordPayment;
use App\Modules\Fees\Models\FeePayment;
use App\Modules\Fees\PaymentMethod;
use App\Modules\People\Models\Enrolment;
use App\Modules\School\Models\Section;
use App\Platform\Identity\Models\User;
use App\Platform\Money\Money;
use App\Platform\Tenancy\Models\School;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

/**
 * The payment tests' fixtures (RecordPaymentTest, PaymentInvariantsTest, ReceiptNumbersTest, the student fees page).
 * Needs a test clock in November 2026 for the setup.
 */
final class FeePayments
{
    /**
     * FeeDues::school() (books from 1 January 2026, switched over and fees started on 1 March 2026, the bank account
     * named Bank of Bhutan, tuition at Nu. 14,000 a month, the accountant signed in) with Pema Dorji enrolled from
     * March and her March tuition charged (due 10 March).
     *
     * @return array{school: School, accountant: User, section: Section, pema: Enrolment}
     */
    public static function school(): array
    {
        ['school' => $school, 'accountant' => $accountant, 'section' => $section] = FeeDues::school();
        $pema = FeeEnrolments::enrol($section, 'Pema');
        FeeDues::generate($pema, '2026-03-01');

        return ['school' => $school, 'accountant' => $accountant, 'section' => $section, 'pema' => $pema];
    }

    /** The account with $code: 1100 is the bank (Bank of Bhutan), 1010 cash on hand. */
    public static function account(string $code = '1100'): string
    {
        return LedgerChart::account($code)->id;
    }

    /**
     * A payment form's submission: by default Nu. 14,000 for Pema by mBoB into the bank on 12 March 2026, journal
     * number MB-1001. $lines are [student id, ngultrum] or a PaymentLineInput.
     *
     * @param  list<array{string, int}|PaymentLineInput>  $lines
     */
    public static function input(
        array $lines,
        ?string $id = null,
        string $on = '2026-03-12',
        PaymentMethod $method = PaymentMethod::Mbob,
        ?string $account = null,
        ?string $ref = 'MB-1001',
        ?string $payer = null,
        ?string $note = null,
        bool $postOnToday = false,
    ): RecordPaymentInput {
        return new RecordPaymentInput(
            $id ?? (string) Str::uuid7(),
            CarbonImmutable::parse($on),
            $method,
            $account ?? self::account(),
            $ref,
            $payer,
            $note,
            array_map(fn (array|PaymentLineInput $line): PaymentLineInput => $line instanceof PaymentLineInput ? $line : new PaymentLineInput($line[0], Money::ngultrum($line[1])), $lines),
            $postOnToday,
        );
    }

    /**
     * Records $in (or the default for $studentId) as the signed-in user; $postOnToday is the clerk's "post on today's
     * date instead" for a closed month (D19).
     *
     * @param  list<array{string, int}|PaymentLineInput>  $lines
     */
    public static function record(array $lines, ?string $id = null, string $on = '2026-03-12', PaymentMethod $method = PaymentMethod::Mbob, ?string $account = null, ?string $ref = 'MB-1001', bool $postOnToday = false): FeePayment
    {
        // Cash goes into cash on hand unless another account is given (a method takes only its kind of account).
        $account ??= $method === PaymentMethod::Cash ? self::account('1010') : null;

        return app(RecordPayment::class)->handle(self::input($lines, $id, $on, $method, $account, $ref, postOnToday: $postOnToday));
    }
}
