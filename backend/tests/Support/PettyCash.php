<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Modules\Ledger\Contracts\AccountTotals;
use App\Modules\Ledger\Contracts\JournalRef;
use App\Modules\Ledger\Contracts\Side;
use App\Modules\Payables\Actions\RecordPettyCashVoucher;
use App\Modules\Payables\Models\PettyCashVoucher;
use App\Platform\Money\Money;
use App\Platform\Tenancy\SchoolClock;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;

/**
 * Petty cash for the payables tests (E4), in the current school as Bills::books() leaves it (the books switched over on
 * 1 November 2026, the standard chart: 1020 Petty cash, 1100 the bank).
 */
final class PettyCash
{
    /** The float's ledger account id (1020). */
    public static function account(): string
    {
        return LedgerChart::account('1020')->id;
    }

    /**
     * The float topped up by Nu. $ngultrum from the bank on $date, as a journal written round Payables (Banking's
     * transfer is not built yet): debit 1020, credit 1100.
     */
    public static function fund(int $ngultrum, string $date = '2026-11-02'): JournalRef
    {
        return Postings::post(Postings::request([
            Postings::line('1020', Side::Debit, $ngultrum * 100),
            Postings::line('1100', Side::Credit, $ngultrum * 100),
        ], $date, description: 'Petty cash top-up'));
    }

    /**
     * A voucher recorded by whoever is signed in: Nu. $ngultrum of stationery (5120) from the float, spent today unless
     * $spentOn, under a new form id unless $id.
     */
    public static function spend(int|Money $ngultrum, ?string $spentOn = null, ?string $id = null, string $payee = 'Norbu Traders', string $description = 'Printer paper', string $expense = '5120', ?UploadedFile $receipt = null, bool $postToday = false): PettyCashVoucher
    {
        return app(RecordPettyCashVoucher::class)->handle(
            $id ?? (string) Str::uuid7(),
            self::account(),
            $spentOn === null ? app(SchoolClock::class)->today() : CarbonImmutable::parse($spentOn),
            $payee,
            $description,
            LedgerChart::account($expense)->id,
            $ngultrum instanceof Money ? $ngultrum : Money::ngultrum($ngultrum),
            $receipt,
            $postToday,
        );
    }

    /** The float's ledger balance, as of the end of $asOf, or everything posted. */
    public static function balance(?string $asOf = null): Money
    {
        return app(AccountTotals::class)->balance(self::account(), $asOf === null ? null : CarbonImmutable::parse($asOf));
    }

    /** A receipt's photo: a small PDF, as a phone scan would arrive. */
    public static function receipt(): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('receipt.pdf', Pdf::bytes('receipt'));
    }
}
