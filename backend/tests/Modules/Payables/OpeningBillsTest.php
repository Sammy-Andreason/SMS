<?php

declare(strict_types=1);

use App\Modules\Ledger\Contracts\Periods;
use App\Modules\Ledger\Contracts\PostingKind;
use App\Modules\Ledger\Contracts\PostingRefused;
use App\Modules\Ledger\Livewire\OpeningBalances as LedgerOpeningBalances;
use App\Modules\Ledger\Models\FiscalPeriod;
use App\Modules\Ledger\Models\Journal;
use App\Modules\Ledger\Models\JournalLine;
use App\Modules\Ledger\Models\LedgerAccount;
use App\Modules\Payables\Actions\ArchiveSupplier;
use App\Modules\Payables\Actions\ConfirmOpeningBill;
use App\Modules\Payables\Actions\RecordOpeningBill;
use App\Modules\Payables\Actions\VoidBill;
use App\Modules\Payables\BillStatus;
use App\Modules\Payables\DuplicateBillNumber;
use App\Modules\Payables\Livewire\Approvals\Bills as ApprovalsBills;
use App\Modules\Payables\Livewire\Bills\Show as BillShow;
use App\Modules\Payables\Livewire\OpeningBills;
use App\Modules\Payables\Livewire\Payments\Pay;
use App\Modules\Payables\Models\Bill;
use App\Modules\Payables\Models\BillLine;
use App\Modules\Payables\Models\Supplier;
use App\Modules\Payables\Queries\BillApprovals;
use App\Modules\Payables\Queries\BillReads;
use App\Platform\Audit\Models\AuditEvent;
use App\Platform\Authorization\Role;
use App\Platform\Money\Money;
use App\Platform\Settings\Actions\SaveSetting;
use App\Platform\Settings\Actions\SwitchModule;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\Support\ActsInSchool;
use Tests\Support\Bills;
use Tests\Support\FeeConcessions;
use Tests\Support\LedgerChart;
use Tests\Support\Money\ChecksBooksAfterEach;
use Tests\Support\Periods as TestPeriods;

/*
 * Suppliers' opening bills (design 3.16, 4.4 P12; D46; plan E2b): what the school owed each supplier in the old books
 * on the switch-over date, as an approved bill with one line on Opening balance equity, posted P12 (an opening journal
 * on the switch-over date), never an expense of these books. Recorded by the accountant with no approver, only while
 * the switch-over month is open (1 November 2026 here).
 */

beforeEach(function (): void {
    Carbon::setTestNow('2026-11-15 10:00:00');
});

afterEach(function (): void {
    Carbon::setTestNow();
    ActsInSchool::none();
});

/** An opening bill of $supplier, owed Nu. $ngultrum since 12 October 2026, recorded by whoever is signed in. */
function openingBill(Supplier $supplier, int $ngultrum = 30_000, ?string $number = 'OLD-9', string $billDate = '2026-10-12', string $dueOn = '2026-11-11', ?string $id = null, string $description = 'Uniform cloth, unpaid at the switch-over'): Bill
{
    return app(RecordOpeningBill::class)->handle($supplier->id, $number, CarbonImmutable::parse($billDate), CarbonImmutable::parse($dueOn), Money::ngultrum($ngultrum), $description, $id);
}

