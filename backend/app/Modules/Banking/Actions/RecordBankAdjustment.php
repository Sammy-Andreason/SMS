<?php

declare(strict_types=1);

namespace App\Modules\Banking\Actions;

use App\Modules\Banking\Actions\Concerns\LocksBanking;
use App\Modules\Banking\Actions\Input\CheckedBankAdjustment;
use App\Modules\Banking\AdjustmentDirection;
use App\Modules\Banking\BankingPermission;
use App\Modules\Banking\Models\BankAdjustment;
use App\Modules\Banking\Posting\BankAdjustmentRecorded;
use App\Modules\Ledger\Contracts\AccountFilter;
use App\Modules\Ledger\Contracts\BooksSetup;
use App\Modules\Ledger\Contracts\ChartAccounts;
use App\Modules\Ledger\Contracts\MoneyAccounts;
use App\Modules\Ledger\Contracts\MoneyKind;
use App\Modules\Ledger\Contracts\Periods;
use App\Modules\Ledger\Contracts\Poster;
use App\Platform\Audit\AuditWriter;
use App\Platform\Authorization\AccessContext;
use App\Platform\Database\FormId;
use App\Platform\Http\FieldError;
use App\Platform\Money\Money;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\SchoolClock;
use Carbon\CarbonImmutable;

/**
 * Records what a bank did on its own (design 3.10, 4.4 P16 and P17; plan F1): a charge it took (money out) or interest
 * it paid (money in), in one transaction with its journal. Needs banking.transfer.create (the accountant's). Audited
 * `banking.adjustment.recorded`.
 *
 * The form's id first (design 5.3, FormId::replayOrRun): a double submit returns the adjustment; another submission
 * under the id is refused (`form|banking.adjustment.changed`), a voided one's id too (`form|banking.adjustment.id_voided`).
 * Then: the bank a live bank account of the school (`bank_account|banking.adjustment.bank_invalid`, of another kind
 * `bank_account|banking.adjustment.bank_kind`); the counter account the one chosen, or when none is, the one the
 * direction's mapping points at (`banking.charges` for money out, `banking.interest` for money in;
 * `counter_account|banking.adjustment.mapping_missing` when it points at none), held FOR SHARE as a live postable
 * account that is neither a money nor a control account (ChartAccounts::lockPostable() with AccountFilter::counter(),
 * step 5a; `counter_account|banking.adjustment.counter_invalid`); the day not after today nor before the switch-over
 * date, in an open month (`entry_date|banking.adjustment.period_closed`; Periods::lockOpenOrToday(), step 6). A bank is
 * not guarded against going below nothing (an overdraft is the bank's to allow). Then the Poster (step 8).
 */
final readonly class RecordBankAdjustment
{
    use LocksBanking;

    public const string AUDIT = 'banking.adjustment.recorded';

    /** A day in a closed month (an adjustment has one date, the bank's: it is never posted on another day). */
    public const string PERIOD_CLOSED = 'banking.adjustment.period_closed';

    /** A day in no month of the books yet. */
    public const string PERIOD_MISSING = 'banking.adjustment.period_missing';

    public function __construct(
        private CurrentSchool $current,
        private SchoolClock $clock,
        private BooksSetup $books,
        private MoneyAccounts $accounts,
        private ChartAccounts $chart,
        private Periods $periods,
        private Poster $poster,
        private AuditWriter $audit,
    ) {}

    public function handle(string $id, string $bankLedgerAccountId, CarbonImmutable $entryDate, AdjustmentDirection $direction, ?string $counterAccountId, Money $amount, string $description): BankAdjustment
    {
        $this->current->require();
        $userId = AccessContext::require(BankingPermission::TRANSFER)->userId;
        $in = CheckedBankAdjustment::of($id, $bankLedgerAccountId, $entryDate, $direction, $counterAccountId, $amount, $description);

        return FormId::replayOrRun(BankAdjustment::query(), $in->id, $in->hash(), fn (): BankAdjustment => $this->record($in, $userId),
            self::changed(), new FieldError('form', 'banking.adjustment.id_invalid'), self::voided());
    }

    private function record(CheckedBankAdjustment $in, string $userId): BankAdjustment
    {
        $this->accounts->assertTakes($in->bankAccountId, MoneyKind::Bank,
            new FieldError('bank_account', 'banking.adjustment.bank_invalid'), new FieldError('bank_account', 'banking.adjustment.bank_kind'));
        $counter = $in->counterAccountId ?? $this->chart->idForMapping($in->direction->defaultMapping())
            ?? throw new FieldError('counter_account', 'banking.adjustment.mapping_missing');
        if (! $this->chart->lockPostable($counter, AccountFilter::counter())) {
            throw new FieldError('counter_account', 'banking.adjustment.counter_invalid');
        }
        self::assertDay($this->clock, $this->books, $in->entryDate,
            new FieldError('entry_date', 'banking.adjustment.date_future'), new FieldError('entry_date', 'banking.adjustment.before_switch_over'));
        [$entryDate] = $this->periods->lockOpenOrToday($in->entryDate, false, 'entry_date', self::PERIOD_CLOSED, self::PERIOD_MISSING);

        $adjustment = new BankAdjustment([
            'bank_ledger_account_id' => $in->bankAccountId,
            'entry_date' => $entryDate->toDateString(),
            'direction' => $in->direction,
            'counter_account_id' => $counter,
            'amount' => $in->amount,
            'description' => $in->description,
            'recorded_by_user_id' => $userId,
            'recorded_at' => now(),
            'payload_hash' => $in->hash(),
        ]);
        $adjustment->id = $in->id;
        $adjustment->save();

        $this->poster->post(BankAdjustmentRecorded::request($adjustment->id, $in->bankAccountId, $in->direction, $counter, $in->amount, $entryDate, $in->description));
        $this->audit->record(self::AUDIT, $adjustment, after: [
            'bank_ledger_account_id' => $in->bankAccountId, 'direction' => $in->direction->value, 'counter_account_id' => $counter,
            'amount' => $in->amount->chhetrum, 'entry_date' => $entryDate->toDateString(),
        ]);

        return $adjustment;
    }

    private static function changed(): FieldError
    {
        return new FieldError('form', 'banking.adjustment.changed');
    }

    private static function voided(): FieldError
    {
        return new FieldError('form', 'banking.adjustment.id_voided');
    }
}
