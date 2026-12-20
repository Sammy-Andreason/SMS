<?php

declare(strict_types=1);

namespace Database\Seeders\Demo;

use App\Modules\Banking\Actions\RecordBankAdjustment;
use App\Modules\Banking\Actions\RecordTransfer;
use App\Modules\Banking\Actions\SwitchBankingOn;
use App\Modules\Banking\AdjustmentDirection;
use App\Modules\Fees\Models\FeePayment;
use App\Modules\Ledger\Actions\ApproveBudget;
use App\Modules\Ledger\Actions\ClosePeriod;
use App\Modules\Ledger\Actions\PostOpeningJournal;
use App\Modules\Ledger\Actions\SaveBudget;
use App\Modules\Ledger\Actions\SaveOpeningFigures;
use App\Modules\Ledger\Actions\SubmitBudget;
use App\Modules\Ledger\Contracts\Side;
use App\Modules\Ledger\Models\FiscalPeriod;
use App\Modules\Ledger\Models\FiscalYear;
use App\Modules\Ledger\Models\LedgerAccount;
use App\Modules\Ledger\Queries\OpeningReads;
use App\Modules\Payables\Actions\ApproveBill;
use App\Modules\Payables\Actions\PayBills;
use App\Modules\Payables\Actions\RecordCashCount;
use App\Modules\Payables\Actions\RecordPettyCashVoucher;
use App\Modules\Payables\Actions\SaveBill;
use App\Modules\Payables\Actions\SaveSupplier;
use App\Modules\Payables\Actions\SubmitBill;
use App\Modules\Payables\Actions\SwitchPayablesOn;
use App\Modules\Payables\BillApprovalTier;
use App\Modules\Payables\BillStatus;
use App\Modules\Payables\Models\Bill;
use App\Modules\Payables\Models\Supplier;
use App\Modules\Payables\PayMethod;
use App\Platform\Identity\Models\User;
use App\Platform\Money\Money;
use App\Platform\Settings\Actions\SaveSetting;
use App\Platform\Tenancy\Models\School;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use LogicException;

/**
 * One demo school's books from its switch-over month to today (accounting plan G6), every row through the real
 * Actions in their own order, as the school's accountant (the principal approves the bills above the limit and the
 * budget; in the pilot, a director those above the principal's limit). Deterministic: fixed amounts by school and month, dates relative to the seed day, nothing random.
 *
 *  - Payables and Banking switched on; five suppliers of the school's own (and, in the pilot, the facilitator).
 *  - The opening figures (every account the old books held, the fee control accounts at what Fees' opening entries
 *    posted, Accumulated surplus balancing) and the opening journal, so the opening check is settled.
 *  - Each month: an electricity and water bill and a stationery bill (below the Nu. 10,000 limit, approved at submit);
 *    a repairs bill every third month, a book order and the audit fee once (above it, approved by the principal). In
 *    the pilot no bill is approved at submit (its limit is nothing, the accountant's answer 16): the principal
 *    approves every bill up to her limit of Nu. 50,000, and the book order, above it, its director. The
 *    month's bills paid on the 20th from Bank of Bhutan, the audit fee by cheque with tax deducted at source; two
 *    petty cash vouchers and the float topped up from the bank on the 25th; a transfer to the second bank every third
 *    month; the cash held at switch-over banked in the first month; bank charges and interest on the 28th; and once a
 *    month has ended, the float and cash on hand counted at its last day, agreeing with the books.
 *  - In the pilot, the enrichment program's payout: 70% of the enrichment fees collected, as an outside facilitator's
 *    bill of today, paid from the program's own bank account.
 *  - A statement a month for each bank, built from the books (DemoStatements), matched and confirmed; the months
 *    before the latest two reconciled and closed in order through ClosePeriod (the cash on hand count agrees, so
 *    no warning is closed over); then the year's budget, submitted and approved. The budget is the school's last write.
 *
 * Anything dated after today is not made, so a seed early in the year holds fewer months.
 */
final class DemoBooks
{
    use ActsAs;

