<?php

declare(strict_types=1);

use App\Modules\Banking\Actions\VoidTransfer;
use App\Modules\Banking\Models\MoneyTransfer;
use App\Modules\Ledger\Contracts\Side;
use App\Modules\Ledger\Models\FiscalPeriod;
use App\Modules\Ledger\Models\Journal;
use App\Platform\Audit\Models\AuditEvent;
use App\Platform\Authorization\Role;
use App\Platform\Money\Money;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\ActsInSchool;
use Tests\Support\Banking;
use Tests\Support\Bills;
use Tests\Support\LedgerChart;
use Tests\Support\Periods;
use Tests\Support\PettyCash;
use Tests\Support\Postings;

/*
 * Transfers between the school's money accounts (design 3.10, 4.4 P15; plan F1): bank to bank, cash banked, a petty
 * cash top-up. One transfer, one journal (debit the receiving account, credit the paying one); a void reverses it. The
 * form makes the id, so a double submit records one transfer. A transfer out of a petty cash float, and the void of a
 * top-up, may not take the float below nothing on any day from its entry date on (ruling over plan note M7); cash on
 * hand is held to the same rule (CashGuardTest) and the bank is not guarded.
 */

beforeEach(function (): void {
    Carbon::setTestNow('2026-11-15 10:00:00');
});

afterEach(function (): void {
    Carbon::setTestNow();
    ActsInSchool::none();
});

/** The journal of $transfer for $event. */
function transferJournal(MoneyTransfer $transfer, string $event = 'recorded'): Journal
{
    return Journal::query()->with('lines')->where('source_type', 'banking.transfer')->where('source_id', $transfer->id)->where('source_event', $event)->sole();
}

it('a transfer moves money between two accounts', function (): void {
    Banking::books();
    Postings::post(Postings::request([Postings::line('1010', Side::Debit, 50_000_00), Postings::line('4290', Side::Credit, 50_000_00)], '2026-11-02'));

    $transfer = Banking::transfer('1010', '1100', 40_000, '2026-11-14', reference: 'dep-0042 1');

    $journal = transferJournal($transfer);
    expect($transfer->transferred_on->toDateString())->toBe('2026-11-14')
        ->and($transfer->entry_date->toDateString())->toBe('2026-11-14')
        ->and($transfer->amount->format())->toBe('Nu. 40,000.00')
        ->and($transfer->reference)->toBe('dep-0042 1')
        ->and($transfer->reference_key)->toBe('DEP00421')
        ->and($journal->entry_date->toDateString())->toBe('2026-11-14')
        ->and(Banking::balance('1010')->format())->toBe('Nu. 10,000.00')
        ->and(Banking::balance('1100')->format())->toBe('Nu. 40,000.00')
        ->and(AuditEvent::query()->where('action', 'banking.transfer.recorded')->where('subject_id', $transfer->id)->count())->toBe(1);
});

it('a transfer to the same account is refused', function (): void {
    Banking::books();

    expect(refusedWith(fn () => Banking::transfer('1100', '1100', 500)))->toBe('to_account|banking.transfer.same_account')
        ->and(MoneyTransfer::query()->count())->toBe(0);
});

it('refuses an account that holds no money, a blank description, nothing, a day ahead and a day before the switch-over', function (): void {
    Banking::books();

    expect(refusedWith(fn () => Banking::transfer('5460', '1100', 500)))->toBe('from_account|banking.transfer.account_invalid')
        ->and(refusedWith(fn () => Banking::transfer('1100', '4210', 500)))->toBe('to_account|banking.transfer.account_invalid')
        ->and(refusedWith(fn () => Banking::transfer('1010', '1100', 500, description: '  ')))->toBe('description|banking.transfer.description_required')
        ->and(refusedWith(fn () => Banking::transfer('1010', '1100', Money::zero())))->toBe('amount|banking.transfer.amount_required')
        ->and(refusedWith(fn () => Banking::transfer('1010', '1100', 500, '2026-11-16')))->toBe('transferred_on|banking.transfer.date_future')
        ->and(refusedWith(fn () => Banking::transfer('1010', '1100', 500, '2026-10-31', fund: false)))->toBe('transferred_on|banking.transfer.before_switch_over')
        ->and(refusedWith(fn () => Banking::transfer('1010', '1100', 500, id: 'not-a-uuid')))->toBe('form|banking.transfer.id_invalid')
        ->and(MoneyTransfer::query()->count())->toBe(0);
});

it('stores a reference with nothing a statement could match as no reference, as a bill payment does', function (): void {
    Banking::books();

    $transfer = Banking::transfer('1010', '1100', 10, reference: ' -- ');
    expect($transfer->reference)->toBeNull()
        ->and($transfer->reference_key)->toBeNull();
});