it('an opening bill posts to opening equity, not to an expense', function (): void {
    [$school, $accountant] = Bills::books();
    $druk = Bills::supplier();

    $bill = openingBill($druk);

    // Approved at once (no approver: the recorder stands as its decider and its author), dated as the supplier's bill,
    // posted on the switch-over date, with one line on Opening balance equity and no photo.
    $line = $bill->lines()->sole();
    expect([$bill->status, $bill->is_opening, $bill->bill_date->toDateString(), $bill->due_on->toDateString(), $bill->entry_date?->toDateString()])
        ->toBe([BillStatus::Approved, true, '2026-10-12', '2026-11-11', '2026-11-01'])
        ->and([$bill->created_by_user_id, $bill->decided_by_user_id, $bill->submitted_by_user_id, $bill->photo_file_id])->toBe([$accountant->id, $accountant->id, null, null])
        ->and([$line->expense_account_id, $line->amount->format()])->toBe([LedgerChart::account('3900')->id, 'Nu. 30,000.00']);

    $journal = Journal::query()->where('source_type', 'payables.bill')->where('source_id', $bill->id)->sole();
    $codes = LedgerAccount::query()->pluck('code', 'id')->all();
    expect([$journal->source_event, $journal->kind->value, $journal->entry_date->toDateString()])->toBe(['approved', PostingKind::Opening->value, '2026-11-01'])
        ->and(array_values($journal->lines()->orderBy('line_no')->get()->map(fn (JournalLine $l): array => [$codes[$l->account_id] ?? '', $l->debit_amount->format(), $l->credit_amount->format(), $l->party_id])->all()))
        ->toBe([['3900', 'Nu. 30,000.00', 'Nu. 0.00', null], ['2000', 'Nu. 0.00', 'Nu. 30,000.00', $druk->id]])
        // Owed to the supplier, waiting for no decision but, above the limit, for the principal's confirmation before
        // it is paid (review I1), and audited as recorded and approved by the accountant.
        ->and(BillReads::owedBySupplier())->toEqual([$druk->id => Money::ngultrum(30_000)])
        ->and(BillApprovals::waitingFor(Bills::principal($school)->id))->toBe([$bill->id])
        ->and(AuditEvent::query()->where('subject_id', $bill->id)->orderBy('occurred_at')->orderBy('id')->pluck('action')->all())->toBe(['payables.bill.created', 'payables.bill.approved'])
        ->and(AuditEvent::query()->where('subject_id', $bill->id)->pluck('actor_user_id')->unique()->values()->all())->toBe([$accountant->id]);

    // Owed, so the supplier is not archived.
    ActsInSchool::signedIn($school, $accountant);
    expect(refusedWith(fn () => app(ArchiveSupplier::class)->handle($druk)))->toBe('archived|payables.supplier.has_open_bills');
});

it('an opening bill is refused once the switch-over month is closed', function (): void {
    [$school, $accountant] = Bills::books();
    $druk = Bills::supplier();
    $bill = openingBill($druk);

    Carbon::setTestNow('2026-12-15 10:00:00');
    TestPeriods::close(FiscalPeriod::query()->where('starts_on', '2026-11-01')->sole());

    expect(refusedWith(fn () => openingBill($druk, number: 'OLD-10')))->toBe('form|payables.opening.locked')
        ->and(Bill::query()->count())->toBe(1);

    // One already recorded is still voided then (ruling I1, design 3.14): its reversal lands on today.
    Bills::principal($school);
    app(VoidBill::class)->handle($bill, 'Paid before the switch-over');
    expect($bill->fresh()?->status)->toBe(BillStatus::Void)
        ->and(Journal::query()->where('source_id', $bill->id)->where('source_event', 'voided')->sole()->entry_date->toDateString())->toBe('2026-12-15')
        ->and(BillReads::owedBySupplier())->toBe([]);
});

it('a resend of the form of an opening bill since voided is refused, not reported as recorded (review m7)', function (): void {
    [$school, $accountant] = Bills::books();
    $druk = Bills::supplier();
    $id = (string) Str::uuid7();
    $bill = openingBill($druk, id: $id);
    Bills::principal($school);
    app(VoidBill::class)->handle($bill, 'Typed wrong');

    ActsInSchool::signedIn($school, $accountant);
    expect(refusedWith(fn () => openingBill($druk, id: $id)))->toBe('form|payables.opening.id_voided');
});

