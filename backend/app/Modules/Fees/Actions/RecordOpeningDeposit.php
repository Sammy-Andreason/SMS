<?php

declare(strict_types=1);

namespace App\Modules\Fees\Actions;

use App\Modules\Fees\Actions\Concerns\RecordsOpeningBalance;
use App\Modules\Fees\DepositKind;
use App\Modules\Fees\FeesPermission;
use App\Modules\Fees\Models\FeeDeposit;
use App\Modules\Fees\PaymentMethod;
use App\Modules\Fees\Posting\DepositReceived;
use App\Modules\Fees\Posting\OpeningDeposit;
use App\Modules\Fees\Queries\OpeningBalances;
use App\Modules\Fees\Support\OpeningBalancesLock;
use App\Modules\Ledger\Contracts\ChartAccounts;
use App\Modules\Ledger\Contracts\Periods;
use App\Modules\Ledger\Contracts\Poster;
use App\Modules\People\Models\Enrolment;
use App\Platform\Audit\AuditWriter;
use App\Platform\Authorization\AccessContext;
use App\Platform\Database\Transactions;
use App\Platform\Http\FieldError;
use App\Platform\Money\Money;
use App\Platform\Numbering\Numbering;
use App\Platform\Tenancy\CurrentSchool;
use Illuminate\Support\Str;

/**
 * A student's opening deposit (pilot plan B2.3; spec 4.1 to 4.3): a security deposit the school already held for them
 * in the old books on the switch-over date, as one `fee_deposits` row of kind and method `opening`, into no money
 * account and with no reference, received and entered on the switch-over date; numbered from the opening counter
 * (RecordOpeningCredit::COUNTER, OPN-…: opening documents share it; DEP- numbers stay for deposits received); posted
 * P25 (Opening balance equity against Security deposits held for the student, an opening journal);
 * `fees.opening.deposit` written. fees.setup.manage. With $notBilled, a leaver's fee enrolment is marked not billed,
 * as for arrears (ruling R104).
 *
 * Refused: no `fees.deposit` mapping in the school (`form`, `fees.deposit.not_set_up`, asked before any lock); nothing
 * held (`amount`, `fees.opening.amount_positive`); the switch-over month closed (`form`, `fees.opening.locked`); a
 * student with no enrolment (`student_id`, `fees.opening.no_enrolment`); and a second standing opening deposit of the
 * student (`student_id`, `fees.deposit.opening.already_entered`, read under the locks; the index
 * `fee_deposits_opening_once` is the backstop). Not "one opening entry a student": a deposit stands beside the
 * student's opening arrears or credit. A voided one may be entered again.
 *
 * Lock order (design 5.5, Counter order), as RecordOpeningCredit's: the student FOR KEY SHARE, the enrolment FOR
 * SHARE, the fee enrolments FOR UPDATE, the switch-over month FOR SHARE (Periods::lockOpen, which names the financial
 * year), then the opening number, then the journal's.
 */
final readonly class RecordOpeningDeposit
{
    use RecordsOpeningBalance;

    public const string AUDIT = 'fees.opening.deposit';

    public function __construct(
        private CurrentSchool $current,
        private OpeningBalancesLock $lock,
        private Periods $periods,
        private EnsureFeeEnrolment $ensure,
        private ChartAccounts $chart,
        private Numbering $numbering,
        private Poster $poster,
        private AuditWriter $audit,
    ) {}

    public function handle(string $studentId, Money $amount, ?string $enrolmentId = null, bool $notBilled = false): FeeDeposit
    {
        $this->current->require();
        $userId = AccessContext::require(FeesPermission::SETUP)->userId;

        return Transactions::run(fn (): FeeDeposit => $this->write($studentId, $amount, $enrolmentId, $notBilled, $userId));
    }

    /** Whether the school has an account to hold deposits (`fees.deposit`): the opening balances screen offers one only then. */
    public function isSetUp(): bool
    {
        return $this->chart->idForMapping(DepositReceived::HELD) !== null;
    }

    /** The deposit written under the caller's transaction, as $userId (the import's commit; $locked as for arrears). */
    public function write(string $studentId, Money $amount, ?string $enrolmentId, bool $notBilled, string $userId, ?Enrolment $locked = null): FeeDeposit
    {
        Transactions::requireTransaction('RecordOpeningDeposit::write()');
        // Asked first: with no account to hold it, nothing is locked or written (P25 posts to the mapping).
        if (! $this->isSetUp()) {
            throw new FieldError('form', 'fees.deposit.not_set_up');
        }
        self::checkAmount($amount);
        $switchOver = $this->lock->open();
        $this->lockStudent($studentId, $enrolmentId, $notBilled, $userId, $locked, oneEntry: false);
        if (OpeningBalances::depositEntered($studentId)) {
            throw new FieldError('student_id', 'fees.deposit.opening.already_entered');
        }
        $number = $this->numbering->formatted(RecordOpeningCredit::COUNTER, RecordOpeningCredit::FORMAT, $this->periods->lockOpen($switchOver))->number;

        $deposit = FeeDeposit::query()->create([
            'student_id' => $studentId,
            'kind' => DepositKind::Opening,
            'amount' => $amount,
            'received_on' => $switchOver->toDateString(),
            'entry_date' => $switchOver->toDateString(),
            'method' => PaymentMethod::Opening,
            'receipt_no' => $number,
            'recorded_by_user_id' => $userId,
            'recorded_at' => now(),
            // Every deposit carries one; nothing reads an opening deposit's (one a student is the look under the locks).
            'payload_hash' => hash('sha256', (string) Str::uuid7()),
        ]);

        $this->poster->post(OpeningDeposit::request($deposit->id, $studentId, $amount, $switchOver, (string) __('fees.opening.deposit_journal', ['number' => $number])));
        $this->audit->record(self::AUDIT, $deposit, after: ['number' => $number, 'student_id' => $studentId, 'amount' => $amount->chhetrum, 'received_on' => $switchOver->toDateString(), 'not_billed' => $notBilled, 'by' => $userId]);

        return $deposit;
    }
}