it('a double submit records one transfer', function (): void {
    Banking::books();
    $id = (string) Str::uuid7();

    $first = Banking::transfer('1010', '1100', 2_000, id: $id);
    $again = Banking::transfer('1010', '1100', 2_000, id: $id);

    expect($again->id)->toBe($first->id)
        ->and(MoneyTransfer::query()->count())->toBe(1)
        ->and(Journal::query()->where('source_type', 'banking.transfer')->count())->toBe(1)
        ->and(refusedWith(fn () => Banking::transfer('1010', '1100', 2_500, id: $id)))->toBe('form|banking.transfer.changed');
});

it('voiding a transfer reverses it', function (): void {
    Banking::books();
    $transfer = Banking::transfer('1010', '1100', 3_000, '2026-11-10');

    $voided = app(VoidTransfer::class)->handle($transfer, 'Typed the wrong amount');

    $reversal = transferJournal($transfer, 'voided');
    expect($voided->voided_at)->not->toBeNull()
        ->and($voided->void_reason)->toBe('Typed the wrong amount')
        ->and($reversal->entry_date->toDateString())->toBe('2026-11-10')
        ->and(Banking::balance('1100')->isZero())->toBeTrue()
        // The Nu. 3,000 the helper brought into the cash box first is back in it.
        ->and(Banking::balance('1010')->format())->toBe('Nu. 3,000.00')
        ->and(AuditEvent::query()->where('action', 'banking.transfer.voided')->where('subject_id', $transfer->id)->count())->toBe(1)
        ->and(refusedWith(fn () => app(VoidTransfer::class)->handle($transfer, 'Again')))->toBe('transfer|banking.transfer.void.already_voided')
        ->and(refusedWith(fn () => app(VoidTransfer::class)->handle(MoneyTransfer::query()->findOrFail($transfer->id), ' ')))->toBe('reason|banking.transfer.void.reason_required')
        // The form's id of a voided transfer is never recorded again.
        ->and(refusedWith(fn () => Banking::transfer('1010', '1100', 3_000, '2026-11-10', id: $transfer->id)))->toBe('form|banking.transfer.id_voided');
});

it('lets the accountant void on the day it was recorded and only the principal after (D20)', function (): void {
    [$school] = Banking::books();
    $transfer = Banking::transfer('1010', '1100', 1_000);

    expect(app(VoidTransfer::class)->allows($transfer))->toBeTrue();
    Carbon::setTestNow('2026-11-16 10:00:00');
    expect(app(VoidTransfer::class)->allows($transfer))->toBeFalse()
        ->and(fn () => app(VoidTransfer::class)->handle($transfer, 'Late'))->toThrow(AuthorizationException::class);

    Bills::principal($school);
    expect(app(VoidTransfer::class)->allows($transfer))->toBeTrue();
    app(VoidTransfer::class)->handle($transfer, 'Bank returned it');
    expect($transfer->fresh()?->voided_at)->not->toBeNull();

    foreach ([Role::SchoolAdmin, Role::Support] as $role) {
        ActsInSchool::signedIn($school, ActsInSchool::userWithRole($school, $role));
        expect(fn () => Banking::transfer('1010', '1100', 1))->toThrow(AuthorizationException::class);
    }
});

it('a transfer in a closed month is refused, then posted on today when asked', function (): void {
    Banking::books();
    Carbon::setTestNow('2026-12-10 10:00:00');
    Periods::close(FiscalPeriod::query()->where('starts_on', '2026-11-01')->sole());

    expect(refusedWith(fn () => Banking::transfer('1010', '1100', 500, '2026-11-20')))->toBe('transferred_on|banking.transfer.period_closed');

    $transfer = Banking::transfer('1010', '1100', 500, '2026-11-20', postToday: true);
    expect($transfer->transferred_on->toDateString())->toBe('2026-11-20')
        ->and($transfer->entry_date->toDateString())->toBe('2026-12-10')
        ->and(transferJournal($transfer)->entry_date->toDateString())->toBe('2026-12-10');

    // Its void lands on today too: the original's month is closed.
    app(VoidTransfer::class)->handle($transfer, 'Wrong account');
    expect(transferJournal($transfer, 'voided')->entry_date->toDateString())->toBe('2026-12-10');
});