it('a switch-over month closed while the bill is being recorded gives the opening bills\' own refusal (review m8)', function (): void {
    Bills::books();
    $druk = Bills::supplier();
    // The month closes between any question and the lock: the lock itself is refused.
    $real = app(Periods::class);
    app()->instance(Periods::class, new class($real) implements Periods
    {
        public function __construct(private Periods $real) {}

        public function isOpen(CarbonImmutable $date): bool
        {
            return $this->real->isOpen($date);
        }

        public function earliestOpenDate(): ?CarbonImmutable
        {
            return $this->real->earliestOpenDate();
        }

        public function fiscalYearName(CarbonImmutable $date): string
        {
            return $this->real->fiscalYearName($date);
        }

        public function fiscalYearRange(string $name): ?array
        {
            return $this->real->fiscalYearRange($name);
        }

        public function lockOpen(CarbonImmutable $date): string
        {
            throw new PostingRefused('ledger.period_closed', 'entry_date');
        }

        // Only lockOpen() is forced: the real lockOpenOrToday() calls its own lockOpen(), not this one, so a path that
        // locks through lockOpenOrToday() is not refused by this double (Phase E3 re-review 5).
        public function lockOpenOrToday(CarbonImmutable $date, bool $postToday, string $dateField, string $closedKey, string $missingKey): array
        {
            return $this->real->lockOpenOrToday($date, $postToday, $dateField, $closedKey, $missingKey);
        }

        public function lockReversalDay(CarbonImmutable $original): CarbonImmutable
        {
            return $this->real->lockReversalDay($original);
        }

        public function reversalDay(CarbonImmutable $original): CarbonImmutable
        {
            return $this->real->reversalDay($original);
        }
    });

    expect(refusedWith(fn () => openingBill($druk)))->toBe('form|payables.opening.locked')
        ->and(Bill::query()->count())->toBe(0);
});

it('voids an opening bill while the switch-over month is open, on the switch-over date', function (): void {
    [$school] = Bills::books();
    $bill = openingBill(Bills::supplier());
    Bills::principal($school);

    app(VoidBill::class)->handle($bill, 'Paid before the switch-over');

    $reversal = Journal::query()->where('source_id', $bill->id)->where('source_event', 'voided')->sole();
    expect($reversal->entry_date->toDateString())->toBe('2026-11-01')
        ->and(BillReads::owedBySupplier())->toBe([]);
});

it('checks what is typed for an opening bill', function (): void {
    [$school] = Bills::books();
    $druk = Bills::supplier();

    expect(refusedWith(fn () => openingBill($druk, billDate: '2026-11-01')))->toBe('bill_date|payables.opening.date_not_before')
        ->and(refusedWith(fn () => openingBill($druk, ngultrum: 0)))->toBe('amount|payables.opening.amount_positive')
        ->and(refusedWith(fn () => openingBill($druk, dueOn: '2026-10-01')))->toBe('due_on|payables.bill.due_before_bill')
        ->and(refusedWith(fn () => openingBill($druk, description: ' ')))->toBe('description|payables.bill.description_required')
        ->and(refusedWith(fn () => app(RecordOpeningBill::class)->handle((string) Str::uuid7(), null, CarbonImmutable::parse('2026-10-01'), CarbonImmutable::parse('2026-10-01'), Money::ngultrum(5), 'X')))->toBe('supplier_id|payables.bill.supplier_invalid');

    // The supplier's number stands on one bill of theirs, an opening one included.
    openingBill($druk);
    expect(fn () => openingBill($druk))->toThrow(DuplicateBillNumber::class);

    // Nothing is recorded before Books setup or without the permission.
    Bills::principal($school);
    expect(fn () => openingBill($druk, number: 'OLD-11'))->toThrow(AuthorizationException::class)
        ->and(Bill::query()->count())->toBe(1);
});

it('a resend with the same id returns the bill recorded, and other details under it are refused', function (): void {
    Bills::books();
    $druk = Bills::supplier();
    $id = (string) Str::uuid7();

    $first = openingBill($druk, id: $id);
    $again = openingBill($druk, id: $id);

    expect($again->id)->toBe($first->id)
        ->and($first->id)->toBe($id)
        ->and(Bill::query()->count())->toBe(1)
        ->and(Journal::query()->count())->toBe(1)
        ->and(refusedWith(fn () => openingBill($druk, ngultrum: 31_000, id: $id)))->toBe('form|payables.opening.id_taken');
});

