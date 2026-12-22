<?php

declare(strict_types=1);

namespace Tests\Support\Money;

use App\Modules\Banking\Actions\SwitchBankingOn;
use App\Modules\Fees\Actions\CreateFeeCalendar;
use App\Modules\Fees\Actions\PublishSchedule;
use App\Modules\Fees\Actions\ReverseAdjustment;
use App\Modules\Fees\Actions\SetFeePlan;
use App\Modules\Fees\Actions\SwitchFeesOn;
use App\Modules\Fees\Actions\VoidDeposit;
use App\Modules\Fees\Actions\VoidDepositRelease;
use App\Modules\Fees\Actions\VoidPayment;
use App\Modules\Fees\Actions\VoidRefund;
use App\Modules\Fees\AdjustmentKind;
use App\Modules\Fees\DepositReleaseStatus;
use App\Modules\Fees\FeePlan;
use App\Modules\Fees\LeaverChargedThrough;
use App\Modules\Fees\Models\FeeAllocation;
use App\Modules\Fees\Models\FeeCharge;
use App\Modules\Fees\Models\FeeChargeAdjustment;
use App\Modules\Fees\Models\FeeDeposit;
use App\Modules\Fees\Models\FeeDepositRelease;
use App\Modules\Fees\Models\FeeHead;
use App\Modules\Fees\Models\FeePayment;
use App\Modules\Fees\Models\FeePaymentLine;
use App\Modules\Fees\Models\FeeScheduleVersion;
use App\Modules\Fees\Posting\AdvanceApplied;
use App\Modules\Fees\Posting\AllocationReleased;
use App\Modules\Fees\Posting\ChargeIssued;
use App\Modules\Fees\Posting\ConcessionApplied;
use App\Modules\Fees\Posting\DepositKept;
use App\Modules\Fees\Posting\DepositReceived;
use App\Modules\Fees\Posting\DepositRefundPaid;
use App\Modules\Fees\Posting\PaymentRecorded;
use App\Modules\Fees\Posting\PlanDiscountGiven;
use App\Modules\Fees\Posting\RefundPaid;
use App\Modules\Fees\Queries\Outstanding;
use App\Modules\Ledger\Actions\ApplyChartTemplate;
use App\Modules\Ledger\Actions\CreateFiscalYear;
use App\Modules\Ledger\Actions\PostManualJournal;
use App\Modules\Ledger\Actions\SaveJournalDraft;
use App\Modules\Ledger\Contracts\MoneyAccounts;
use App\Modules\Ledger\Contracts\MoneyKind;
use App\Modules\Ledger\Contracts\Side;
use App\Modules\Ledger\Models\FiscalPeriod;
use App\Modules\Payables\Actions\SaveSupplier;
use App\Modules\Payables\BillApprovalTier;
use App\Modules\Payables\Models\Bill;
use App\Modules\Payables\PayablesPermission;
use App\Modules\People\Actions\EnrolStudent;
use App\Modules\People\Models\Enrolment;
use App\Modules\People\Models\Student;
use App\Modules\School\Models\AcademicYear;
use App\Modules\School\Models\SchoolClass;
use App\Modules\School\Models\Section;
use App\Platform\Authorization\Role;
use App\Platform\Http\FieldError;
use App\Platform\Identity\Models\User;
use App\Platform\Money\Money;
use App\Platform\Settings\Actions\SaveSetting;
use App\Platform\Settings\Actions\SwitchModule;
use App\Platform\Settings\Models\SchoolSetting;
use App\Platform\Settings\SchoolModules;
use App\Platform\Settings\Settings;
use App\Platform\Tenancy\Models\School;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use LogicException;
use PHPUnit\Framework\AssertionFailedError;
use Random\Engine\Mt19937;
use Random\Randomizer;
use Tests\Support\ActsInSchool;
use Tests\Support\LedgerChart;
use Throwable;

/**
 * The money property harness (design 10.2): a small school with its 2027 books, and $steps random operations
 * (Operations::all()) applied through the real Actions, each from one generator seeded with $seed, a minute apart on
 * the clock. After every step LedgerChecker checks the books (ledger:verify of the step's month, of the whole school
 * every ten steps and at the end, and the run's own model) and a replay
 * must have changed nothing. A refusal (a FieldError: a closed month, a second close) is a valid outcome; a broken
 * invariant or any other error fails the run with the seed, the step and the trail of steps, so the run can be
 * repeated exactly. Runs inside the test's transaction, on the real database (insert-only and period triggers, and
 * the deferred balance check, which LedgerChecker runs as a commit would).
 */
final class MoneyProperty
{
    /** How many of the last steps a failure message shows. */
    private const int TRAIL = 25;

    /** Every so many steps (and after the last), the whole school is checked, not only the step's month. */
    private const int WHOLE_EVERY = 10;

    /** The petty cash float the run starts with, in ngultrum (E4): a few vouchers' worth, so some are refused as overdrawn. */
    private const int FLOAT = 4_000;

    /** The cash on hand the run starts with, in ngultrum (the cash guard): more than its cash steps pay out between them. */
    private const int CASH = 1_000_000;

    public readonly Randomizer $rng;

    public string $cashAccountId = '';

    public string $bankAccountId = '';

    /** The petty cash float (1020) the petty cash operations spend from (E4). */
    public string $pettyCashAccountId = '';

    /** @var list<FiscalPeriod> January to July 2027, the months the operations post into, close and reopen */
    public array $months = [];

    public ?Step $last = null;

    /** @var array<string, int> the journals the books should hold, as "source type, source id, event" => 1 (property 5) */
    public array $expectedJournals = [];

    /** @var list<Enrolment> the real school's enrolments, which the fee operations generate dues for */
    public array $enrolments = [];

    /** The enrolment settle() never settles, so that, back, it has months away to settle (Operations::settleAway()). */
    public Enrolment $awayStudent;

    /** The day dues are next generated as of: it only moves forward, from the fees start month to today. */
    public CarbonImmutable $duesDate;

    /** @var array<string, true> the charges the run has seen made, by id */
    public array $charges = [];

    /** @var array<string, true> the payments the run has seen recorded, by id */
    public array $payments = [];

    /** @var array<string, true> the allocations of advance applied after receipt (P8) the run has seen, by id */
    public array $applied = [];

    /** @var array<string, true> the security deposits the run has seen recorded, by id (pilot plan B2.2a) */
    public array $deposits = [];