it('a transfer out of petty cash may not take the float below nothing on any day from its date on', function (): void {
    Banking::books();
    PettyCash::fund(1_000, '2026-11-02');
    PettyCash::spend(600, '2026-11-12');
    PettyCash::fund(5_000, '2026-11-14');

    // Today the float holds Nu. 5,400, but on 12 November it held Nu. 400: Nu. 500 back to the bank dated the 10th
    // would leave the 12th below nothing.
    expect(refusedWith(fn () => Banking::transfer('1020', '1100', 500, '2026-11-10')))->toBe('amount|banking.transfer.float_overdrawn')
        ->and(refusedWith(fn () => Banking::transfer('1020', '1010', 5_401)))->toBe('amount|banking.transfer.float_overdrawn')
        // Each states what the float can give from that day on.
        ->and(refusalMessage(fn () => Banking::transfer('1020', '1100', 500, '2026-11-10')))->toBe(__('banking.transfer.float_overdrawn', ['available' => 'Nu. 400.00']))->toContain('Nu. 400.00')
        ->and(refusalMessage(fn () => Banking::transfer('1020', '1010', 5_401)))->toContain('Nu. 5,400.00')
        ->and(MoneyTransfer::query()->count())->toBe(0);

    Banking::transfer('1020', '1100', 400, '2026-11-10');
    Banking::transfer('1020', '1010', 5_000);
    expect(PettyCash::balance()->isZero())->toBeTrue();

    // The bank is not guarded.
    expect(Banking::transfer('1100', '1010', 90_000)->amount->format())->toBe('Nu. 90,000.00')
        ->and(Banking::balance('1100')->compare(Money::zero()))->toBe(-1);
});

it('the void of a top-up may not take the float below nothing, and a top-up voided before it was spent goes through', function (): void {
    Banking::books();
    $topUp = Banking::transfer('1100', '1020', 1_000, '2026-11-05', description: 'Petty cash top-up');
    PettyCash::spend(300, '2026-11-08');

    // The float spent Nu. 300 of the top-up: taking the top-up back would leave it at Nu. -300.
    expect(refusedWith(fn () => app(VoidTransfer::class)->handle($topUp, 'Wrong amount')))->toBe('transfer|banking.transfer.void.float_overdrawn')
        ->and(refusalMessage(fn () => app(VoidTransfer::class)->handle($topUp, 'Wrong amount')))->toBe(__('banking.transfer.void.float_overdrawn', ['available' => 'Nu. 700.00']))->toContain('Nu. 700.00')
        ->and($topUp->fresh()?->voided_at)->toBeNull();

    // A second top-up, voided the same day before any of it was spent, goes through.
    $second = Banking::transfer('1100', '1020', 2_000);
    app(VoidTransfer::class)->handle($second, 'Entered twice');
    expect(PettyCash::balance()->format())->toBe('Nu. 700.00');

    // Voiding a transfer out of the float puts money back, so it is never refused.
    $out = Banking::transfer('1020', '1100', 700);
    app(VoidTransfer::class)->handle($out, 'Never left the box');
    expect(PettyCash::balance()->format())->toBe('Nu. 700.00');
});

it('checks the void of a top-up whose month is closed from today, the day its reversal lands', function (): void {
    [$school] = Banking::books();
    $topUp = Banking::transfer('1100', '1020', 1_000, '2026-11-05');
    PettyCash::spend(800, '2026-11-06');
    PettyCash::fund(800, '2026-11-07');
    Carbon::setTestNow('2026-12-03 10:00:00');
    Periods::close(FiscalPeriod::query()->where('starts_on', '2026-11-01')->sole());

    Bills::principal($school);
    // Dated today, the reversal finds Nu. 1,000 in the float; dated 5 November it would have dipped on the 6th.
    app(VoidTransfer::class)->handle($topUp, 'Paid by cheque instead');
    expect(transferJournal($topUp, 'voided')->entry_date->toDateString())->toBe('2026-12-03')
        ->and(PettyCash::balance()->isZero())->toBeTrue();
});

it('a recorded transfer cannot be changed', function (): void {
    Banking::books();
    $transfer = Banking::transfer('1010', '1100', 1_000);

    // As sms_app: the freeze trigger holds every column but the three void columns, each settable once.
    expectViolation(fn () => DB::table('money_transfers')->where('id', $transfer->id)->update(['amount' => 99_00]), 'money_transfers_freeze');
    expectViolation(fn () => DB::table('money_transfers')->where('id', $transfer->id)->update(['to_account_id' => LedgerChart::account('1020')->id]), 'money_transfers_freeze');
    expectViolation(fn () => DB::table('money_transfers')->where('id', $transfer->id)->update(['voided_at' => now()]), 'money_transfers_void_complete');
    // And never deleted: sms_app holds no DELETE on it.
    expect(fn () => DB::transaction(fn () => DB::table('money_transfers')->where('id', $transfer->id)->delete()))->toThrow(QueryException::class);
    expectViolation(fn () => DB::table('money_transfers')->insert([
        'id' => (string) Str::uuid7(), 'school_id' => $transfer->school_id, 'from_account_id' => $transfer->from_account_id, 'to_account_id' => $transfer->from_account_id,
        'transferred_on' => '2026-11-15', 'entry_date' => '2026-11-15', 'amount' => 100, 'description' => 'Same', 'recorded_by_user_id' => $transfer->recorded_by_user_id,
        'recorded_at' => now(), 'payload_hash' => 'x', 'created_at' => now(), 'updated_at' => now(),
    ]), 'money_transfers_accounts_differ');

    expect(MoneyTransfer::query()->sole()->amount->format())->toBe('Nu. 1,000.00');
});
