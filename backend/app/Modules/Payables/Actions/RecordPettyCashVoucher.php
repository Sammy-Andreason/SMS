<?php

declare(strict_types=1);

namespace App\Modules\Payables\Actions;

use App\Modules\Ledger\Contracts\AccountFilter;
use App\Modules\Ledger\Contracts\AccountTotals;
use App\Modules\Ledger\Contracts\BooksSetup;
use App\Modules\Ledger\Contracts\ChartAccounts;
use App\Modules\Ledger\Contracts\MoneyAccounts;
use App\Modules\Ledger\Contracts\MoneyKind;
use App\Modules\Ledger\Contracts\Periods;
use App\Modules\Ledger\Contracts\Poster;
use App\Modules\Payables\Actions\Input\CheckedPettyCashVoucher;
use App\Modules\Payables\Models\PettyCashVoucher;
use App\Modules\Payables\PayablesPermission;
use App\Modules\Payables\Posting\PettyCashSpent;
use App\Modules\Payables\Queries\PayablesLocks;
use App\Platform\Audit\AuditWriter;
use App\Platform\Authorization\AccessContext;
use App\Platform\Database\FormId;
use App\Platform\Database\Transactions;
use App\Platform\Files\FileStore;
use App\Platform\Http\FieldError;
use App\Platform\Money\Money;
use App\Platform\Numbering\Numbering;
use App\Platform\Settings\Settings;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\SchoolClock;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;

/**
 * Records money spent from a petty cash float (design 3.9, 4.4 P14, 5.2 to 5.5; D41, D28; plan E4, M7; Review Focus
 * 8): one voucher, in one transaction: the voucher, its receipt's photo when one is given, its number (PC-, gapless per
 * financial year) and its journal (P14). Needs payables.pettycash.spend (the accountant's). Audited
 * `payables.petty_cash.recorded`.
 *
 * The form's id first (design 5.3, FormId): a double submit returns the voucher it recorded, read before any lock and
 * again under the float's lock (the first may have committed while this one waited), so a replay is never refused as
 * overdrawn or over the limit by its own first copy, and stores no second receipt; the same id with other details is
 * refused (`form|payables.petty_cash.changed`), and so is the id of a voucher voided since
 * (`form|payables.petty_cash.id_voided`).
 *
 * Then, under the float's petty cash lock (PayablesLocks::pettyCash, lock order step 5, Concerns\LocksBills): above the
 * school's voucher limit is refused (`amount|payables.petty_cash.over_limit`: it is entered as a bill, D41); the float a
 * live petty cash account (MoneyAccounts::assertTakes()), the account spent on one a bill may be charged to, held FOR
 * SHARE (ChartAccounts::lockPurchaseAccount(); `expense_account_id|payables.petty_cash.expense_invalid`); the spent date
 * not after today nor before the switch-over date; a closed month refused (`spent_on|payables.petty_cash.period_closed`)
 * unless the accountant asks to post on today's date instead (`$postToday`, design 5.4; Periods::lockOpenOrToday(), the
 * one rule, step 6). Then the float's balance, read under the lock (AccountTotals::dailyMovements(), M7): the voucher
 * lowers the float's balance at the end of every day from its entry date on, so it may not take any of those days below
 * nothing (`amount|payables.petty_cash.overdrawn`), today's included; a voucher dated back across a later spend and a
 * later top-up is refused when the float did not hold it on a day between. Then the number (step 7) and the Poster
 * (step 8).
 */