    /** Each school's figures, in ngultrum, and the names of its own suppliers. */
    public const array PROFILES = [
        'demo-pilot-school' => [
            'code' => 'DP',
            // 2500 (invented): the loan from YDF, owed when the books open (the pilot school's accountant, 15 December
            // 2026). The security deposits (2400) open at nothing: they are to be held student by student.
            'opening' => ['1100' => 1_850_000, '1110' => 640_000, '1010' => 12_000, '1020' => 10_000, '1510' => 420_000, '1520' => 260_000, '1590' => -95_000, '2500' => -600_000],
            'suppliers' => [
                'utilities' => ['Valley Power and Water Office', '5220'],
                'stationery' => ['Norzin Stationers', '5120'],
                'repairs' => ['Dragon Repairs and Works', '5230'],
                'books' => ['Kuenga Book House', '5110'],
                'audit' => ['Peak Audit Associates', '5440'],
                // Invented: who the enrichment program's share is paid to (enrichmentPayout()).
                self::FACILITATOR => ['Enrichment program facilitator (demo)', '5140'],
            ],
            'utilities' => [6_200, 137], 'stationery' => [3_400, 90], 'repairs' => 28_500, 'books' => 64_800, 'audit' => [36_000, 720],
            'tea' => [640, 15], 'cleaning' => [1_180, 20], 'transfer' => 150_000, 'charges' => [175, 5], 'interest' => [1_240, 23],
            'unmatched' => [['1100', 0, 95, 'SMS alert charges'], ['1100', 2_350, 0, 'Cash deposit'], ['1110', 3_450, 0, 'Deposit, depositor not named']],
            'budget' => ['4010' => 2_400_000, '4210' => 14_000, '5220' => 85_000, '5120' => 45_000, '5230' => 120_000, '5110' => 70_000, '5440' => 40_000, '5490' => 9_000, '5240' => 16_000, '5460' => 2_500],
            'accountant' => 'Pema Accounts',
            // The pilot school's accountant, 15 December 2026: the principal approves bills up to Nu. 50,000 and a
            // director those above it (pilot plan B1.3). Her answer 16 of 21 December 2026: the principal approves the
            // small bills too, so the limit under which the accountant's own submit approves a bill is nothing here.
            'principal_limit' => 50_000, 'approval_limit' => 0, 'transfer_note' => 'Transfer to the enrichment program account',
        ],
        'second-demo-school' => [
            'code' => 'SD',
            'opening' => ['1100' => 980_000, '1110' => 410_000, '1010' => 8_500, '1020' => 10_000, '1510' => 310_000, '1520' => 145_000, '1590' => -60_000],
            'suppliers' => [
                'utilities' => ['Hilltop Utilities Office', '5220'],
                'stationery' => ['Yangchen Stationery Store', '5120'],
                'repairs' => ['Rinchen Building Repairs', '5230'],
                'books' => ['River Book Corner', '5110'],
                'audit' => ['Summit Audit Partners', '5440'],
            ],
            'utilities' => [4_800, 121], 'stationery' => [2_700, 70], 'repairs' => 22_000, 'books' => 41_500, 'audit' => [30_000, 600],
            'tea' => [520, 12], 'cleaning' => [990, 18], 'transfer' => 100_000, 'charges' => [160, 4], 'interest' => [830, 19],
            'unmatched' => [['1100', 0, 85, 'SMS alert charges'], ['1100', 1_900, 0, 'Cash deposit'], ['1110', 2_780, 0, 'Deposit, depositor not named']],
            'budget' => ['4210' => 10_000, '5220' => 65_000, '5120' => 35_000, '5230' => 90_000, '5110' => 45_000, '5440' => 32_000, '5490' => 7_500, '5240' => 13_000, '5460' => 2_000],
            'accountant' => 'Tashi Accounts',
            'principal_limit' => null, 'approval_limit' => null, 'transfer_note' => 'Transfer to the savings account',
        ],
    ];

    /** The supplier key of the enrichment program's outside facilitator, in the profiles that have one. */
    private const string FACILITATOR = 'enrichment';

    /**
     * The facilitator's share of the enrichment fees collected, in percent; the school keeps the rest for the use of
     * its resources (the pilot school's accountant, 15 December 2026).
     */
    private const int FACILITATOR_SHARE = 70;

    /** The petty cash float (D41). */
    private const int FLOAT = 10_000;

    /**
     * @var array{code: string, opening: array<string, int>, suppliers: array<string, array{string, string}>, utilities: array{int, int}, stationery: array{int, int}, repairs: int, books: int, audit: array{int, int}, tea: array{int, int}, cleaning: array{int, int}, transfer: int, charges: array{int, int}, interest: array{int, int}, unmatched: list<array{string, int, int, string}>, budget: array<string, int>, accountant: string, principal_limit: int|null, approval_limit: int|null, transfer_note: string}
     */
    private array $profile;

    /** @var array<string, string> account code => id */
    private array $accounts = [];

