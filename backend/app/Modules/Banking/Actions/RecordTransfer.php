<?php

declare(strict_types=1);

namespace App\Modules\Banking\Actions;

use App\Modules\Banking\Actions\Concerns\LocksBanking;
use App\Modules\Banking\Actions\Input\CheckedTransfer;
use App\Modules\Banking\BankingPermission;
use App\Modules\Banking\Models\MoneyTransfer;
use App\Modules\Banking\Posting\TransferRecorded;
use App\Modules\Ledger\Contracts\BooksSetup;
use App\Modules\Ledger\Contracts\MoneyAccounts;
use App\Modules\Ledger\Contracts\Periods;
use App\Modules\Ledger\Contracts\Poster;
use App\Platform\Audit\AuditWriter;
use App\Platform\Authorization\AccessContext;
use App\Platform\Database\FormId;
use App\Platform\Http\FieldError;
use App\Platform\Money\Money;
use App\Platform\Tenancy\CurrentSchool;
use Carbon\CarbonImmutable;

/**
 * Records money moved between two of the school's money accounts (design 3.10, 4.4 P15, 5.2 to 5.5; plan F1): bank to
 * bank, cash banked, a petty cash top-up, money back from a float. One transaction: the transfer and its journal
 * (P15). Needs banking.transfer.create (the accountant's). Audited `banking.transfer.recorded`.
 *
 * The form's id first (design 5.3, FormId::replayOrRun): a double submit returns the transfer it recorded, read before
 * any lock and again under them; the same id with other details is refused (`form|banking.transfer.changed`), and so is
 * the id of a transfer voided since (`form|banking.transfer.id_voided`).
 *
 * Then (Concerns\LocksBanking): the balance lock of each petty cash float and cash on hand account it moves, in id
 * order (step 5); both accounts
 * live money accounts of the school, of any kind (`from_account|` / `to_account|banking.transfer.account_invalid`);
 * the day not after today nor before the switch-over date (BooksSetup::assertEntryDay()); a closed month refused
 * (`transferred_on|banking.transfer.period_closed`) unless the accountant asks to post on today's date instead
 * (`$postToday`, design 5.4; Periods::lockOpenOrToday(), step 6). Then a float it leaves, read under its lock
 * (MoneyAccounts::assertHolds()): the transfer lowers its balance at the end of every day from the entry date on, so
 * none of those days may fall below nothing (`amount|banking.transfer.float_overdrawn`; the ruling over plan note M7).
 * Cash on hand it leaves is held to the same rule (`amount|banking.transfer.cash_overdrawn`, naming what can leave:
 * the owner's ruling after full test walk 2, Major 1). A transfer into either, or out of a bank, is not checked. Then
 * the Poster (step 8).
 */
final readonly class RecordTransfer
{
    use LocksBanking;

    public const string AUDIT = 'banking.transfer.recorded';

    /** A transfer day in a closed month, without "post on today's date instead" (design 5.4). */
    public const string PERIOD_CLOSED = 'banking.transfer.period_closed';

    /** A day in no month of the books yet. */
    public const string PERIOD_MISSING = 'banking.transfer.period_missing';

    public function __construct(
        private CurrentSchool $current,
        private BooksSetup $books,
        private MoneyAccounts $accounts,
        private Periods $periods,
        private Poster $poster,
        private AuditWriter $audit,
    ) {}

    public function handle(string $id, string $fromAccountId, string $toAccountId, CarbonImmutable $transferredOn, Money $amount, ?string $reference, string $description, bool $postToday = false): MoneyTransfer
    {
        $this->current->require();
        $userId = AccessContext::require(BankingPermission::TRANSFER)->userId;
        $in = CheckedTransfer::of($id, $fromAccountId, $toAccountId, $transferredOn, $amount, $reference, $description, $postToday);

        return FormId::replayOrRun(MoneyTransfer::query(), $in->id, $in->hash(), fn (): MoneyTransfer => $this->record($in, $userId),
            self::changed(), new FieldError('form', 'banking.transfer.id_invalid'), self::voided());
    }

    private function record(CheckedTransfer $in, string $userId): MoneyTransfer
    {
        $guarded = self::lockCash($this->accounts, [$in->fromAccountId, $in->toAccountId]);
        $existing = FormId::replayed(MoneyTransfer::query(), $in->id, $in->hash(), self::changed(), self::voided());
        if ($existing !== null) {
            return $existing;
        }

        // Any kind of money account, so the kind refusal is never reached: the one error stands for both.
        $from = new FieldError('from_account', 'banking.transfer.account_invalid');
        $this->accounts->assertTakes($in->fromAccountId, null, $from, $from);
        $to = new FieldError('to_account', 'banking.transfer.account_invalid');
        $this->accounts->assertTakes($in->toAccountId, null, $to, $to);
        $this->books->assertEntryDay($in->transferredOn, new FieldError('transferred_on', 'banking.transfer.date_future'), new FieldError('transferred_on', 'banking.transfer.before_switch_over'));
        [$entryDate] = $this->periods->lockOpenOrToday($in->transferredOn, $in->postToday, 'transferred_on', self::PERIOD_CLOSED, self::PERIOD_MISSING);
        if (($guarded[$in->fromAccountId] ?? null) === true) {
            $this->accounts->assertHolds($in->fromAccountId, $entryDate, $in->amount, new FieldError('amount', 'banking.transfer.float_overdrawn'));
        }
        if (($guarded[$in->fromAccountId] ?? null) === false) {
            $available = $this->accounts->canLeave($in->fromAccountId, $entryDate);
            if ($in->amount->compare($available) > 0) {
                throw new FieldError('amount', 'banking.transfer.cash_overdrawn', ['available' => $available->format()]);
            }
        }

        $transfer = new MoneyTransfer([
            'from_account_id' => $in->fromAccountId,
            'to_account_id' => $in->toAccountId,
            'transferred_on' => $in->transferredOn->toDateString(),
            'entry_date' => $entryDate->toDateString(),
            'amount' => $in->amount,
            'reference' => $in->reference,
            'reference_key' => $in->referenceKey,
            'description' => $in->description,
            'recorded_by_user_id' => $userId,
            'recorded_at' => now(),
            'payload_hash' => $in->hash(),
        ]);
        $transfer->id = $in->id;
        $transfer->save();

        $this->poster->post(TransferRecorded::request($transfer->id, $in->fromAccountId, $in->toAccountId, $in->amount, $entryDate, $in->description));
        $this->audit->record(self::AUDIT, $transfer, after: [
            'from_account_id' => $in->fromAccountId, 'to_account_id' => $in->toAccountId, 'amount' => $in->amount->chhetrum,
            'transferred_on' => $in->transferredOn->toDateString(), 'entry_date' => $entryDate->toDateString(), 'reference' => $in->reference,
        ]);

        return $transfer;
    }

    private static function changed(): FieldError
    {
        return new FieldError('form', 'banking.transfer.changed');
    }

    private static function voided(): FieldError
    {
        return new FieldError('form', 'banking.transfer.id_voided');
    }
}
