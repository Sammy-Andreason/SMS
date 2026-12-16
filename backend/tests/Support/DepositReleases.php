<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Modules\Fees\Actions\ApproveDepositRelease;
use App\Modules\Fees\Actions\Input\RecordDepositInput;
use App\Modules\Fees\Actions\MarkDepositReleasePaid;
use App\Modules\Fees\Actions\RecordDeposit;
use App\Modules\Fees\Actions\RequestDepositRelease;
use App\Modules\Fees\Models\FeeDeposit;
use App\Modules\Fees\Models\FeeDepositRelease;
use App\Modules\Fees\PaymentMethod;
use App\Modules\Fees\Posting\DepositReceived;
use App\Modules\Fees\Posting\PaymentRecorded;
use App\Modules\Fees\Queries\DepositsHeld;
use App\Modules\Fees\Queries\Outstanding;
use App\Modules\Fees\RefundMethod;
use App\Modules\Ledger\Contracts\PartyBalances;
use App\Modules\Ledger\Contracts\PartyKind;
use App\Modules\Ledger\Contracts\SourceJournals;
use App\Modules\Ledger\Models\JournalLine;
use App\Modules\Ledger\Verify\LedgerVerifier;
use App\Platform\Authorization\Role;
use App\Platform\Identity\Models\User;
use App\Platform\Money\Money;
use App\Platform\Tenancy\Models\School;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use PHPUnit\Framework\Assert;
use Tests\Support\Money\FeeDocumentChecks;

/**
 * The deposit release tests' fixtures (pilot plan B2.5: DepositRefundPaidTest, VoidDepositReleaseTest). Needs a test
 * clock in November 2026 for the setup.
 */
final class DepositReleases
{
    /**
     * FeePayments::school() with Pema paying Nu. 1,500 of her March tuition (so she owes Nu. 12,500) and her deposit of
     * Nu. 12,500 recorded (DEP-2026-000001); a principal to decide, and the accountant signed in.
     *
     * @return array{school: School, accountant: User, principal: User, student: string, deposit: FeeDeposit}
     */
    public static function school(): array
    {
        ['school' => $school, 'accountant' => $accountant, 'pema' => $pema] = FeePayments::school();
        $principal = FeeConcessions::userWith($school, Role::Principal);
        ActsInSchool::signedIn($school, $accountant);
        FeePayments::record([[$pema->student_id, 1_500]]);
        $deposit = app(RecordDeposit::class)->handle(new RecordDepositInput((string) Str::uuid7(), $pema->student_id, Money::ngultrum(12_500), CarbonImmutable::parse('2026-03-12'), PaymentMethod::BankTransfer, FeePayments::account(), 'BT-5001'));

        return ['school' => $school, 'accountant' => $accountant, 'principal' => $principal, 'student' => $pema->student_id, 'deposit' => $deposit];
    }

    /** Asked as the signed-in user, the parts in ngultrum. */
    public static function ask(string $studentId, int $refund = 8_000, int $damages = 2_500, int $fees = 2_000): FeeDepositRelease
    {
        return app(RequestDepositRelease::class)->handle($studentId, Money::ngultrum($refund), Money::ngultrum($damages), Money::ngultrum($fees), 'The student has left');
    }

    /** Asked as the signed-in user (parts in ngultrum), then approved by $principal, $back signed in again. */
    public static function approved(School $school, string $studentId, User $principal, User $back, int $refund = 8_000, int $damages = 2_500, int $fees = 2_000): FeeDepositRelease
    {
        $release = self::ask($studentId, $refund, $damages, $fees);

        return FeeConcessions::decideAs($school, $principal, $back, fn (): FeeDepositRelease => app(ApproveDepositRelease::class)->handle($release));
    }

    /** Marks $release's refund paid as the signed-in user: by default by transfer from the bank on 15 November 2026, TR-7701. */
    public static function markPaid(FeeDepositRelease $release, RefundMethod $method = RefundMethod::BankTransfer, ?string $account = null, ?string $reference = 'TR-7701', string $on = '2026-11-15'): void
    {
        $account ??= FeePayments::account($method === RefundMethod::Cash ? '1010' : '1100');
        app(MarkDepositReleasePaid::class)->handle($release, $method, $account, $reference, CarbonImmutable::parse($on));
    }

    /**
     * A journal's lines as [account code, debit, credit, student]; none when it is not posted.
     *
     * @return list<array{string, string, string, string|null}>
     */
    public static function journal(string $sourceType, string $id, string $event): array
    {
        $journal = app(SourceJournals::class)->journal($sourceType, $id, $event);
        if ($journal === null) {
            return [];
        }

        return array_values(JournalLine::query()->where('journal_id', $journal->id)->with('account:id,code')->orderBy('line_no')->get()
            ->map(fn (JournalLine $line): array => [$line->account->code ?? '', $line->debit_amount->format(), $line->credit_amount->format(), $line->party_id])->all());
    }

    /** The three ties at nothing for $studentId: ledger:verify clean, the books' figures each the subledger's, and every fee document's journals and numbers. */
    public static function assertTied(string $studentId): void
    {
        $balances = app(PartyBalances::class);
        Assert::assertSame([], app(LedgerVerifier::class)->run()->lines());
        Assert::assertSame((DepositsHeld::perStudent()[$studentId] ?? Money::zero())->chhetrum, $balances->balance(DepositReceived::HELD, PartyKind::Student, $studentId)->chhetrum);
        Assert::assertSame((Outstanding::advancePerStudent()[$studentId] ?? Money::zero())->chhetrum, $balances->balance(PaymentRecorded::ADVANCE, PartyKind::Student, $studentId)->chhetrum);
        Assert::assertSame((Outstanding::perStudent()[$studentId] ?? Money::zero())->chhetrum, $balances->balance('fees.receivable', PartyKind::Student, $studentId)->chhetrum);
        Assert::assertSame([], FeeDocumentChecks::problems());
    }
}