    /** @var array<string, Supplier> */
    private array $suppliers = [];

    private int $float = self::FLOAT;

    private int $cash = 0;

    /** $director approves the bills above the principal's limit, in a school that sets one. */
    public function __construct(private School $school, private User $accountant, private User $principal, private CarbonImmutable $switchOver, private CarbonImmutable $today, private ?User $director = null)
    {
        $this->profile = self::PROFILES[$school->slug] ?? throw new LogicException("No demo books for {$school->slug}.");
    }

    /** The months to close: from the switch-over month to the third last (every month but the latest two). */
    public static function closable(CarbonImmutable $switchOver, CarbonImmutable $today): array
    {
        $months = [];
        for ($month = $switchOver->startOfMonth(); $month->lt($today->startOfMonth()->subMonthsNoOverflow(1)); $month = $month->addMonthNoOverflow()) {
            $months[] = $month;
        }

        return $months;
    }

    /** The books, in the current school, as its accountant; nobody is left signed in. */
    public function seed(): void
    {
        $this->as($this->school, $this->accountant, function (): void {
            app(SwitchPayablesOn::class)->handle();
            app(SwitchBankingOn::class)->handle();
            $this->principalLimit();
            $this->accounts = LedgerAccount::query()->pluck('id', 'code')->all();
            foreach ($this->profile['suppliers'] as $key => [$name, $code]) {
                $this->suppliers[$key] = app(SaveSupplier::class)->handle(null, ['name' => $name, 'payment_terms_days' => 30, 'default_expense_account_id' => $this->account($code)]);
            }
            $this->opening();

            for ($month = $this->switchOver->startOfMonth(), $k = 0; $month->lte($this->today); $month = $month->addMonthNoOverflow(), $k++) {
                $this->month($month, $k);
            }

            $this->enrichmentPayout();

            $closable = self::closable($this->switchOver, $this->today);
            (new DemoStatements($this->profile['unmatched'], $this->accounts, $this->today))->seed($this->switchOver, $closable);
            foreach ($closable as $month) {
                $period = FiscalPeriod::query()->where('starts_on', $month->toDateString())->sole();
                // The cash on hand count at the month's end agrees with the books, so nothing is closed over.
                app(ClosePeriod::class)->handle($period);
            }

            $this->budget();
        });
    }

    /**
     * The old books' trial balance on the switch-over day, typed, and the opening journal posted: the control accounts
     * at what Fees' opening entries posted on them, Accumulated surplus at what leaves Opening balance equity at nothing.
     */
    private function opening(): void
    {
        $figures = [];
        $net = 0;
        foreach (OpeningReads::system() as $accountId => ['debit' => $debit, 'credit' => $credit]) {
            $held = $debit->chhetrum - $credit->chhetrum;
            if ($held !== 0) {
                $figures[] = self::figure($accountId, $held);
            }
        }
        foreach ($this->profile['opening'] as $code => $ngultrum) {
            $figures[] = self::figure($this->account($code), $ngultrum * 100);
            $net += $ngultrum * 100;
        }
        // The opening journal puts what the figures differ by on Opening balance equity: they must differ by minus what
        // Fees' opening entries left on it.
        $figures[] = self::figure($this->account('3100'), -OpeningReads::openingEquity()->chhetrum - $net);
        app(SaveOpeningFigures::class)->handle($figures);
        app(PostOpeningJournal::class)->handle();
        $this->cash = $this->profile['opening']['1010'];
    }

