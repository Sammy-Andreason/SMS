<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Modules\Payables\Actions\PayBills;
use App\Modules\Payables\Actions\SaveBill;
use App\Modules\Payables\Actions\SaveSupplier;
use App\Modules\Payables\Actions\SubmitBill;
use App\Modules\Payables\Actions\SwitchPayablesOn;
use App\Modules\Payables\Models\Bill;
use App\Modules\Payables\Models\BillPayment;
use App\Modules\Payables\Models\Supplier;
use App\Modules\Payables\PayMethod;
use App\Platform\Authorization\Role;
use App\Platform\Identity\Models\User;
use App\Platform\Money\Money;
use App\Platform\Tenancy\Models\School;
use App\Platform\Tenancy\SchoolClock;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;

/**
 * Supplier bills for the payables tests (E2a), saved by whoever is signed in in the current school. books() needs a
 * test clock in November 2026 (feesBooksOf(): the books switched over on 1 November 2026).
 */
final class Bills
{
    /** pay()'s default: a transfer number made from the form id. */
    public const string OWN_REFERENCE = 'FT-own';

    /**
     * $school (a new one by default) with Books setup complete and Payables switched on by its accountant, who stays
     * signed in.
     *
     * @return array{0: School, 1: User}
     */
    public static function books(?School $school = null): array
    {
        $school ??= School::factory()->create();
        $accountant = feesBooksOf($school);
        app(SwitchPayablesOn::class)->handle();

        return [$school, $accountant];
    }

    /** A supplier of the current school, saved by the accountant signed in. */
    public static function supplier(string $name = 'Druk Stationers', int $termsDays = 0): Supplier
    {
        return app(SaveSupplier::class)->handle(null, ['name' => $name, 'payment_terms_days' => $termsDays]);
    }

    /** A principal of $school, signed in. */
    public static function principal(School $school): User
    {
        $principal = ActsInSchool::userWithRole($school, Role::Principal);
        ActsInSchool::signedIn($school, $principal);

        return $principal;
    }

    /**
     * One line of a bill, on the account with $code.
     *
     * @return array{expense_account_id: string, description: string, amount: Money}
     */
    public static function line(string $code, int $ngultrum, string $description = 'Printer paper'): array
    {
        return ['expense_account_id' => LedgerChart::account($code)->id, 'description' => $description, 'amount' => Money::ngultrum($ngultrum)];
    }

    /** A bill's photo: a small PDF, as a phone scan would arrive. */
    public static function photo(string $name = 'bill.pdf'): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, Pdf::bytes('bill'));
    }

    /**
     * A draft bill of $supplier (new, or $bill saved again), with a photo unless $photo is false.
     *
     * @param  list<array{expense_account_id: string, description: string, amount: Money}>|null  $lines  stationery, Nu. 4,500, by default
     */
    public static function draft(Supplier $supplier, ?array $lines = null, string $billDate = '2026-11-10', ?string $number = 'INV-101', bool $photo = true, ?Bill $bill = null, ?string $dueOn = null, string $description = 'Stationery for the office'): Bill
    {
        return app(SaveBill::class)->handle(
            $bill,
            $supplier->id,
            $number,
            CarbonImmutable::parse($billDate),
            $dueOn === null ? null : CarbonImmutable::parse($dueOn),
            $description,
            $lines ?? [self::line('5120', 4_500)],
            $photo ? self::photo() : null,
        );
    }

    /** A draft of Nu. $ngultrum of stationery, then submitted: approved at once at or below the limit, waiting above it. */
    public static function submitted(Supplier $supplier, int $ngultrum, ?string $number = null, string $billDate = '2026-11-10'): Bill
    {
        $bill = self::draft($supplier, [self::line('5120', $ngultrum)], $billDate, $number);

        return app(SubmitBill::class)->handle($bill);
    }

    /**
     * $supplier's bills paid (PayBills) by whoever is signed in: Nu. amounts by bill id, by transfer from the bank (1100)
     * with a transfer number by default (one of the form id's own, so two payments never repeat a number: live test M5),
     * on today, under a new form id unless $id is given.
     *
     * @param  array<string, int>  $ngultrum  bill id => Nu.
     */
    public static function pay(Supplier $supplier, array $ngultrum, int $withheld = 0, PayMethod $method = PayMethod::BankTransfer, string $account = '1100', ?string $reference = self::OWN_REFERENCE, ?string $paidOn = null, ?string $id = null, bool $postToday = false): BillPayment
    {
        $id ??= (string) Str::uuid7();

        return app(PayBills::class)->handle(
            $id,
            $supplier->id,
            array_map(fn (int $amount): Money => Money::ngultrum($amount), $ngultrum),
            $method,
            LedgerChart::account($account)->id,
            $reference === self::OWN_REFERENCE ? 'FT-'.strtoupper(substr(str_replace('-', '', $id), -10)) : $reference,
            $paidOn === null ? app(SchoolClock::class)->today() : CarbonImmutable::parse($paidOn),
            Money::ngultrum($withheld),
            $postToday,
        );
    }
}
