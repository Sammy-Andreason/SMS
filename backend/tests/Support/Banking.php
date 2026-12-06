<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Modules\Banking\Actions\RecordBankAdjustment;
use App\Modules\Banking\Actions\RecordTransfer;
use App\Modules\Banking\Actions\SwitchBankingOn;
use App\Modules\Banking\AdjustmentDirection;
use App\Modules\Banking\Models\BankAdjustment;
use App\Modules\Banking\Models\MoneyTransfer;
use App\Modules\Ledger\Contracts\AccountTotals;
use App\Platform\Identity\Models\User;
use App\Platform\Money\Money;
use App\Platform\Tenancy\Models\School;
use App\Platform\Tenancy\SchoolClock;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

/**
 * Banking for its tests (F1), in the current school as books() leaves it: the books switched over on 1 November 2026
 * with the standard chart (1010 Cash on hand, 1020 Petty cash, 1100 the bank, 5460 Bank charges, 4210 Bank interest),
 * Payables and Banking switched on by the accountant, who stays signed in. Needs a test clock in November 2026.
 */
final class Banking
{
    /**
     * $school (a new one by default) with Books setup complete, Payables and Banking switched on by its accountant.
     *
     * @return array{0: School, 1: User}
     */
    public static function books(?School $school = null): array
    {
        [$school, $accountant] = Bills::books($school);
        app(SwitchBankingOn::class)->handle();

        return [$school, $accountant];
    }

    /**
     * A transfer recorded by whoever is signed in: Nu. $ngultrum from the account with code $from to the one with code
     * $to, on $on (today by default), under a new form id unless $id.
     */
    public static function transfer(string $from, string $to, int|Money $ngultrum, ?string $on = null, ?string $id = null, ?string $reference = null, string $description = 'Cash banked', bool $postToday = false): MoneyTransfer
    {
        return app(RecordTransfer::class)->handle(
            $id ?? (string) Str::uuid7(),
            LedgerChart::account($from)->id,
            LedgerChart::account($to)->id,
            $on === null ? app(SchoolClock::class)->today() : CarbonImmutable::parse($on),
            $ngultrum instanceof Money ? $ngultrum : Money::ngultrum($ngultrum),
            $reference,
            $description,
            $postToday,
        );
    }

    /**
     * A bank adjustment recorded by whoever is signed in on the bank $bank (1100 by default): Nu. $ngultrum $direction, against the
     * account with code $counter (the default for the direction when null), on $on (today by default), posted on
     * today when its month is closed and $postToday.
     */
    public static function adjustment(AdjustmentDirection $direction, int|Money $ngultrum, ?string $counter = null, ?string $on = null, ?string $id = null, string $description = 'Service charge', bool $postToday = false, string $bank = '1100'): BankAdjustment
    {
        return app(RecordBankAdjustment::class)->handle(
            $id ?? (string) Str::uuid7(),
            LedgerChart::account($bank)->id,
            $on === null ? app(SchoolClock::class)->today() : CarbonImmutable::parse($on),
            $direction,
            $counter === null ? null : LedgerChart::account($counter)->id,
            $ngultrum instanceof Money ? $ngultrum : Money::ngultrum($ngultrum),
            $description,
            $postToday,
        );
    }

    /** The ledger balance of the account with $code, as of the end of $asOf, or everything posted. */
    public static function balance(string $code, ?string $asOf = null): Money
    {
        return app(AccountTotals::class)->balance(LedgerChart::account($code)->id, $asOf === null ? null : CarbonImmutable::parse($asOf));
    }
}