    /** The documents of $month (the $k-th from the switch-over month), each only once its day has come. */
    private function month(CarbonImmutable $month, int $k): void
    {
        $p = $this->profile;
        $ym = $month->format('ym');
        $bills = [];
        $bill = function (string $supplier, int $day, int $ngultrum, string $description) use ($month, $ym, &$bills): void {
            $date = $this->day($month, $day);
            if ($date !== null) {
                $bills[$supplier] = $this->bill($supplier, "{$this->profile['code']}-{$ym}-".strtoupper(substr($supplier, 0, 3)), $date, $ngultrum, $description);
            }
        };

        $bill('utilities', 4, $p['utilities'][0] + $p['utilities'][1] * $k, 'Electricity and water for '.$month->format('F'));
        $bill('stationery', 7, $p['stationery'][0] + $p['stationery'][1] * $k, 'Paper, ink and office stationery');
        if ($k % 3 === 1) {
            $bill('repairs', 9, $p['repairs'], 'Classroom roof and door repairs');
        }
        if ($k === 2) {
            $bill('books', 11, $p['books'], 'Library books and readers');
        }
        if ($k === 5) {
            $bill('audit', 11, $p['audit'][0], 'Audit of last year\'s accounts');
        }
        if ($k === 0 && ($day = $this->day($month, 12)) !== null) {
            $this->transfer('1010', '1100', $day, $this->cash, "DEP-{$p['code']}-{$ym}", 'Cash on hand banked');
            $this->cash = 0;
        }

        $spent = $this->voucher($month, 10, $p['tea'][0] + $p['tea'][1] * $k, 'The school canteen', 'Tea and snacks for the parents\' meeting', '5490')
            + $this->voucher($month, 17, $p['cleaning'][0] + $p['cleaning'][1] * $k, 'The corner general shop', 'Cleaning materials', '5240');

        if (($day = $this->day($month, 20)) !== null) {
            foreach ($bills as $supplier => $made) {
                $audit = $supplier === 'audit';
                app(PayBills::class)->handle(
                    (string) Str::uuid7(), $made->supplier_id, [$made->id => $made->total_amount],
                    $audit ? PayMethod::Cheque : PayMethod::BankTransfer, $this->account('1100'),
                    $audit ? sprintf('CHQ %06d', 104_500 + $k) : "FT-{$p['code']}-{$ym}-".strtoupper(substr($supplier, 0, 3)),
                    $day, Money::ngultrum($audit ? $p['audit'][1] : 0),
                );
            }
        }
        if ($spent > 0 && ($day = $this->day($month, 25)) !== null) {
            $this->transfer('1100', '1020', $day, $spent, "TU-{$p['code']}-{$ym}", 'Petty cash top-up');
            $this->float += $spent;
        }
        if ($k % 3 === 2 && ($day = $this->day($month, 26)) !== null) {
            $this->transfer('1100', '1110', $day, $p['transfer'], "TRF-{$p['code']}-{$ym}", $p['transfer_note']);
        }
        if (($day = $this->day($month, 28)) !== null) {
            app(RecordBankAdjustment::class)->handle((string) Str::uuid7(), $this->account('1100'), $day, AdjustmentDirection::MoneyOut, null,
                Money::ngultrum($p['charges'][0] + $p['charges'][1] * $k), 'Service charges');
            app(RecordBankAdjustment::class)->handle((string) Str::uuid7(), $this->account('1110'), $day, AdjustmentDirection::MoneyIn, null,
                Money::ngultrum($p['interest'][0] + $p['interest'][1] * $k), 'Interest credited');
        }

        // Once the month has ended: the float and the cash on hand counted at its last day.
        $end = $month->endOfMonth()->startOfDay();
        if ($end->lt($this->today)) {
            app(RecordCashCount::class)->handle($this->account('1020'), $end, Money::ngultrum($this->float), 'Counted with the vouchers at the month end');
            app(RecordCashCount::class)->handle($this->account('1010'), $end, Money::ngultrum($this->cash), 'Counted at the month end');
        }
    }

    /**
     * The enrichment program's payout, in a school that has an outside facilitator: FACILITATOR_SHARE percent of the
     * enrichment fees collected so far (every fee payment into the program's own bank account, 1110), to the
     * ngultrum, as the facilitator's bill of today, paid today by bank transfer from that account and charged to
     * Enrichment facilitator payments. Nothing collected, nothing paid.
     */
    private function enrichmentPayout(): void
    {
        if (! isset($this->suppliers[self::FACILITATOR])) {
            return;
        }
        $program = $this->account('1110');
        $collected = Money::sum(FeePayment::query()->where('deposit_account_id', $program)->whereNull('voided_at')->get()->map(fn (FeePayment $payment): Money => $payment->amount));
        $share = (int) round($collected->chhetrum * self::FACILITATOR_SHARE / 100 / 100);
        if ($share <= 0) {
            return;
        }
        $ym = $this->today->format('ym');
        $bill = $this->bill(self::FACILITATOR, "{$this->profile['code']}-{$ym}-ENR", $this->today, $share,
            sprintf('Enrichment program, %d%% of %s collected to %s', self::FACILITATOR_SHARE, $collected->format(), $this->today->format('j F Y')));
        app(PayBills::class)->handle((string) Str::uuid7(), $bill->supplier_id, [$bill->id => $bill->total_amount], PayMethod::BankTransfer, $program,
            "FT-{$this->profile['code']}-{$ym}-ENR", $this->today, Money::zero());
    }