    /** @var array<string, true> the releases of security deposits the run has asked for, by id (pilot plan B2.4b) */
    public array $depositReleases = [];

    /** @var array<string, true> the refunds the run has asked for, by id */
    public array $refunds = [];

    /** @var array<string, string> the manual journals posted and not yet reversed: journal id => its draft's id */
    public array $manualJournals = [];

    /** @var array<string, string> the opening journals posted and not yet reversed (L4): journal id => its opening entry's id */
    public array $openingJournals = [];

    /** @var array<string, true> the lists of outstanding items at switch-over recorded and not yet voided (I-3), by id */
    public array $outstandingLists = [];

    /** @var list<string> the suppliers the payables operations write bills for (E2a) */
    public array $suppliers = [];

    /** @var array<string, true> the bills the run has added, by id */
    public array $bills = [];

    /** @var array<string, true> the bill payments the run has recorded, by id (E3) */
    public array $billPayments = [];

    /** @var array<string, true> the petty cash vouchers the run has recorded, by id (E4) */
    public array $pettyCashVouchers = [];

    /** @var array<string, true> the transfers the run has recorded, by id (F1) */
    public array $transfers = [];

    /** @var array<string, true> the bank adjustments the run has recorded, by id (F1) */
    public array $bankAdjustments = [];

    /** @var array<string, true> the charge adjustments the run has seen (concessions, cancellations, write-offs, reversals), by id */
    public array $adjustments = [];

    /**
     * What the run did that the property test asks for at least once across the fixed seeds, by name: concession
     * adjustments written with charges, payments for siblings, payments that left money in advance, advance applied
     * after receipt (P8; and how much of it the apply advance operation made itself), payments posted on today's date
     * for a closed month (D19).
     *
     * @var array<string, int>
     */
    public array $counts = [
        'concession adjustments' => 0,
        'sibling payments' => 0,
        'payments with advance' => 0,
        'advance applied' => 0,
        'advance applied alone' => 0,
        'payments posted on today' => 0,
        'payments voided' => 0,
        'voids reversing a P8' => 0,
        'voids reversing a P9' => 0,
        'cancellations' => 0,
        'cancellations releasing' => 0,
        'concessions reversed' => 0,
        'concessions written again' => 0,
        'cancellations by month' => 0,
        'released money put back' => 0,
        'write-offs' => 0,
        'refunds paid' => 0,
        'refunds paid in cash' => 0,
        'paid refunds voided' => 0,
        'opening arrears' => 0,
        'opening credits' => 0,
        'deposits' => 0,
        'deposits on a fee payment\'s transfer' => 0,
        'deposits voided' => 0,
        'opening deposits' => 0,
        'deposit releases approved' => 0,
        'deposit releases with damages' => 0,
        'deposit releases with fees' => 0,
        'deposit releases rejected' => 0,
        'deposit releases paid' => 0,
        'deposit releases paid in cash' => 0,
        'deposit releases voided' => 0,
        'paid deposit releases voided' => 0,
        'opening charges cancelled' => 0,
        'returns in the month left' => 0,
        'returns the month after' => 0,
        'returns later' => 0,
        'schedules published' => 0,
        'plans set' => 0,
        'plans set for two' => 0,
        'quarterly plans set' => 0,
        'plan discounts given' => 0,
        'plan discounts taken back' => 0,
        'in-time money moved back for a discount' => 0,
        'plan discounts given after a void or release' => 0,
        'leavers settled under the half-year rule' => 0,
        'plan discounts kept by a half-year leaver' => 0,
        'split instalments issued' => 0,
        'bills at the limit' => 0,
        'bills approved on submit' => 0,
        'bills sent to the principal' => 0,
        'bills sent to a director' => 0,
        'bills posted on today' => 0,
        'openings settled at the close' => 0,
        'approved bills voided' => 0,
        'opening bills voided' => 0,
        'bills withdrawn' => 0,
        'opening bills' => 0,
        'opening bills confirmed' => 0,
        'bill payments of one bill' => 0,
        'bill payments of several bills' => 0,
        'bill part payments' => 0,
        'bill payments with tax deducted' => 0,
        'bill payments in cash' => 0,
        'bill payments by cheque' => 0,
        'bill payments posted on today' => 0,
        'bill payments voided' => 0,
        'bill payment voids reversed on today' => 0,
        'petty cash vouchers' => 0,
        'petty cash vouchers posted on today' => 0,
        'petty cash vouchers voided' => 0,
        'petty cash voids reversed on today' => 0,
        'petty cash top-ups' => 0,
        'transfers out of petty cash' => 0,
        'transfers out of cash on hand' => 0,
        'bank charges' => 0,
        'bank interest' => 0,
        'bank adjustments posted on today' => 0,
        'bills approved' => 0,
        'transfers' => 0,
        'bank adjustments' => 0,
        'manual journals reversed' => 0,
        'months closed' => 0,
        'months reopened' => 0,
        'month closes tried' => 0,
        'closes blocked by the opening' => 0,
        'closes blocked by an earlier month open' => 0,
        'closes blocked by another check' => 0,
        'closes refused as not ended' => 0,
        'opening settles given up' => 0,
    ];

    /** @var array<string, array<string, true>> schedule lines seen per enrolment, instalment and head (the split count) */
    private array $instalmentLines = [];

    public RunSubledger $subledger;

    /** The run's own record of what each supplier is owed (phase E review I6 b), tied after every step. */
    public RunPayables $payables;

    private School $school;

    private User $accountant;

    private User $principal;

    /** A staff member whose role (the school's own) holds only payables.bill.approve_high (pilot plan B1.1). */
    private User $director;

    private function __construct(public readonly int $seed)
    {
        $this->rng = new Randomizer(new Mt19937($seed));
    }

    /**
     * Runs $steps random steps from $seed; throws an AssertionFailedError naming the seed on a broken invariant or an
     * unexpected refusal. Returns what the steps did: how many were taken (an operation with nothing to do takes
     * none), done and refused, how many of each operation were done, and how many charges dues generation made and
     * how many concession adjustments came with them.
     *
     * @return array{taken: int, done: int, refused: int, doneBy: array<string, int>, charges: int, counts: array<string, int>}
     */
    public static function run(int $seed, int $steps): array
    {
        $run = new self($seed);
        // Nothing the run makes may depend on the machine's day or on what ran before it in this process (Z1: seed 6
        // took another path after the demo seed): the clock is frozen before the school is made, and the factories'
        // made-up values (names, a claim's guardian) come from the seed.
        Carbon::setTestNow(CarbonImmutable::parse('2027-01-01 09:00', 'Asia/Thimphu'));
        fake()->seed($seed);

        try {
            $run->setUp();

            return $run->steps($steps);
        } finally {
            Carbon::setTestNow();
            mt_srand();
        }
    }