it('the database keeps Opening balance equity to opening bills, and an opening bill to it', function (): void {
    Bills::books();
    $druk = Bills::supplier();
    $equity = LedgerChart::account('3900')->id;
    $draft = Bills::draft($druk);
    $opening = openingBill($druk, number: 'OLD-1');

    // A line on 3900 on an ordinary bill, and an ordinary line on a draft marked opening, are refused as sms_app.
    expectViolation(fn () => DB::table('bill_lines')->where('bill_id', $draft->id)->update(['expense_account_id' => $equity]), 'bill_lines_opening_equity');
    expectViolation(function () use ($druk): void {
        $bill = Bill::factory()->create(['supplier_id' => $druk->id, 'is_opening' => true]);
        BillLine::factory()->create(['bill_id' => $bill->id, 'line_no' => 1, 'amount' => Money::ngultrum(4_500), 'expense_account_id' => LedgerChart::account('5120')->id]);
    }, 'bill_lines_opening_equity');

    // A bill is opening or not from the day it is written.
    expectViolation(fn () => DB::table('bills')->where('id', $draft->id)->update(['is_opening' => true]), 'bills_opening_fixed');
    expect($opening->lines()->sole()->expense_account_id)->toBe($equity);
});

it('lists and records opening bills on their screen, read only once the switch-over month is closed', function (): void {
    [$a] = twoSchools();
    [, $accountant] = Bills::books($a);
    $druk = Bills::supplier();
    openingBill($druk, number: 'OLD-1');
    ActsInSchool::none();

    http()->actingAs($accountant)->get("/s/{$a->slug}/payables/opening-bills")->assertOk()->assertSee('OLD-1');
    foreach ([Role::Principal, Role::SchoolAdmin, Role::Support, Role::Facilitator] as $role) {
        http()->actingAs(ActsInSchool::userWithRole($a, $role))->get("/s/{$a->slug}/payables/opening-bills")->assertForbidden();
    }

    ActsInSchool::signedIn($a, $accountant);
    $screen = Livewire::test(OpeningBills::class)
        ->set('supplier', $druk->id)
        ->set('supplierBillNo', 'OLD-2')
        ->set('billDate', '2026-10-20')
        ->set('dueOn', '2026-11-20')
        ->set('amount', '12,500')
        ->set('description', 'Desks delivered in October');
    $screen->call('save')->assertHasNoErrors();
    $screen->assertSee('OLD-2')->assertSet('supplierBillNo', '');
    expect(Bill::query()->where('supplier_bill_no', 'OLD-2')->sole()->total_amount->format())->toBe('Nu. 12,500.00');

    // A refusal shows under its field.
    $screen->set('supplier', $druk->id)->set('billDate', '2026-11-05')->set('dueOn', '2026-11-20')->set('amount', '100')->set('description', 'Late')
        ->call('save')->assertHasErrors(['billDate']);

    // Closed: the form is gone and nothing is saved.
    Carbon::setTestNow('2026-12-15 10:00:00');
    TestPeriods::close(FiscalPeriod::query()->where('starts_on', '2026-11-01')->sole());
    Livewire::test(OpeningBills::class)->assertSee(__('payables.opening.locked'))->assertDontSee(__('payables.opening.save'))
        ->set('supplier', $druk->id)->set('billDate', '2026-10-20')->set('dueOn', '2026-11-20')->set('amount', '1')->set('description', 'X')
        ->call('save')->assertHasErrors(['formError']);
    expect(Bill::query()->count())->toBe(2);
});

it('links the ledger opening check to the opening bills while Payables is on', function (): void {
    [$a] = twoSchools();
    [, $accountant] = Bills::books($a);
    openingBill(Bills::supplier());
    $url = route('payables.opening', ['school' => $a]);

    // Accounts payable's row of the check: from the suppliers' opening bills, linked for the accountant.
    Livewire::test(LedgerOpeningBalances::class)->assertSee(__('ledger.opening.from_suppliers'))->assertSee($url, false);

    // Off: the row says Payables must be on to enter them, and links nowhere.
    ActsInSchool::signedIn($a, ActsInSchool::setupAdmin($a));
    app(SwitchModule::class)->handle('payables', false);
    ActsInSchool::signedIn($a, $accountant);
    Livewire::test(LedgerOpeningBalances::class)->assertSee(__('ledger.opening.from_suppliers_off'))->assertDontSee($url, false);
});

