<?php

declare(strict_types=1);

namespace App\Modules\Banking\Actions;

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
use App\Platform\Ui\BankLines;
use App\Platform\Ui\BankLineSave;
use Carbon\CarbonImmutable;

/**
 * Records what a bank did on its own (design 3.10, 4.4 P16 and P17; plan F1): a charge it took (money out) or interest
 * it paid (money in), in one transaction with its journal. Needs banking.transfer.create (the accountant's). Audited
 * `banking.adjustment.recorded`.
 *
 * The form's id first (design 5.3, FormId::replayOrRun): a double submit returns the adjustment; another submission
 * under the id is refused (`form|banking.adjustment.changed`), a voided one's id too (`form|banking.adjustment.id_voided`).
 * Then: the bank a live bank account of the school (`bank_account|banking.adjustment.bank_invalid`, of another kind
 * `bank_account|banking.adjustment.bank_kind`), its details row held FOR UPDATE and made when missing
 * (EnsureBankAccounts::lockOne(), step 5); the counter account the one chosen, or when none is, the one the
 * direction's mapping points at (`banking.charges` for money out, `banking.interest` for money in;
 * `counter_account|banking.adjustment.mapping_missing` when it points at none), held FOR SHARE as a live postable
 * account that is neither a money nor a control account (ChartAccounts::lockPostable() with AccountFilter::counter(),
 * step 5a; `counter_account|banking.adjustment.counter_invalid`); the bank's day (`adjusted_on`) not after today nor
 * before the switch-over date (BooksSetup::assertEntryDay()); a closed month refused
 * (`adjusted_on|banking.adjustment.period_closed`) unless the accountant asks to post on today's date instead
 * (`$postToday`; Periods::lockOpenOrToday(), step 6; F1 fix round 1: charges turn up at reconciliation). A bank is
 * not guarded against going below nothing (an overdraft is the bank's to allow). Then the Poster (step 8). Opened from
 * a statement line ($fromLine): the line held before the bank's row (Platform BankLines::hold(), which takes that row),
 * refused when matched or set aside already (`form|ui.bank_line.done`), the adjustment on the line's bank only
 * (`bank_account|banking.adjustment.line_bank_fixed`), and matched to the line before the transaction ends (live re-test
 * N9).
 */
final readonly class RecordBankAdjustment
{
    public const string AUDIT = 'banking.adjustment.recorded';

    /** The bank's day in a closed month, without "post on today's date instead" (design 5.4). */
    public const string PERIOD_CLOSED = 'banking.adjustment.period_closed';

    /** A day in no month of the books yet. */
    public const string PERIOD_MISSING = 'banking.adjustment.period_missing';

    public function __construct(
        private CurrentSchool $current,
        private BooksSetup $books,
        private MoneyAccounts $accounts,
        private ChartAccounts $chart,
        private Periods $periods,
        private Poster $poster,
        private AuditWriter $audit,
        private EnsureBankAccounts $details,
        private BankLines $bankLines,
    ) {}

    /** $fromLine: the statement line the form was opened from, held and matched here (live re-test N9). */
    public function handle(string $id, string $bankLedgerAccountId, CarbonImmutable $adjustedOn, AdjustmentDirection $direction, ?string $counterAccountId, Money $amount, string $description, bool $postToday = false, ?BankLineSave $fromLine = null): BankAdjustment
    {
        $this->current->require();
        $userId = AccessContext::require(BankingPermission::TRANSFER)->userId;
        $in = CheckedBankAdjustment::of($id, $bankLedgerAccountId, $adjustedOn, $direction, $counterAccountId, $amount, $description, $postToday);

        return FormId::replayOrRun(BankAdjustment::query(), $in->id, $in->hash(), fn (): BankAdjustment => $this->record($in, $userId, $fromLine),
            self::changed(), new FieldError('form', 'banking.adjustment.id_invalid'), self::voided());
    }

    private function record(CheckedBankAdjustment $in, string $userId, ?BankLineSave $fromLine): BankAdjustment
    {
        $this->accounts->assertTakes($in->bankAccountId, MoneyKind::Bank,
            new FieldError('bank_account', 'banking.adjustment.bank_invalid'), new FieldError('bank_account', 'banking.adjustment.bank_kind'));
        // From a statement line: its bank's row first (step 5, the same row as below), the line refused when matched or
        // set aside already, and the adjustment on that bank only, so no second bank's row is ever taken (live re-test N9).
        $lineBank = $this->bankLines->hold($fromLine);
        if ($lineBank !== null && $in->bankAccountId !== $lineBank) {
            throw new FieldError('bank_account', 'banking.adjustment.line_bank_fixed');
        }
        // Step 5: the bank's details row, made when a bank added to the chart since has none (EnsureBankAccounts::lockOne).
        $this->details->lockOne($in->bankAccountId);
        $counter = $in->counterAccountId ?? $this->chart->idForMapping($in->direction->defaultMapping())
            ?? throw new FieldError('counter_account', 'banking.adjustment.mapping_missing');
        if (! $this->chart->lockPostable($counter, AccountFilter::counter())) {
            throw new FieldError('counter_account', 'banking.adjustment.counter_invalid');
        }
        $this->books->assertEntryDay($in->adjustedOn, new FieldError('adjusted_on', 'banking.adjustment.date_future'), new FieldError('adjusted_on', 'banking.adjustment.before_switch_over'));
        [$entryDate] = $this->periods->lockOpenOrToday($in->adjustedOn, $in->postToday, 'adjusted_on', self::PERIOD_CLOSED, self::PERIOD_MISSING);

        $adjustment = new BankAdjustment([
            'bank_ledger_account_id' => $in->bankAccountId,
            'adjusted_on' => $in->adjustedOn->toDateString(),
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
            'amount' => $in->amount->chhetrum, 'adjusted_on' => $in->adjustedOn->toDateString(), 'entry_date' => $entryDate->toDateString(),
        ]);
        $this->bankLines->match($fromLine, BankAdjustmentRecorded::SOURCE_TYPE, $adjustment->id, $entryDate, $in->amount);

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