    private function setUp(): void
    {
        $this->school = School::factory()->create();
        $this->accountant = ActsInSchool::userWithRole($this->school, Role::Accountant);
        $this->principal = ActsInSchool::userWithRole($this->school, Role::Principal);
        $this->director = ActsInSchool::userWithCustomRole($this->school, [PayablesPermission::BILL_APPROVE_HIGH]);
        ActsInSchool::as($this->school);
        app(ApplyChartTemplate::class)->handle();
        app(CreateFiscalYear::class)->handle(CarbonImmutable::parse('2027-01-01'));
        LedgerChart::switchOverOn('2027-01-01');

        $this->months = array_values(FiscalPeriod::query()->where('starts_on', '<=', '2027-07-01')->orderBy('starts_on')->get()->all());
        $this->cashAccountId = app(MoneyAccounts::class)->list(MoneyKind::Cash)[0]->id ?? throw new LogicException('The chart has no cash account.');
        $this->bankAccountId = app(MoneyAccounts::class)->list(MoneyKind::Bank)[0]->id ?? throw new LogicException('The chart has no bank account.');
        $this->pettyCashAccountId = app(MoneyAccounts::class)->list(MoneyKind::PettyCash)[0]->id ?? throw new LogicException('The chart has no petty cash account.');
        $this->subledger = RunSubledger::install();
        $this->payables = RunPayables::install();

        $this->setUpFees();
        $this->setUpPayables();
        $this->setUpBanking();

        // Mid-July in Thimphu: today is in the last month the operations use.
        Carbon::setTestNow(CarbonImmutable::parse('2027-07-15 09:00', 'Asia/Thimphu'));
    }

    /**
     * The real school's fee side (Phase B review I6): the 2027 year (February to mid-December) with class V and
     * section V-A, three students enrolled from February, fees switched on from February 2027 with the template's
     * heads, the year's default fee calendar and the first schedule published (tuition at Nu. 14,000 a month, the
     * admission and development fees too), so the fee operations drive the real Actions.
     */
    private function setUpFees(): void
    {
        // The setup's own clock: the start page and the schedule are worked in February.
        Carbon::setTestNow(CarbonImmutable::parse('2027-02-01 09:00', 'Asia/Thimphu'));
        $this->signInAccountant();
        $year = AcademicYear::factory()->current()->create(['name' => '2027', 'starts_on' => '2027-02-01', 'ends_on' => '2027-12-15']);
        $section = Section::factory()->create(['academic_year_id' => $year->id, 'class_id' => SchoolClass::factory()->create(['name' => 'V', 'position' => 7])->id, 'name' => 'A']);
        app(SwitchFeesOn::class)->handle(CarbonImmutable::parse('2027-02-01'));
        app(SwitchModule::class)->switchOnAtSetup('ledger');
        app(SwitchModule::class)->switchOnAtSetup('fees');
        if (app(SchoolModules::class)->row('fees') === null) {
            throw new LogicException('Fees did not switch on in the property school.');
        }
        app(CreateFeeCalendar::class)->handle($year, null);
        $draft = FeeScheduleVersion::query()->where('academic_year_id', $year->id)->with(['lines', 'terms'])->sole();
        $lines = array_map(fn (array $line): array => ['head_id' => $line['head_id'], 'class_id' => $line['class_id'], 'amount' => $line['amount']], $draft->priceLines());
        foreach (['ADM' => 5_000, 'DEV' => 3_000] as $code => $ngultrum) {
            $lines[] = ['head_id' => FeeHead::query()->where('code', $code)->sole()->id, 'class_id' => null, 'amount' => Money::ngultrum($ngultrum)];
        }
        // Pay-by days on an even seed (pilot plan F2.2): the longer plans' discounts are then earned by paying in time,
        // not taken at issue. By the seed's parity, so the setup draws nothing from the generator.
        [$rates, $payBy] = $this->seed % 2 === 0
            ? [[...$draft->rates(), 'quarterly' => '0.02', 'half_yearly' => '0.05', 'annual' => '0.05'], ['quarterly' => 15, 'half_yearly' => 30, 'annual' => 30]]
            : [$draft->rates(), []];
        app(PublishSchedule::class)->handle($draft, CarbonImmutable::parse('2027-02-01'), $lines, $rates, $payBy);
        // Pilot plan F3.1: on a seed a multiple of six (even, so with discounts to earn) a leaver is charged through the
        // half-year they leave in, and generation and settling follow it. By the seed, so the setup draws nothing.
        if ($this->seed % 6 === 0) {
            app(SaveSetting::class)->handle(LeaverChargedThrough::SETTING, LeaverChargedThrough::HalfYear->value);
        }

        foreach (['Pema', 'Karma', 'Dawa'] as $first) {
            $student = Student::factory()->create(['first_name' => $first, 'last_name' => 'Dorji']);
            $this->enrolments[] = app(EnrolStudent::class)->handle($student, $section, CarbonImmutable::parse('2027-02-01'));
            $this->subledger->owed[$student->id] = 0;
        }
        // Dawa pays half-yearly (C10a fix round 1, review M3): charges of several months, which may be cancelled by
        // month. Setting the plan charges the first half-year at once (SetFeePlan's own run), recorded here.
        $this->awayStudent = $this->enrolments[1] ?? throw new LogicException('No second enrolment.');
        $dawa = $this->enrolments[2] ?? throw new LogicException('No third enrolment.');
        app(SetFeePlan::class)->handle($dawa, FeePlan::HalfYearly, CarbonImmutable::parse('2027-02-01'));
        $this->generated($dawa);
        // On an even seed Pema pays the year at once (pilot plan F2.2): a second offer to earn, the year's tuition.
        if ($this->seed % 2 === 0) {
            $pema = $this->enrolments[0] ?? throw new LogicException('No first enrolment.');
            app(SetFeePlan::class)->handle($pema, FeePlan::Annual, CarbonImmutable::parse('2027-02-01'));
            $this->generated($pema);
        }
        $this->duesDate = CarbonImmutable::parse('2027-02-01');
    }