it('an opening bill above the approval limit is paid only once a principal who did not record it confirms it (review I1)', function (): void {
    [$school, $accountant] = Bills::books();
    $druk = Bills::supplier();
    // Nu. 30,000, above the default limit of Nu. 10,000: it posts at once, and waits to be confirmed before it is paid.
    $bill = openingBill($druk);
    expect($bill->status)->toBe(BillStatus::Approved)
        ->and($bill->confirmation_required)->toBeTrue()
        ->and($bill->confirmed_at)->toBeNull()
        ->and(DB::table('journals')->where('source_id', $bill->id)->count())->toBe(1)
        ->and(refusedWith(fn () => Bills::pay($druk, [$bill->id => 30_000])))->toBe('bills|payables.payment.opening_unconfirmed')
        // The accountant may not confirm (no payables.bill.approve), and it is not waiting for them.
        ->and(fn () => app(ConfirmOpeningBill::class)->handle($bill))->toThrow(AuthorizationException::class)
        ->and(BillApprovals::waitingFor($accountant->id))->toBe([]);

    $principal = Bills::principal($school);
    expect(BillApprovals::waiting()->pluck('id')->all())->toBe([$bill->id]);
    $confirmed = app(ConfirmOpeningBill::class)->handle($bill);
    expect($confirmed->confirmed_by_user_id)->toBe($principal->id)
        ->and($confirmed->confirmed_at)->not->toBeNull()
        ->and(BillApprovals::waiting()->count())->toBe(0)
        // Once is enough: a second confirmation is refused.
        ->and(refusedWith(fn () => app(ConfirmOpeningBill::class)->handle($bill)))->toBe('form|payables.opening.not_awaiting_confirmation')
        // Auditable writes the confirmation as the bill's update, naming who confirmed it.
        ->and(AuditEvent::query()->where('action', 'payables.bill.updated')->where('subject_id', $bill->id)->sole()->after['confirmed_by_user_id'] ?? null)->toBe($principal->id);

    ActsInSchool::signedIn($school, $accountant);
    expect(Bills::pay($druk, [$bill->id => 30_000])->amount->format())->toBe('Nu. 30,000.00');
});