final readonly class RecordPettyCashVoucher
{
    public const string AUDIT = 'payables.petty_cash.recorded';

    /** The petty cash vouchers' counter, per financial year (D28). */
    public const string COUNTER = 'payables.petty_cash';

    /** The voucher number format setting (D28: PC-{FY}-{000000}). */
    public const string FORMAT = 'payables.petty_cash.format';

    /** The most one voucher may spend (D41). */
    public const string LIMIT = 'payables.petty_cash.voucher_limit';

    /** A spent date in a closed month, without "post on today's date instead" (design 5.4). */
    public const string PERIOD_CLOSED = 'payables.petty_cash.period_closed';

    /** A date in no month of the books yet: its financial year is not made. */
    public const string PERIOD_MISSING = 'payables.petty_cash.period_missing';

    public function __construct(
        private CurrentSchool $current,
        private SchoolClock $clock,
        private BooksSetup $books,
        private MoneyAccounts $accounts,
        private ChartAccounts $chart,
        private AccountTotals $totals,
        private Periods $periods,
        private Settings $settings,
        private Numbering $numbering,
        private FileStore $files,
        private Poster $poster,
        private AuditWriter $audit,
    ) {}

    public function handle(string $id, string $accountId, CarbonImmutable $spentOn, string $payee, string $description, string $expenseAccountId, Money $amount, ?UploadedFile $receipt, bool $postToday = false): PettyCashVoucher
    {
        $this->current->require();
        $userId = AccessContext::require(PayablesPermission::PETTY_CASH)->userId;
        $in = CheckedPettyCashVoucher::of($id, $accountId, $spentOn, $payee, $description, $expenseAccountId, $amount, $postToday);

        $voucher = self::same($in);
        if ($voucher !== null) {
            return $voucher;
        }

        try {
            return Transactions::run(fn (): PettyCashVoucher => $this->record($in, $receipt, $userId));
        } catch (QueryException $e) {
            // The id taken meanwhile: the same payload is that voucher; another, or another school's id, is refused.
            return FormId::answer($e, PettyCashVoucher::query(), $in->id, self::sameAs($in), new FieldError('form', 'payables.petty_cash.changed'), new FieldError('form', 'payables.petty_cash.id_invalid')) ?? throw $e;
        }
    }

    private function record(CheckedPettyCashVoucher $in, ?UploadedFile $receipt, string $userId): PettyCashVoucher
    {
        // Step 5: every voucher of this float waits here; what it is checked against is read after.
        PayablesLocks::pettyCash($in->accountId);
        $existing = self::same($in);
        if ($existing !== null) {
            return $existing;
        }

        if ($in->amount->compare($this->settings->money(self::LIMIT)) > 0) {
            throw new FieldError('amount', 'payables.petty_cash.over_limit');
        }
        $this->accounts->assertTakes($in->accountId, MoneyKind::PettyCash,
            new FieldError('petty_cash_account_id', 'payables.petty_cash.account_invalid'), new FieldError('petty_cash_account_id', 'payables.petty_cash.account_kind'));
        if (! $this->chart->lockPostable($in->expenseAccountId, AccountFilter::purchase())) {
            throw new FieldError('expense_account_id', 'payables.petty_cash.expense_invalid');
        }
        $day = $in->spentOn->toDateString();
        if ($day > $this->clock->today()->toDateString()) {
            throw new FieldError('spent_on', 'payables.petty_cash.date_future');
        }
        $switchOver = $this->books->switchOverDate() ?? throw new FieldError('form', 'ledger.books.not_set_up');
        if ($day < $switchOver->toDateString()) {
            throw new FieldError('spent_on', 'payables.petty_cash.before_switch_over');
        }
        // The spent date, or today's when its month is closed and the accountant asked (design 5.4), its month locked
        // open (step 6) before the voucher number (step 7).
        [$entryDate, $year] = $this->periods->lockOpenOrToday($in->spentOn, $in->postToday, 'spent_on', self::PERIOD_CLOSED, self::PERIOD_MISSING);
        // The lowest the float stands at the end of any day from the entry date to today, before this voucher: the
        // voucher lowers every one of those days, so none may fall below nothing (E4 fix I1).
        if ($this->totals->dailyMovements($in->accountId, $entryDate)->lowest()->compare($in->amount) < 0) {
            throw new FieldError('amount', 'payables.petty_cash.overdrawn');
        }
        $voucherNo = $this->numbering->formatted(self::COUNTER, self::FORMAT, $year)->number;

        $voucher = new PettyCashVoucher([
            'petty_cash_account_id' => $in->accountId,
            'voucher_no' => $voucherNo,
            'spent_on' => $day,
            'entry_date' => $entryDate->toDateString(),
            'payee' => $in->payee,
            'description' => $in->description,
            'expense_account_id' => $in->expenseAccountId,
            'amount' => $in->amount,
            'receipt_file_id' => $receipt === null ? null : $this->files->putUpload($receipt, 'payables')->id,
            'recorded_by_user_id' => $userId,
            'recorded_at' => now(),
            'payload_hash' => $in->hash(),
        ]);
        $voucher->id = $in->id;
        $voucher->save();

        $this->poster->post(PettyCashSpent::request($voucher->id, $in->expenseAccountId, $in->accountId, $in->amount, $entryDate,
            (string) __('payables.petty_cash.journal', ['voucher' => $voucherNo, 'description' => $in->description])));
        $this->audit->record(self::AUDIT, $voucher, after: [
            'voucher_no' => $voucherNo, 'petty_cash_account_id' => $in->accountId, 'expense_account_id' => $in->expenseAccountId, 'amount' => $in->amount->chhetrum,
            'payee' => $in->payee, 'spent_on' => $day, 'entry_date' => $entryDate->toDateString(), 'receipt' => $receipt !== null,
        ]);

        return $voucher;
    }

    /**
     * The voucher already recorded under the form's id when its payload hash matches (a double submit); one under the id
     * with another payload is refused (`form|payables.petty_cash.changed`); null when there is none (FormId).
     */
    private static function same(CheckedPettyCashVoucher $in): ?PettyCashVoucher
    {
        return FormId::find(PettyCashVoucher::query(), $in->id, self::sameAs($in), new FieldError('form', 'payables.petty_cash.changed'));
    }

    /**
     * @return Closure(PettyCashVoucher): bool whether a voucher saved under the id is this submission; one voided since
     *                                         is refused (`form|payables.petty_cash.id_voided`), never "recorded" again
     */
    private static function sameAs(CheckedPettyCashVoucher $in): Closure
    {
        $hash = $in->hash();

        return fn (PettyCashVoucher $existing): bool => $existing->voided_at !== null
            ? throw new FieldError('form', 'payables.petty_cash.id_voided')
            : $existing->payload_hash === $hash;
    }
}