    /**
     * Payables switched on (E2a), with two suppliers the bill operations pick from; worked in February, as the fees. The
     * principal's limit of bills (pilot plan B1.1, R44) is three times the approval limit, written by nobody signed in (so
     * no maker ever last changed it): a bill above it, or an opening bill, waits for the director instead. The
     * petty cash float (E4) holds FLOAT from the switch-over date: a manual journal from the bank, never reversed by the
     * run, since the checker holds the float at or above nothing and only what is guarded may spend from it (vouchers, and
     * from F1 transfers out of it and the voids of top-ups, refused when they would overdraw it).
     */
    private function setUpPayables(): void
    {
        Auth::guard('web')->forgetUser();
        $limit = app(Settings::class)->money(Bill::APPROVAL_LIMIT_SETTING);
        SchoolSetting::query()->create(['key' => Bill::PRINCIPAL_LIMIT_SETTING, 'value' => $limit->chhetrum * 3]);
        $this->signInAccountant();
        app(SwitchModule::class)->switchOnAtSetup('payables');
        foreach (['Druk Stationers' => 0, 'Tashi Hardware' => 30] as $name => $terms) {
            $this->suppliers[] = app(SaveSupplier::class)->handle(null, ['name' => $name, 'payment_terms_days' => $terms])->id;
        }
        $draft = app(SaveJournalDraft::class)->handle(null, CarbonImmutable::parse('2027-01-01'), 'Petty cash float', [
            ['account_id' => $this->pettyCashAccountId, 'side' => Side::Debit, 'amount' => Money::ngultrum(self::FLOAT), 'party' => null, 'memo' => null],
            ['account_id' => $this->bankAccountId, 'side' => Side::Credit, 'amount' => Money::ngultrum(self::FLOAT), 'party' => null, 'memo' => null],
        ], null);
        app(PostManualJournal::class)->handle($draft);
        $this->expectedJournals[PostManualJournal::SOURCE_TYPE." {$draft->id} ".PostManualJournal::EVENT] = 1;
        // Cash in the safe from the first day (the cash guard, full test fix round: money does not leave cash on hand
        // beyond what it holds), enough that the run's cash refunds, cash bill payments and cash banked mostly go
        // through as they did before the guard; one refused for want of cash is a valid refusal of its step.
        $cash = app(SaveJournalDraft::class)->handle(null, CarbonImmutable::parse('2027-01-01'), 'Cash drawn for the safe', [
            ['account_id' => $this->cashAccountId, 'side' => Side::Debit, 'amount' => Money::ngultrum(self::CASH), 'party' => null, 'memo' => null],
            ['account_id' => $this->bankAccountId, 'side' => Side::Credit, 'amount' => Money::ngultrum(self::CASH), 'party' => null, 'memo' => null],
        ], null);
        app(PostManualJournal::class)->handle($cash);
        $this->expectedJournals[PostManualJournal::SOURCE_TYPE." {$cash->id} ".PostManualJournal::EVENT] = 1;
    }

    /** Banking switched on (F1) by the accountant, in February as the rest, with the bank's details row. */
    private function setUpBanking(): void
    {
        $this->signInAccountant();
        app(SwitchBankingOn::class)->handle();
    }

    /** @return array{taken: int, done: int, refused: int, doneBy: array<string, int>, charges: int, counts: array<string, int>} */
    private function steps(int $steps): array
    {
        $summary = ['taken' => 0, 'done' => 0, 'refused' => 0, 'doneBy' => [], 'charges' => 0, 'counts' => []];
        $modules = Operations::byModule();
        $trail = [];

        for ($number = 1; $number <= $steps; $number++) {
            Carbon::setTestNow(now()->addMinute());
            $step = $this->nextStep($modules);
            if ($step === null) {
                continue;
            }

            $before = $step->isReplay ? self::fingerprint() : null;
            $summary['taken']++;
            try {
                ($step->apply)();
                $outcome = 'done';
                $summary['done']++;
                $summary['doneBy'][$step->operation] = ($summary['doneBy'][$step->operation] ?? 0) + 1;
            } catch (FieldError $refused) {
                $outcome = "refused ({$refused->field}|{$refused->messageKey})";
                $summary['refused']++;
                if (! in_array("{$refused->field}|{$refused->messageKey}", $step->refusals, true)) {
                    $this->fail($number, $trail, $step, ["An unexpected refusal: {$refused->field}|{$refused->messageKey}."]);
                }
            } catch (Throwable $e) {
                $this->fail($number, $trail, $step, [$e::class.': '.$e->getMessage()]);
            }

            $problems = LedgerChecker::problems($this, $number % self::WHOLE_EVERY === 0 ? null : $step->month);
            if ($before !== null && self::fingerprint() !== $before) {
                $problems[] = 'Replaying the previous operation changed the books.';
            }
            if ($problems !== []) {
                $this->fail($number, $trail, $step, $problems);
            }

            $trail[] = "#{$number} {$step->description}: {$outcome}";
            if (! $step->isReplay) {
                $this->last = $step;
            }
        }

        $problems = LedgerChecker::problems($this);
        if ($problems !== []) {
            throw new AssertionFailedError(implode("\n", ["The money property failed with seed {$this->seed} after the last step:", ...$problems, ...array_slice($trail, -self::TRAIL)]));
        }

        $summary['charges'] = count($this->charges);
        $summary['counts'] = $this->counts;

        return $summary;
    }

    /**
     * The next step: a module drawn by its share (Operations::SHARES, review I6 d), then one of its operations by their
     * weights; null when the operation finds nothing to do, or the draw falls in a module with no operations yet (its
     * share held back).
     *
     * @param  array<string, list<Operation>>  $modules
     */
    private function nextStep(array $modules): ?Step
    {
        $roll = $this->rng->getInt(1, array_sum(Operations::SHARES));
        foreach (Operations::SHARES as $module => $share) {
            $roll -= $share;
            if ($roll <= 0) {
                $operations = $modules[$module] ?? [];
                if ($operations === []) {
                    return null;
                }
                $pick = $this->rng->getInt(1, array_sum(array_map(fn (Operation $operation): int => $operation->weight, $operations)));
                foreach ($operations as $operation) {
                    $pick -= $operation->weight;
                    if ($pick <= 0) {
                        return ($operation->next)($this);
                    }
                }
            }
        }

        throw new LogicException('No operation was picked.');
    }