it('the database refuses a payment of an opening bill before it is confirmed, whatever writes it (re-review m3)', function (): void {
    ChecksBooksAfterEach::leaveUnchecked('payments are written past the Action, so they have no journals');
    [$school] = Bills::books();
    $druk = Bills::supplier();
    $bill = openingBill($druk);
    $allocate = function () use ($druk, $bill): void {
        $payment = (string) Str::uuid7();
        DB::table('bill_payments')->insert([
            'id' => $payment, 'school_id' => $druk->school_id, 'supplier_id' => $druk->id, 'voucher_no' => 'PV-X-'.substr($payment, -6),
            'paid_on' => '2026-11-14', 'entry_date' => '2026-11-14', 'method' => 'bank_transfer', 'paid_from_account_id' => LedgerChart::account('1100')->id,
            'reference' => 'FT-1', 'reference_key' => 'FT1', 'amount' => 1_000_00, 'withheld_amount' => 0,
            'recorded_by_user_id' => $bill->created_by_user_id, 'recorded_at' => now(), 'payload_hash' => 'x', 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('bill_payment_allocations')->insert([
            'id' => (string) Str::uuid7(), 'school_id' => $bill->school_id, 'bill_payment_id' => $payment, 'bill_id' => $bill->id, 'amount' => 1_000_00,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    };

    expect($bill->confirmation_required)->toBeTrue();
    expectViolation($allocate, 'bill_payment_allocations_within_bill');

    Bills::principal($school);
    app(ConfirmOpeningBill::class)->handle($bill);
    $allocate();
    expect(DB::table('bill_payment_allocations')->where('bill_id', $bill->id)->count())->toBe(1);
});

it('an opening bill at or below the limit needs no confirmation, unless its recorder last changed the limit (review I1, M9)', function (): void {
    [$school] = Bills::books();
    $druk = Bills::supplier();
    $small = openingBill($druk, 10_000, 'OLD-1');
    expect($small->confirmation_required)->toBeFalse()
        ->and(Bills::pay($druk, [$small->id => 10_000])->amount->format())->toBe('Nu. 10,000.00');
    Bills::principal($school);
    expect(refusedWith(fn () => app(ConfirmOpeningBill::class)->handle($small)))->toBe('form|payables.opening.not_awaiting_confirmation');

    // A colleague with both roles raises the limit, then records an opening bill under it: it still waits, for someone
    // else (ApprovalGuard, M9), and they may not confirm it themselves.
    $both = FeeConcessions::userWith($school, Role::Accountant, Role::Principal);
    ActsInSchool::signedIn($school, $both);
    app(SaveSetting::class)->handle('payables.bill.approval_limit', Money::ngultrum(50_000)->chhetrum);
    $own = openingBill($druk, 20_000, 'OLD-2');
    expect($own->confirmation_required)->toBeTrue()
        ->and(BillApprovals::waiting()->count())->toBe(0)
        ->and(refusedWith(fn () => app(ConfirmOpeningBill::class)->handle($own)))->toBe('decision|approvals.refused.maker');

    Bills::principal($school);
    expect(BillApprovals::waiting()->pluck('id')->all())->toBe([$own->id])
        ->and(app(ConfirmOpeningBill::class)->handle($own)->confirmed_at)->not->toBeNull();
});

it('voids an unconfirmed opening bill as any opening bill, and it waits no more (review I1)', function (): void {
    [$school] = Bills::books();
    $druk = Bills::supplier();
    $bill = openingBill($druk);
    Bills::principal($school);
    app(VoidBill::class)->handle($bill, 'Typed twice');

    expect(BillApprovals::waiting()->count())->toBe(0)
        ->and(refusedWith(fn () => app(ConfirmOpeningBill::class)->handle($bill)))->toBe('form|payables.opening.not_awaiting_confirmation');
});

it('shows an opening bill waiting for confirmation, and who confirmed it, on its page, the opening bills screen and the approvals page (review I1)', function (): void {
    [$school, $accountant] = Bills::books();
    $druk = Bills::supplier();
    $bill = openingBill($druk);

    Livewire::test(OpeningBills::class)->assertSee(__('payables.opening.waiting_confirmation'));
    Livewire::test(BillShow::class, ['bill' => $bill])->assertSee(__('payables.opening.waiting_confirmation'));

    $principal = Bills::principal($school);
    Livewire::test(ApprovalsBills::class)
        ->assertSee('Uniform cloth, unpaid at the switch-over')
        ->call('runRowAction', 'confirm_opening_bill', $bill->id)
        ->assertHasNoErrors();
    expect(Bill::query()->findOrFail($bill->id)->confirmed_by_user_id)->toBe($principal->id);

    ActsInSchool::signedIn($school, $accountant);
    $shown = __('payables.opening.confirmed_by', ['name' => $principal->display_name]);
    Livewire::test(OpeningBills::class)->assertSee($shown)->assertDontSee(__('payables.opening.waiting_confirmation'));
    Livewire::test(BillShow::class, ['bill' => $bill])->assertSee($shown);
});

it('the pay screen leaves out an opening bill waiting to be confirmed and says how many wait; the approvals page says who recorded it (F1 fix round 1)', function (): void {
    [$school, $accountant] = Bills::books();
    $druk = Bills::supplier();
    $bill = openingBill($druk);

    $pay = Livewire::test(Pay::class)->set('supplier', $druk->id);
    $pay->assertViewHas('rows', [])->assertViewHas('waitingConfirmation', 1)
        ->assertSee(trans_choice('payables.pay.waiting_confirmation', 1, ['count' => 1]));
    $refusal = (string) __('payables.payment.opening_unconfirmed');
    expect(str_contains($refusal, 'another approver') && ! str_contains($refusal, 'principal'))->toBeTrue()
        ->and(str_contains((string) __('payables.opening.waiting_confirmation_hint'), 'last changed that limit'))->toBeTrue();

    Bills::principal($school);
    Livewire::test(ApprovalsBills::class)->assertSee(__('payables.bill.recorded_by_name', ['name' => $accountant->display_name]))
        ->assertSee(__('payables.bill.asked_by'));
    app(ConfirmOpeningBill::class)->handle($bill);

    ActsInSchool::signedIn($school, $accountant);
    Livewire::test(Pay::class)->set('supplier', $druk->id)
        ->assertViewHas('waitingConfirmation', 0)->assertViewHas('rows', fn (array $rows): bool => count($rows) === 1);
});