    /**
     * The school's limits for bills, when it sets its own: the principal's limit (pilot plan B1.3), set for the first
     * time by the principal, which BillLimitsGuard allows once a live director may approve above it (DemoSeeder made
     * them first); then the limit under which a bill is approved at submit.
     */
    private function principalLimit(): void
    {
        $limits = array_filter([
            Bill::PRINCIPAL_LIMIT_SETTING => $this->profile['principal_limit'],
            Bill::APPROVAL_LIMIT_SETTING => $this->profile['approval_limit'],
        ], fn (?int $limit): bool => $limit !== null);
        foreach ($limits as $key => $limit) {
            $this->as($this->school, $this->principal, fn () => app(SaveSetting::class)->handle($key, Money::ngultrum($limit)->chhetrum));
        }
        $this->actAs($this->school, $this->accountant);
    }

    /**
     * A supplier's bill with its photo, submitted; one above the limit waits, and the principal approves it, or the
     * director when it is above the principal's limit.
     */
    private function bill(string $supplier, string $number, CarbonImmutable $date, int $ngultrum, string $description): Bill
    {
        [, $code] = $this->profile['suppliers'][$supplier];
        $photo = UploadedFile::fake()->createWithContent("bill-{$number}.pdf", "%PDF-1.4\n% demo bill {$number}\n%%EOF\n");
        $draft = app(SaveBill::class)->handle(null, $this->suppliers[$supplier]->id, $number, $date, $date->addDays(30), $description,
            [['expense_account_id' => $this->account($code), 'description' => $description, 'amount' => Money::ngultrum($ngultrum)]], $photo);
        $bill = app(SubmitBill::class)->handle($draft);
        if ($bill->status === BillStatus::Submitted) {
            $approver = $bill->approval_tier === BillApprovalTier::High ? ($this->director ?? throw new LogicException('A bill above the principal\'s limit, and no director.')) : $this->principal;
            $bill = $this->as($this->school, $approver, fn (): Bill => app(ApproveBill::class)->handle($bill));
            $this->actAs($this->school, $this->accountant);
        }

        return $bill;
    }

    /** A petty cash voucher on day $day of $month, when that day has come; what it spent, in ngultrum. */
    private function voucher(CarbonImmutable $month, int $day, int $ngultrum, string $payee, string $description, string $expense): int
    {
        $date = $this->day($month, $day);
        if ($date === null) {
            return 0;
        }
        app(RecordPettyCashVoucher::class)->handle((string) Str::uuid7(), $this->account('1020'), $date, $payee, $description, $this->account($expense), Money::ngultrum($ngultrum), null);
        $this->float -= $ngultrum;

        return $ngultrum;
    }

    private function transfer(string $from, string $to, CarbonImmutable $day, int $ngultrum, string $reference, string $description): void
    {
        app(RecordTransfer::class)->handle((string) Str::uuid7(), $this->account($from), $this->account($to), $day, Money::ngultrum($ngultrum), $reference, $description);
    }

    /** The year's budget, submitted by the accountant and approved by the principal. */
    private function budget(): void
    {
        $year = FiscalYear::query()->where('starts_on', '<=', $this->today->toDateString())->where('ends_on', '>=', $this->today->toDateString())->sole();
        $lines = [];
        foreach ($this->profile['budget'] as $code => $ngultrum) {
            $lines[] = ['account_id' => $this->account($code), 'fiscal_period_id' => null, 'amount' => Money::ngultrum($ngultrum)];
        }
        $budget = app(SubmitBudget::class)->handle(app(SaveBudget::class)->handle(null, $year->id, 'Budget '.$year->starts_on->format('Y'), $lines));
        $this->as($this->school, $this->principal, fn () => app(ApproveBudget::class)->handle($budget));
        $this->actAs($this->school, $this->accountant);
    }

    /** Day $day of $month, or null when it is after today. */
    private function day(CarbonImmutable $month, int $day): ?CarbonImmutable
    {
        $date = $month->setDay($day);

        return $date->gt($this->today) ? null : $date;
    }

    /** The id of the account with $code (a numeric code read back from an array key is an int). */
    private function account(int|string $code): string
    {
        return $this->accounts[$code] ?? throw new LogicException("No account {$code}.");
    }

    /** @return array{account_id: string, side: Side, amount: Money} */
    private static function figure(string $accountId, int $chhetrum): array
    {
        return ['account_id' => $accountId, 'side' => $chhetrum >= 0 ? Side::Debit : Side::Credit, 'amount' => Money::chhetrum(abs($chhetrum))];
    }
}