    /**
     * @param  list<string>  $trail
     * @param  list<string>  $problems
     */
    private function fail(int $number, array $trail, Step $step, array $problems): never
    {
        throw new AssertionFailedError(implode("\n", [
            "The money property failed with seed {$this->seed} at step {$number}, {$step->description}:",
            ...array_map(fn (string $problem): string => "  - {$problem}", $problems),
            'The steps before it:',
            ...array_slice($trail, -self::TRAIL),
        ]));
    }

    /**
     * Whether this run picked its tests ($argv holds a `--filter`, or $mutating names the file a mutant's run mutates,
     * which filters to the tests that cover it), so the batch check may see only part of the batch and skips (Phase E
     * re-review m5). Any other run must have run every seed in this process: a partial batch there fails, so a change
     * of order or distribution cannot turn the check into a silent skip.
     *
     * @param  list<string>  $argv
     */
    public static function picksTests(array $argv, ?string $mutating): bool
    {
        if ($mutating !== null && $mutating !== '') {
            return true;
        }

        return array_any($argv, fn (string $argument): bool => $argument === '--filter' || str_starts_with($argument, '--filter='));
    }

    /**
     * What the books hold: every journal and line, every month's status and events, every charge and adjustment, every
     * payment, allocation and refund, and the schedule's versions, lines and terms and the plan rows.
     */
    public static function fingerprint(): string
    {
        return md5((string) json_encode([
            DB::select('select id, journal_no from journals order by id'),
            DB::select('select id from journal_lines order by id'),
            DB::select('select id, status from fiscal_periods order by id'),
            DB::select('select id from ledger_period_events order by id'),
            DB::select('select counter_key, scope, next_value from document_counters order by counter_key, scope'),
            DB::select('select id from fee_charges order by id'),
            DB::select('select id from fee_charge_adjustments order by id'),
            DB::select('select id, status from fee_adjustment_requests order by id'),
            DB::select('select id, receipt_no, voided_at from fee_payments order by id'),
            DB::select('select id from fee_payment_lines order by id'),
            DB::select('select id from fee_allocations order by id'),
            DB::select('select id, status, voucher_no from fee_refunds order by id'),
            // The schedule and the plans (C16 review I2): publishing and setting a plan post nothing of their own.
            DB::select('select id, status, effective_from from fee_schedule_versions order by id'),
            DB::select('select id, fee_head_id, class_id, amount from fee_schedule_lines order by id'),
            DB::select('select id, plan, discount_rate from fee_schedule_plan_terms order by id'),
            DB::select('select id, plan, effective_from from fee_enrolment_plans order by id'),
            // The manual journal drafts (L3): a replayed post makes no second draft.
            DB::select('select id, status from journal_drafts order by id'),
            // The opening figures and entries (L4): a replayed post saves the same figures and makes no second entry.
            DB::select('select id, account_id, debit_amount, credit_amount from ledger_opening_figures order by id'),
            DB::select('select id from ledger_opening_entries order by id'),
            // The outstanding items at switch-over (I-3): a replayed list records nothing again, a replayed void voids nothing again.
            DB::select('select id, voided_at from ledger_outstanding_lists order by id'),
            DB::select('select id from ledger_outstanding_items order by id'),
            // The bills (E2a): a replayed add makes no second bill, and a replayed decision decides nothing again.
            DB::select('select id, status, entry_date, confirmed_at from bills order by id'),
            DB::select('select id, amount from bill_lines order by id'),
            // The bill payments (E3): a replayed payment records nothing again, a replayed void voids nothing again.
            DB::select('select id, voucher_no, voided_at from bill_payments order by id'),
            DB::select('select id from bill_payment_allocations order by id'),
            // The petty cash vouchers and counts (E4): a replayed voucher records nothing again, a replayed void voids nothing again.
            DB::select('select id, voucher_no, voided_at from petty_cash_vouchers order by id'),
            DB::select('select id from cash_counts order by id'),
            // Banking (F1): a replayed transfer or adjustment records nothing again, a replayed void voids nothing again.
            DB::select('select id, voided_at from money_transfers order by id'),
            DB::select('select id, voided_at from bank_adjustments order by id'),
            DB::select('select id from bank_accounts order by id'),
            // The security deposits and their releases (pilot plan B2.2a, B2.4b, B2.5): a replayed paid or void changes nothing again.
            DB::select('select id, voided_at from fee_deposits order by id'),
            DB::select('select id, status, refund_no, voided_at from fee_deposit_releases order by id'),
        ]));
    }

    /**
     * One of $values, by the run's generator.
     *
     * @template T
     *
     * @param  list<T>  $values
     * @return T
     */
    public function pick(array $values): mixed
    {
        return $values[$this->rng->getInt(0, count($values) - 1)];
    }

    /** The run's month that $date lies in. */
    public function monthOf(CarbonImmutable $date): FiscalPeriod
    {
        foreach ($this->months as $month) {
            if ($month->starts_on->lte($date) && $month->ends_on->gte($date)) {
                return $month;
            }
        }

        throw new LogicException("{$date->toDateString()} is in none of the run's months.");
    }

    /** A date in one of the run's months. */
    public function date(): CarbonImmutable
    {
        return $this->pick($this->months)->starts_on->addDays($this->rng->getInt(0, 27));
    }

    /**
     * Records the charges dues generation made for $enrolment, as the books should hold them: each its P1 journal,
     * and its amount owed by its student (again, when replayed: then nothing is new).
     */
    public function generated(Enrolment $enrolment): void
    {
        foreach (FeeCharge::query()->where('enrolment_id', $enrolment->id)->orderBy('id')->get() as $charge) {
            if (isset($this->charges[$charge->id])) {
                continue;
            }
            $this->charges[$charge->id] = true;
            $this->expectedJournals[ChargeIssued::SOURCE_TYPE." {$charge->id} ".ChargeIssued::EVENT] = 1;
            $this->subledger->owed[$charge->student_id] = ($this->subledger->owed[$charge->student_id] ?? 0) + $charge->amount->chhetrum;
            // A split instalment (re-review R3): an instalment and head of the enrolment charged from a second schedule
            // line (a price or plan rate that changed inside the instalment), counted once, when the second line is seen.
            if ($charge->fee_plan_instalment_id !== null && $charge->fee_schedule_line_id !== null) {
                $pair = "{$charge->enrolment_id}|{$charge->fee_plan_instalment_id}|{$charge->fee_head_id}";
                $lines = $this->instalmentLines[$pair] ?? [];
                $this->counts['split instalments issued'] += count($lines) === 1 && ! isset($lines[$charge->fee_schedule_line_id]) ? 1 : 0;
                $this->instalmentLines[$pair][$charge->fee_schedule_line_id] = true;
            }
            // The concessions written with it (C6), each its P3 journal, off what the student owes (a plan discount the
            // dues run's advance earned is discounts()'s).
            foreach (FeeChargeAdjustment::query()->where('fee_charge_id', $charge->id)->where('kind', '!=', AdjustmentKind::PlanDiscount)->get() as $adjustment) {
                $this->adjustments[$adjustment->id] = true;
                $this->expectedJournals[ConcessionApplied::SOURCE_TYPE." {$adjustment->id} ".ConcessionApplied::EVENT] = 1;
                $this->subledger->owed[$charge->student_id] -= $adjustment->amount->chhetrum;
                $this->counts['concession adjustments']++;
            }
        }
        $this->recordApplied();
    }

    /**
     * Records the advance applied after receipt that the run has not seen yet (C7b: dues generation and ApplyAdvance
     * make it): each allocation its P8 journal, off what its student owes (again, when replayed: nothing is new).
     */
    public function recordApplied(): void
    {
        // Releasing rows (a void's, ReleaseAllocation's) are not advance applied.
        foreach (FeeAllocation::query()->where('at_receipt', false)->whereNull('releases_allocation_id')->whereNotIn('id', array_keys($this->applied))->with('line:id,student_id')->get() as $allocation) {
            $this->applied[$allocation->id] = true;
            $this->counts['advance applied']++;
            $this->expectedJournals[AdvanceApplied::SOURCE_TYPE." {$allocation->id} ".AdvanceApplied::EVENT] = 1;
            $this->subledger->owed[$allocation->line->student_id] -= $allocation->amount->chhetrum;
        }
        $this->discounts();
    }

    /**
     * Records the plan discounts given and taken back that the run has not seen yet (pilot plan F2.2, F2.3: a payment
     * or an advance pass earns them, a void, a release, a cancellation or a write-off takes them back, and a void or a
     * release of late money may give one, SettlePlanDiscount): a given one its P23 journal, off what its student owes;
     * one taken back its P23 reversed (`reversed`), owed again. $afterUndo marks the void or release that may give one after a
     * void or release, for its count.
     */
    public function discounts(bool $afterUndo = false): void
    {
        foreach (FeeChargeAdjustment::query()->where('kind', AdjustmentKind::PlanDiscount)->whereNotIn('id', array_keys($this->adjustments))->with('charge:id,student_id')->orderBy('id')->get() as $adjustment) {
            $this->adjustments[$adjustment->id] = true;
            if ($adjustment->reverses_adjustment_id !== null) {
                $this->expectedJournals[PlanDiscountGiven::SOURCE_TYPE." {$adjustment->reverses_adjustment_id} ".ReverseAdjustment::EVENT] = 1;
                $this->subledger->owed[$adjustment->charge->student_id] += $adjustment->amount->chhetrum;
                $this->counts['plan discounts taken back']++;

                continue;
            }
            $this->expectedJournals[PlanDiscountGiven::SOURCE_TYPE." {$adjustment->id} ".PlanDiscountGiven::EVENT] = 1;
            $this->subledger->owed[$adjustment->charge->student_id] -= $adjustment->amount->chhetrum;
            $this->counts['plan discounts given']++;
            $this->counts['plan discounts given after a void or release'] += $afterUndo ? 1 : 0;
        }
    }

    /**
     * Records a payment (again, when replayed: then nothing is new): its P6 journal, and what it settled at receipt
     * off what each of its students owes (the rest is their advance, which Fees' own check ties).
     */
    public function paid(FeePayment $payment): void
    {
        if (isset($this->payments[$payment->id])) {
            return;
        }
        $this->payments[$payment->id] = true;
        $this->expectedJournals[PaymentRecorded::SOURCE_TYPE." {$payment->id} ".PaymentRecorded::EVENT] = 1;
        $allocated = 0;
        foreach (FeeAllocation::query()->whereIn('fee_payment_line_id', $payment->lines()->select('id'))->where('at_receipt', true)->with('line:id,student_id')->get() as $allocation) {
            $this->subledger->owed[$allocation->line->student_id] -= $allocation->amount->chhetrum;
            $allocated += $allocation->amount->chhetrum;
        }
        $this->counts['sibling payments'] += $payment->lines()->count() > 1 ? 1 : 0;
        $this->counts['payments with advance'] += $allocated < $payment->amount->chhetrum ? 1 : 0;
        $this->counts['payments posted on today'] += $payment->entry_date->equalTo($payment->received_on) ? 0 : 1;
        $this->discounts();
    }

    /**
     * Records a security deposit taken (again, when replayed: then nothing is new): its P24 journal, and what the
     * student holds (the run's own record, tied to Security deposits held by RunSubledger).
     */
    public function deposited(FeeDeposit $deposit): void
    {
        if (isset($this->deposits[$deposit->id])) {
            return;
        }
        $this->deposits[$deposit->id] = true;
        $this->expectedJournals[DepositReceived::SOURCE_TYPE." {$deposit->id} ".DepositReceived::EVENT] = 1;
        $this->subledger->held[$deposit->student_id] = ($this->subledger->held[$deposit->student_id] ?? 0) + $deposit->amount->chhetrum;
        $this->counts['deposits']++;
        $this->counts['deposits on a fee payment\'s transfer'] += $deposit->same_transfer ? 1 : 0;
    }

    /** Records a security deposit voided (pilot plan B2.2b): its P24 reversed, and what the student holds less it. */
    public function depositVoided(FeeDeposit $deposit): void
    {
        $this->expectedJournals[DepositReceived::SOURCE_TYPE." {$deposit->id} ".VoidDeposit::EVENT] = 1;
        $this->subledger->held[$deposit->student_id] -= $deposit->amount->chhetrum;
        $this->counts['deposits voided']++;
    }

    /**
     * Records a release of a security deposit approved (pilot plan B2.4b): what the student holds less its damages and
     * fees parts (its refund stays held until paid, B2.5); its P21 when it kept a part for damages; and its fees part's
     * payment from the deposit, its P22 under the payment's own key, and the advance that paid the oldest charges at
     * once (P8, by recordApplied()). The payment joins the run's payments (a void of it is refused, R20).
     */
    public function depositReleaseApproved(FeeDepositRelease $release): void
    {
        $this->subledger->held[$release->student_id] -= $release->damages_amount->chhetrum + $release->fees_amount->chhetrum;
        $this->counts['deposit releases approved']++;
        if ($release->damages_amount->isPositive()) {
            $this->expectedJournals[DepositKept::SOURCE_TYPE." {$release->id} ".DepositKept::EVENT] = 1;
            $this->counts['deposit releases with damages']++;
        }
        if ($release->fee_payment_id !== null) {
            $this->payments[$release->fee_payment_id] = true;
            $this->expectedJournals[PaymentRecorded::SOURCE_TYPE." {$release->fee_payment_id} ".PaymentRecorded::EVENT] = 1;
            $this->counts['deposit releases with fees']++;
        }
        $this->recordApplied();
    }

    /**
     * Records a deposit release's refund paid (again, when replayed: then nothing is new): its P20, and what the student
     * holds less it; $cash when it left cash on hand, so the cash guard is seen to let a payout through (review M4).
     */
    public function depositReleasePaid(FeeDepositRelease $release, bool $cash = false): void
    {
        $key = DepositRefundPaid::SOURCE_TYPE." {$release->id} ".DepositRefundPaid::EVENT;
        if (isset($this->expectedJournals[$key])) {
            return;
        }
        $this->expectedJournals[$key] = 1;
        $this->subledger->held[$release->student_id] -= $release->refund_amount->chhetrum;
        $this->counts['deposit releases paid']++;
        $this->counts['deposit releases paid in cash'] += $cash ? 1 : 0;
    }

    /**
     * Records a deposit release voided from $was (pilot plan B2.5): one waiting changes nothing posted; one approved
     * or paid has its P21 and P20 reversed and what they took held for the student again, and its payment from the
     * deposit voided ($before, beforeVoid()'s read: each journal reversed, each allocation released owed again). Not
     * counted as a payment voided: the required counts of VoidPayment stay its own.
     *
     * @param  array{journals: list<string>, released: list<array{string, int}>, p8: int, p9: int, lines: list<string>}|null  $before
     */
    public function depositReleaseVoided(FeeDepositRelease $release, DepositReleaseStatus $was, ?array $before): void
    {
        $this->counts['deposit releases voided']++;
        if (! in_array($was, DepositReleaseStatus::posted(), true)) {
            return;
        }
        $this->subledger->held[$release->student_id] += $release->damages_amount->chhetrum + $release->fees_amount->chhetrum;
        if ($release->damages_amount->isPositive()) {
            $this->expectedJournals[DepositKept::SOURCE_TYPE." {$release->id} ".VoidDepositRelease::KEPT_VOIDED] = 1;
        }
        if ($was === DepositReleaseStatus::Paid) {
            $this->subledger->held[$release->student_id] += $release->refund_amount->chhetrum;
            $this->expectedJournals[DepositRefundPaid::SOURCE_TYPE." {$release->id} ".VoidDepositRelease::REFUND_VOIDED] = 1;
            $this->counts['paid deposit releases voided']++;
        }
        foreach ($before['journals'] ?? [] as $source) {
            $this->expectedJournals[$source.VoidPayment::EVENT] = 1;
        }
        foreach ($before['released'] ?? [] as [$studentId, $chhetrum]) {
            $this->subledger->owed[$studentId] += $chhetrum;
        }
        if ($before !== null) {
            $this->afterUndo($before['lines']);
        }
    }

    /**
     * What a void of $payment will do, read before it: the journals it reverses (P6, each P8 of its lines, each P9 of
     * a release made while it stood) as expected-journal keys, and the allocations still in force it releases, as
     * [student id, chhetrum].
     *
     * @return array{journals: list<string>, released: list<array{string, int}>, p8: int, p9: int, lines: list<string>}
     */
    public function beforeVoid(FeePayment $payment): array
    {
        $journals = [PaymentRecorded::SOURCE_TYPE." {$payment->id} "];
        $p8 = 0;
        $p9 = 0;
        $lines = $payment->lines()->get(['id'])->map(fn (FeePaymentLine $line): string => $line->id)->values()->all();
        foreach (FeeAllocation::query()->whereIn('fee_payment_line_id', $lines)->get() as $allocation) {
            if ($allocation->releases_allocation_id !== null) {
                $journals[] = AllocationReleased::SOURCE_TYPE." {$allocation->id} ";
                $p9++;
            } elseif (! $allocation->at_receipt) {
                $journals[] = AdvanceApplied::SOURCE_TYPE." {$allocation->id} ";
                $p8++;
            }
        }
        $released = [];
        foreach (Outstanding::allocationsInForce()->whereIn('fee_allocations.fee_payment_line_id', $lines)->with('line:id,student_id')->get() as $allocation) {
            $released[] = [$allocation->line->student_id, $allocation->amount->chhetrum];
        }

        return ['journals' => $journals, 'released' => $released, 'p8' => $p8, 'p9' => $p9, 'lines' => array_values($lines)];
    }

    /**
     * Records a payment voided (beforeVoid() read what it would do): each journal's reversal (`voided`), and each
     * allocation it released owed again.
     *
     * @param  array{journals: list<string>, released: list<array{string, int}>, p8: int, p9: int, lines: list<string>}  $before
     */
    public function voided(array $before): void
    {
        foreach ($before['journals'] as $source) {
            $this->expectedJournals[$source.VoidPayment::EVENT] = 1;
        }
        foreach ($before['released'] as [$studentId, $chhetrum]) {
            $this->subledger->owed[$studentId] += $chhetrum;
        }
        $this->afterUndo($before['lines']);
        $this->counts['payments voided']++;
        $this->counts['voids reversing a P8'] += $before['p8'] > 0 ? 1 : 0;
        $this->counts['voids reversing a P9'] += $before['p9'] > 0 ? 1 : 0;
    }

    /**
     * What a void or a release by hand did to plan discounts (pilot plan F2.3): money it moved back to advance for a
     * discount (SettlePlanDiscount::rebalance(): a P9 each, owed again, then put back, P8), and each discount it took
     * back or gave. $lines are a voided payment's, whose own releases post nothing (none for a release by hand).
     *
     * @param  list<string>  $lines
     */
    public function afterUndo(array $lines): void
    {
        // A release with a P9 the run has not seen: a void's own releases (of the voided payment's lines, and of any
        // payment voided before) post none.
        $posted = DB::table('journals')->where('source_type', AllocationReleased::SOURCE_TYPE)->where('source_event', AllocationReleased::EVENT)->pluck('source_id')->all();
        foreach (FeeAllocation::query()->whereNotNull('releases_allocation_id')->whereNotIn('fee_payment_line_id', $lines)->whereIn('id', $posted)->orderBy('id')->get() as $release) {
            if (! isset($this->expectedJournals[AllocationReleased::SOURCE_TYPE." {$release->id} ".AllocationReleased::EVENT])) {
                $this->released((string) $release->releases_allocation_id);
                $this->counts['in-time money moved back for a discount']++;
            }
        }
        // Before recordApplied(), which records any discount it has not seen as a plain one.
        $this->discounts(afterUndo: true);
        $this->recordApplied();
    }

    /** Records an allocation released while its payment stood: the releasing row's P9, and the amount owed again. */
    public function released(string $allocationId): void
    {
        $release = FeeAllocation::query()->where('releases_allocation_id', $allocationId)->with('line:id,student_id')->sole();
        $this->expectedJournals[AllocationReleased::SOURCE_TYPE." {$release->id} ".AllocationReleased::EVENT] = 1;
        $this->subledger->owed[$release->line->student_id] += $release->amount->chhetrum;
    }

    /**
     * Records what a cancellation or write-off did to $chargeId (C10a; again, when replayed: then nothing is new):
     * each adjustment the run has not seen, its journal (P4, P5, a concession written again: P3, `applied`; a
     * reversal: its original's, `reversed`) and its amount off what the student owes (on again, for a reversal); and
     * each allocation of $inForceBefore (those in force before it) it released, as released() does.
     *
     * @param  list<string>  $inForceBefore
     */
    public function adjusted(string $chargeId, array $inForceBefore): void
    {
        $charge = FeeCharge::query()->findOrFail($chargeId);
        foreach (FeeChargeAdjustment::query()->where('fee_charge_id', $chargeId)->where('kind', '!=', AdjustmentKind::PlanDiscount)->whereNotIn('id', array_keys($this->adjustments))->orderBy('id')->get() as $adjustment) {
            $this->adjustments[$adjustment->id] = true;
            if ($adjustment->reverses_adjustment_id !== null) {
                $this->expectedJournals[ConcessionApplied::SOURCE_TYPE." {$adjustment->reverses_adjustment_id} ".ReverseAdjustment::EVENT] = 1;
                $this->subledger->owed[$charge->student_id] += $adjustment->amount->chhetrum;
                $this->counts['concessions reversed']++;

                continue;
            }
            $this->expectedJournals[ConcessionApplied::SOURCE_TYPE." {$adjustment->id} ".ConcessionApplied::EVENT] = 1;
            $this->subledger->owed[$charge->student_id] -= $adjustment->amount->chhetrum;
            $this->counts['cancellations'] += $adjustment->kind === AdjustmentKind::Cancellation ? 1 : 0;
            $this->counts['concessions written again'] += $adjustment->kind === AdjustmentKind::Concession ? 1 : 0;
            $this->counts['write-offs'] += $adjustment->kind === AdjustmentKind::WriteOff ? 1 : 0;
        }
        $released = FeeAllocation::query()->whereIn('releases_allocation_id', $inForceBefore)->get()->map(fn (FeeAllocation $release): string => (string) $release->releases_allocation_id)->all();
        foreach ($released as $allocationId) {
            $this->released($allocationId);
        }
        $this->counts['cancellations releasing'] += $released === [] ? 0 : 1;
        // What a cancellation put back on the charge from what it released (P8), as advance applied.
        $putBack = FeeAllocation::query()->where('fee_charge_id', $chargeId)->where('at_receipt', false)->whereNull('releases_allocation_id')->whereNotIn('id', array_keys($this->applied))->count();
        $this->counts['released money put back'] += $putBack > 0 ? 1 : 0;
        $this->recordApplied();
    }

    /** Records a refund paid (again, when replayed: then nothing is new): its P10; $cash when it left cash on hand (review M4). */
    public function refundPaid(string $refundId, bool $cash = false): void
    {
        $key = RefundPaid::SOURCE_TYPE." {$refundId} ".RefundPaid::EVENT;
        if (! isset($this->expectedJournals[$key])) {
            $this->expectedJournals[$key] = 1;
            $this->counts['refunds paid']++;
            $this->counts['refunds paid in cash'] += $cash ? 1 : 0;
        }
    }

    /** Records a refund voided: a paid one's P10 reversed (`voided`). */
    public function refundVoided(string $refundId, bool $paid): void
    {
        if ($paid) {
            $this->expectedJournals[RefundPaid::SOURCE_TYPE." {$refundId} ".VoidRefund::EVENT] = 1;
            $this->counts['paid refunds voided']++;
        }
    }

    /** Records a charge added by hand: its P1, what its student owes, and the advance applied to it. */
    public function addedCharge(FeeCharge $charge): void
    {
        if (isset($this->charges[$charge->id])) {
            // A replay of the same form: the same charge, nothing new.
            return;
        }
        $this->charges[$charge->id] = true;
        $this->expectedJournals[ChargeIssued::SOURCE_TYPE." {$charge->id} ".ChargeIssued::EVENT] = 1;
        $this->subledger->owed[$charge->student_id] = ($this->subledger->owed[$charge->student_id] ?? 0) + $charge->amount->chhetrum;
        $this->recordApplied();
    }

    public function signInAccountant(): void
    {
        ActsInSchool::signedIn($this->school, $this->accountant);
    }

    public function signInPrincipal(): void
    {
        ActsInSchool::signedIn($this->school, $this->principal);
    }

    public function signInDirector(): void
    {
        ActsInSchool::signedIn($this->school, $this->director);
    }

    /** Signs in whoever decides $bill's tier: the director for a high bill, else the principal (pilot plan B1.1). */
    public function signInDeciderOf(Bill $bill): void
    {
        $bill->approval_tier === BillApprovalTier::High ? $this->signInDirector() : $this->signInPrincipal();
    }
}
