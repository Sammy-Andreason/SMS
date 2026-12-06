<?php

declare(strict_types=1);

use App\Modules\Ledger\Actions\ArchiveAccount;
use App\Modules\Ledger\Actions\ClosePeriod;
use App\Modules\Ledger\Contracts\Poster;
use App\Modules\Ledger\Models\FiscalPeriod;
use App\Modules\Ledger\Models\Journal;
use App\Modules\Ledger\Models\JournalLine;
use App\Modules\Ledger\Models\LedgerAccount;
use App\Modules\Payables\Actions\ApproveBill;
use App\Modules\Payables\Actions\ArchiveSupplier;
use App\Modules\Payables\Actions\CopyBill;
use App\Modules\Payables\Actions\RejectBill;
use App\Modules\Payables\Actions\SaveBill;
use App\Modules\Payables\Actions\SubmitBill;
use App\Modules\Payables\BillStatus;
use App\Modules\Payables\DuplicateBillNumber;
use App\Modules\Payables\Models\Bill;
use App\Modules\Payables\Models\BillLine;
use App\Modules\Payables\Queries\BillApprovals;
use App\Modules\Payables\Queries\BillReads;
use App\Platform\Approvals\ApprovalDecision;
use App\Platform\Approvals\ApprovalRefused;
use App\Platform\Audit\Models\AuditEvent;
use App\Platform\Authorization\Role;
use App\Platform\Money\Money;
use App\Platform\Settings\Actions\SaveSetting;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\ActsInSchool;
use Tests\Support\Bills;
use Tests\Support\FeeConcessions;
use Tests\Support\LedgerChart;

/*
 * Supplier bills (design 3.9, 6.3; D37, D38, D40; plan E2a, M8, M9): a draft with its lines and photo, submitted, and
 * approved at once at or below the school's approval limit, or decided by the principal above it (never by its
 * maker). Approval posts P11: each line's account debited, accounts payable credited for the supplier.
 */

beforeEach(function (): void {
    Carbon::setTestNow('2026-11-15 10:00:00');
});

afterEach(function (): void {
    Carbon::setTestNow();
    ActsInSchool::none();
});

/**
 * The journal lines posted for $bill's approval, as [code, debit, credit, party id].
 *
 * @return list<array{string, string, string, ?string}>
 */
function billJournalLines(Bill $bill): array
{
    $journal = Journal::query()->where('source_type', 'payables.bill')->where('source_id', $bill->id)->where('source_event', 'approved')->sole();

    $codes = [];
    foreach (LedgerAccount::query()->get(['id', 'code']) as $account) {
        $codes[$account->id] = $account->code;
    }

    return array_values($journal->lines()->orderBy('line_no')->get()->map(fn (JournalLine $line): array => [
        $codes[$line->account_id] ?? '', $line->debit_amount->format(), $line->credit_amount->format(), $line->party_id,
    ])->all());
}

it('posts P11 only for a bill that is approved (E2a re-review)', function (): void {
    Bills::books();
    $waiting = Bills::submitted(Bills::supplier(), 40_000);

    expect(fn () => DB::transaction(fn () => ApproveBill::post(app(Poster::class), $waiting, CarbonImmutable::parse('2026-11-10'))))->toThrow(LogicException::class)
        ->and(Journal::query()->where('source_id', $waiting->id)->count())->toBe(0);
});

it('a bill at the limit is approved on submit', function (): void {
    [$school, $accountant] = Bills::books();
    $druk = Bills::supplier();

    $bill = Bills::submitted($druk, 10_000);

    // Approved at once under the submitter's name (D40; M9: an automatic approval is no decision, so the decider may
    // be the submitter), posted on its bill date, its journal P11.
    expect($bill->status)->toBe(BillStatus::Approved)
        ->and([$bill->submitted_by_user_id, $bill->decided_by_user_id, $bill->decision])->toBe([$accountant->id, $accountant->id, ApprovalDecision::Approved])
        ->and($bill->entry_date?->toDateString())->toBe('2026-11-10')
        ->and(billJournalLines($bill))->toBe([
            ['5120', 'Nu. 10,000.00', 'Nu. 0.00', null],
            ['2000', 'Nu. 0.00', 'Nu. 10,000.00', $druk->id],
        ])
        ->and(BillReads::owed([$bill->id]))->toEqual([$bill->id => Money::ngultrum(10_000)])
        ->and(BillReads::owedBySupplier())->toEqual([$druk->id => Money::ngultrum(10_000)])
        // The trail: submitted, then approved.
        ->and(array_map(fn (AuditEvent $event): string => $event->action, auditTrail($bill->id)))->toBe(['payables.bill.created', 'payables.bill.submitted', 'payables.bill.approved']);

    // Below it too.
    expect(Bills::submitted($druk, 9_999, 'INV-102')->status)->toBe(BillStatus::Approved);
});

it('submits a bill dated today, whatever the hour in Thimphu', function (): void {
    // Found in the browser pass: a bill date (a day, read at midnight UTC) was compared as a moment with the school's
    // today (midnight in Thimphu, six hours earlier), so a bill dated today was refused as after today.
    Bills::books();
    $druk = Bills::supplier();
    foreach (['2026-11-15 00:30:00' => 'INV-201', '2026-11-15 17:59:00' => 'INV-202'] as $now => $number) {
        Carbon::setTestNow($now);
        expect(Bills::submitted($druk, 500, $number, '2026-11-15')->status)->toBe(BillStatus::Approved);
    }
});

it('a bill above it waits for the principal', function (): void {
    [$school, $accountant] = Bills::books();
    $druk = Bills::supplier();

    $bill = Bills::submitted($druk, 10_001);

    expect($bill->status)->toBe(BillStatus::Submitted)
        ->and([$bill->submitted_by_user_id, $bill->decision, $bill->entry_date])->toBe([$accountant->id, null, null])
        ->and(Journal::query()->where('source_type', 'payables.bill')->count())->toBe(0)
        ->and(BillReads::owed([$bill->id]))->toBe([])
        // The accountant holds no approval.
        ->and(refusedWith(fn () => app(ApproveBill::class)->handle($bill)))->toBe('decision|'.ApprovalRefused::PERMISSION);

    $principal = Bills::principal($school);
    app(ApproveBill::class)->handle($bill);

    expect($bill->status)->toBe(BillStatus::Approved)
        ->and([$bill->decided_by_user_id, $bill->decision])->toBe([$principal->id, ApprovalDecision::Approved])
        ->and($bill->entry_date?->toDateString())->toBe('2026-11-10')
        ->and(billJournalLines($bill))->toBe([
            ['5120', 'Nu. 10,001.00', 'Nu. 0.00', null],
            ['2000', 'Nu. 0.00', 'Nu. 10,001.00', $druk->id],
        ])
        // Approved again (a second click): refused, nothing posted twice.
        ->and(refusedWith(fn () => app(ApproveBill::class)->handle($bill)))->toBe('decision|payables.bill.not_submitted')
        ->and(Journal::query()->where('source_type', 'payables.bill')->count())->toBe(1);
});

it('a bill needs its photo to be submitted', function (): void {
    [$school] = Bills::books();
    $druk = Bills::supplier();
    $bill = Bills::draft($druk, photo: false);

    expect($bill->photo_file_id)->toBeNull()
        ->and(refusedWith(fn () => app(SubmitBill::class)->handle($bill)))->toBe('photo|payables.bill.photo_required')
        ->and($bill->fresh()?->status)->toBe(BillStatus::Draft);

    // Saved again with a photo, it goes; a save without one keeps the photo it has.
    $bill = Bills::draft($druk, bill: $bill);
    $photo = $bill->photo_file_id;
    $bill = Bills::draft($druk, bill: $bill, photo: false);
    expect($photo)->not->toBeNull()
        ->and($bill->photo_file_id)->toBe($photo)
        ->and(app(SubmitBill::class)->handle($bill)->status)->toBe(BillStatus::Approved);

    // With the setting off (the principal's), a bill goes without one.
    Bills::principal($school);
    app(SaveSetting::class)->handle('payables.bill.photo_required', false);
    ActsInSchool::accountant($school);
    expect(app(SubmitBill::class)->handle(Bills::draft($druk, number: 'INV-102', photo: false))->status)->toBe(BillStatus::Approved);
});

it('the maker cannot approve their own bill', function (): void {
    [$school, $accountant] = Bills::books();
    $druk = Bills::supplier();

    // A colleague holding both roles submits a bill above the limit: not theirs to decide, either way.
    $both = FeeConcessions::userWith($school, Role::Accountant, Role::Principal);
    ActsInSchool::signedIn($school, $both);
    $bill = Bills::submitted($druk, 25_000);
    expect($bill->status)->toBe(BillStatus::Submitted)
        ->and(refusedWith(fn () => app(ApproveBill::class)->handle($bill)))->toBe('decision|'.ApprovalRefused::MAKER)
        ->and(refusedWith(fn () => app(RejectBill::class)->handle($bill, 'No')))->toBe('decision|'.ApprovalRefused::MAKER)
        ->and($bill->fresh()?->status)->toBe(BillStatus::Submitted)
        ->and(BillApprovals::waitingFor($both->id))->toBe([]);

    // Another principal decides it, and sees it waiting.
    $principal = Bills::principal($school);
    expect(BillApprovals::waitingFor($principal->id))->toBe([$bill->id]);
    app(ApproveBill::class)->handle($bill);
    expect($bill->status)->toBe(BillStatus::Approved)
        ->and(BillApprovals::waitingFor($principal->id))->toBe([]);
});

it('a submitter who changed the limit does not get an automatic approval', function (): void {
    [$school] = Bills::books();
    $druk = Bills::supplier();
    $both = FeeConcessions::userWith($school, Role::Accountant, Role::Principal);

    // The colleague holding both roles raises the limit, then submits a bill under it: it waits for someone else.
    ActsInSchool::signedIn($school, $both);
    app(SaveSetting::class)->handle('payables.bill.approval_limit', Money::ngultrum(50_000)->chhetrum);
    $bill = Bills::submitted($druk, 20_000);
    expect($bill->status)->toBe(BillStatus::Submitted);

    // The accountant, who did not change it, gets the automatic approval under the new limit.
    ActsInSchool::accountant($school);
    expect(Bills::submitted($druk, 20_000, 'INV-102')->status)->toBe(BillStatus::Approved);

    // Once another principal changes it again, the colleague is no longer the last to have changed it.
    Bills::principal($school);
    app(SaveSetting::class)->handle('payables.bill.approval_limit', Money::ngultrum(40_000)->chhetrum);
    ActsInSchool::signedIn($school, $both);
    expect(Bills::submitted($druk, 20_000, 'INV-103')->status)->toBe(BillStatus::Approved);
});

it('a maker who changed the limit gets no automatic approval when a colleague submits (review I1)', function (): void {
    [$school, $accountant] = Bills::books();
    $druk = Bills::supplier();
    $both = FeeConcessions::userWith($school, Role::Accountant, Role::Principal);

    // A (both roles) raises the limit and writes a bill under it; B, the accountant, submits it: it waits.
    ActsInSchool::signedIn($school, $both);
    app(SaveSetting::class)->handle('payables.bill.approval_limit', Money::ngultrum(5_00_000)->chhetrum);
    $bill = Bills::draft($druk, [Bills::line('5120', 4_00_000)]);
    ActsInSchool::signedIn($school, $accountant);
    expect(app(SubmitBill::class)->handle($bill)->status)->toBe(BillStatus::Submitted);
});

it('never lets anyone who ever saved a bill decide it, nor lists it for them (ruling: makers)', function (): void {
    [$school, $accountant] = Bills::books();
    $druk = Bills::supplier();
    $both = FeeConcessions::userWith($school, Role::Accountant, Role::Principal);

    // B (both roles) writes the lines; A, the accountant, saves it again and submits it: B is still one of its makers.
    ActsInSchool::signedIn($school, $both);
    $bill = Bills::draft($druk, [Bills::line('5230', 40_000, 'Roof repair')]);
    ActsInSchool::signedIn($school, $accountant);
    $bill = app(SubmitBill::class)->handle(Bills::draft($druk, [Bills::line('5230', 40_000, 'Roof repair')], bill: $bill));
    expect($bill->status)->toBe(BillStatus::Submitted)
        ->and($bill->makers())->toBe([$both->id, $accountant->id]);

    ActsInSchool::signedIn($school, $both);
    expect(refusedWith(fn () => app(ApproveBill::class)->handle($bill)))->toBe('decision|'.ApprovalRefused::MAKER)
        ->and(refusedWith(fn () => app(RejectBill::class)->handle($bill, 'No')))->toBe('decision|'.ApprovalRefused::MAKER)
        ->and(BillApprovals::waitingFor($both->id))->toBe([]);

    // Rejected by another principal, copied and submitted again by A: B is still a maker of the copy.
    $principal = Bills::principal($school);
    expect(BillApprovals::waitingFor($principal->id))->toBe([$bill->id]);
    app(RejectBill::class)->handle($bill, 'Wrong amount');
    ActsInSchool::signedIn($school, $accountant);
    $copy = app(SubmitBill::class)->handle(app(CopyBill::class)->handle($bill));
    expect($copy->status)->toBe(BillStatus::Submitted)
        ->and($copy->makers())->toBe([$accountant->id, $both->id]);
    ActsInSchool::signedIn($school, $both);
    expect(refusedWith(fn () => app(ApproveBill::class)->handle($copy)))->toBe('decision|'.ApprovalRefused::MAKER)
        ->and(BillApprovals::waitingFor($both->id))->toBe([]);

    // As sms_app: once submitted, its editors are fixed; and no editor is ever dropped from a draft.
    expectViolation(fn () => DB::table('bills')->where('id', $copy->id)->update(['editor_user_ids' => json_encode([$accountant->id])]), 'bills_editors');
    ActsInSchool::signedIn($school, $accountant);
    $open = Bills::draft($druk, number: 'INV-9');
    expectViolation(fn () => DB::table('bills')->where('id', $open->id)->update(['editor_user_ids' => '[]']), 'bills_editors');
});

it('archives a supplier only while none of their bills is open or owed (ruling m2)', function (): void {
    [$school, $accountant] = Bills::books();
    $druk = Bills::supplier();

    // A draft holds the supplier, so does one waiting for the principal, and so does a bill approved and not yet paid.
    $draft = Bills::draft($druk);
    expect(refusedWith(fn () => app(ArchiveSupplier::class)->handle($druk)))->toBe('archived|payables.supplier.has_open_bills');
    $mason = Bills::supplier('Mason Supplies');
    Bills::submitted($mason, 40_000, 'INV-9');
    expect(refusedWith(fn () => app(ArchiveSupplier::class)->handle($mason)))->toBe('archived|payables.supplier.has_open_bills');
    app(SubmitBill::class)->handle($draft);
    expect($draft->status)->toBe(BillStatus::Approved)
        ->and(refusedWith(fn () => app(ArchiveSupplier::class)->handle($druk)))->toBe('archived|payables.supplier.has_open_bills');

    // A supplier whose only bill was rejected may go.
    $tashi = Bills::supplier('Tashi Hardware');
    $rejected = Bills::submitted($tashi, 40_000);
    Bills::principal($school);
    app(RejectBill::class)->handle($rejected, 'Not ours');
    ActsInSchool::signedIn($school, $accountant);
    expect(app(ArchiveSupplier::class)->handle($tashi)->archived_at)->not->toBeNull();
});

it('copies a rejected bill only while its accounts can still take a bill (review m3)', function (): void {
    [$school, $accountant] = Bills::books();
    $druk = Bills::supplier();
    $bill = Bills::submitted($druk, 40_000);
    Bills::principal($school);
    app(RejectBill::class)->handle($bill, 'Wrong account');
    ActsInSchool::signedIn($school, $accountant);
    app(ArchiveAccount::class)->handle(LedgerChart::account('5120'));

    expect(refusedWith(fn () => app(CopyBill::class)->handle($bill)))->toBe('form|payables.bill.copy_account_invalid')
        ->and(Bill::query()->count())->toBe(1);
});

it('the same supplier bill number twice is refused with the first bill', function (): void {
    [$school, $accountant] = Bills::books();
    $druk = Bills::supplier();
    $tashi = Bills::supplier('Tashi Hardware');
    $first = Bills::draft($druk, number: 'INV-101');

    $refusal = null;
    try {
        Bills::draft($druk, number: ' INV-101 ');
    } catch (DuplicateBillNumber $e) {
        $refusal = $e;
    }
    expect($refusal?->field)->toBe('supplier_bill_no')
        ->and($refusal?->messageKey)->toBe('payables.bill.duplicate_number')
        ->and($refusal?->firstBillId)->toBe($first->id)
        ->and($refusal?->message())->toContain('10 Nov 2026')
        ->and(Bill::query()->count())->toBe(1);

    // Another supplier's bill may carry the number; the same bill saved again keeps it; a bill with none never clashes.
    expect(Bills::draft($tashi, number: 'INV-101')->exists)->toBeTrue()
        ->and(Bills::draft($druk, number: 'INV-101', bill: $first)->supplier_bill_no)->toBe('INV-101')
        ->and(Bills::draft($druk, number: null)->exists)->toBeTrue()
        ->and(Bills::draft($druk, number: '  ')->supplier_bill_no)->toBeNull();

    // A rejected bill frees its number.
    $first = app(SubmitBill::class)->handle(Bills::draft($druk, [Bills::line('5120', 20_000)], number: 'INV-101', bill: $first));
    Bills::principal($school);
    app(RejectBill::class)->handle($first, 'Wrong amount');
    ActsInSchool::signedIn($school, $accountant);
    expect(Bills::draft($druk, number: 'INV-101')->exists)->toBeTrue();
});

it('a bill dated in a closed month posts on today and keeps its bill date', function (): void {
    [$school] = Bills::books();
    $druk = Bills::supplier();
    Carbon::setTestNow('2026-12-15 10:00:00');
    app(ClosePeriod::class)->handle(FiscalPeriod::query()->where('starts_on', '2026-11-01')->sole());

    $bill = Bills::submitted($druk, 4_500, billDate: '2026-11-20');

    expect($bill->status)->toBe(BillStatus::Approved)
        ->and($bill->bill_date->toDateString())->toBe('2026-11-20')
        ->and($bill->entry_date?->toDateString())->toBe('2026-12-15')
        ->and(Journal::query()->where('source_id', $bill->id)->sole()->entry_date->toDateString())->toBe('2026-12-15');

    // Waiting for the principal, the same: the date is settled when it is approved.
    $waiting = Bills::submitted($druk, 40_000, 'INV-102', '2026-11-25');
    Bills::principal($school);
    expect(app(ApproveBill::class)->handle($waiting)->entry_date?->toDateString())->toBe('2026-12-15');
});

it('a rejected bill cannot be changed, and copies to a new draft with its lines and photo', function (): void {
    [$school, $accountant] = Bills::books();
    $druk = Bills::supplier();
    $bill = Bills::draft($druk, [Bills::line('5120', 4_500, 'Printer paper'), Bills::line('5230', 8_000, 'Roof repair')], number: 'INV-200');
    app(SubmitBill::class)->handle($bill);
    expect($bill->status)->toBe(BillStatus::Submitted);

    Bills::principal($school);
    expect(refusedWith(fn () => app(RejectBill::class)->handle($bill, '  ')))->toBe('reason|payables.bill.decision_reason_required');
    app(RejectBill::class)->handle($bill, 'The roof was mended under the guarantee');
    expect([$bill->status, $bill->decision, $bill->decision_reason])->toBe([BillStatus::Rejected, ApprovalDecision::Rejected, 'The roof was mended under the guarantee'])
        ->and(Journal::query()->where('source_type', 'payables.bill')->count())->toBe(0);

    ActsInSchool::signedIn($school, $accountant);
    expect(refusedWith(fn () => Bills::draft($druk, bill: $bill)))->toBe('form|payables.bill.not_a_draft')
        ->and(refusedWith(fn () => app(SubmitBill::class)->handle($bill)))->toBe('form|payables.bill.not_a_draft')
        ->and(refusedWith(fn () => app(CopyBill::class)->handle(Bills::draft($druk, number: 'INV-201'))))->toBe('form|payables.bill.copy_rejected_only');

    $copy = app(CopyBill::class)->handle($bill);
    expect($copy->id)->not->toBe($bill->id)
        ->and($copy->status)->toBe(BillStatus::Draft)
        ->and([$copy->supplier_id, $copy->supplier_bill_no, $copy->bill_date->toDateString(), $copy->description, $copy->photo_file_id])
        ->toBe([$druk->id, 'INV-200', '2026-11-10', 'Stationery for the office', $bill->photo_file_id])
        ->and($copy->total_amount)->toEqual(Money::ngultrum(12_500))
        ->and(array_values($copy->lines()->get()->map(fn (BillLine $line): array => [$line->expense_account_id, $line->description, $line->amount->format()])->all()))->toBe([
            [LedgerChart::account('5120')->id, 'Printer paper', 'Nu. 4,500.00'],
            [LedgerChart::account('5230')->id, 'Roof repair', 'Nu. 8,000.00'],
        ])
        ->and($bill->fresh()?->status)->toBe(BillStatus::Rejected);

    // The copy is a new request: corrected and submitted, it waits for the principal again.
    $copy = Bills::draft($druk, [Bills::line('5120', 14_500)], number: 'INV-200', bill: $copy);
    expect(app(SubmitBill::class)->handle($copy)->status)->toBe(BillStatus::Submitted);
});

/**
 * A new bill saved as typed, with no number and no photo.
 *
 * @param  list<array{expense_account_id: string, description: string, amount: Money}>  $lines
 */
function billSave(string $supplierId, array $lines, string $date = '2026-11-10', ?string $due = null, string $description = 'Stationery'): Bill
{
    return app(SaveBill::class)->handle(null, $supplierId, null, CarbonImmutable::parse($date), $due === null ? null : CarbonImmutable::parse($due), $description, $lines, null);
}

it('checks what is typed for a bill', function (): void {
    [$school] = Bills::books();
    $druk = Bills::supplier('Druk Stationers', 30);

    expect(refusedWith(fn () => billSave($druk->id, [])))->toBe('lines|payables.bill.no_lines')
        ->and(refusedWith(fn () => billSave($druk->id, [Bills::line('5120', 100)], description: ' ')))->toBe('description|payables.bill.description_required')
        ->and(refusedWith(fn () => billSave((string) Str::uuid7(), [Bills::line('5120', 100)])))->toBe('supplier_id|payables.bill.supplier_invalid')
        ->and(refusedWith(fn () => billSave($druk->id, [['expense_account_id' => LedgerChart::account('5120')->id, 'description' => 'Paper', 'amount' => Money::zero()]])))->toBe('lines|payables.bill.amount_positive')
        ->and(refusedWith(fn () => billSave($druk->id, [Bills::line('5120', 100, ' ')])))->toBe('lines|payables.bill.line_description_required')
        ->and(refusedWith(fn () => billSave($druk->id, [Bills::line('5120', 100)], due: '2026-11-09')))->toBe('due_on|payables.bill.due_before_bill');
    // An account a bill may not be charged to: a group, a money account, a control account, income, a made-up id.
    foreach (['5100', '1100', '1200', '2000', '4100', (string) Str::uuid7(), 'not-an-id'] as $code) {
        $line = ['expense_account_id' => Str::isUuid($code) || $code === 'not-an-id' ? $code : LedgerChart::account($code)->id, 'description' => 'Paper', 'amount' => Money::ngultrum(100)];
        expect(refusedWith(fn () => billSave($druk->id, [$line])))->toBe('lines|payables.bill.account_invalid');
    }
    expect(Bill::query()->count())->toBe(0);

    // An expense, and an asset that is neither money nor control (equipment, ruling 6); the total is the lines' sum;
    // the due date is the bill date and the supplier's terms by default.
    $bill = billSave($druk->id, [Bills::line('5120', 4_500), Bills::line('1510', 8_000, 'A photocopier')]);
    expect($bill->total_amount)->toEqual(Money::ngultrum(12_500))
        ->and($bill->due_on->toDateString())->toBe('2026-12-10')
        ->and($bill->lines()->count())->toBe(2);

    // The lines are replaced on each save.
    $bill = Bills::draft($druk, [Bills::line('5230', 700)], bill: $bill);
    expect($bill->total_amount)->toEqual(Money::ngultrum(700))
        ->and(BillLine::query()->where('bill_id', $bill->id)->get()->map(fn (BillLine $line): string => $line->amount->format())->all())->toBe(['Nu. 700.00']);

    // Submitting: an archived supplier, a date after today, a date before the switch-over.
    // Archived past ArchiveSupplier, which refuses a supplier with a bill open (ruling m2): SubmitBill still refuses it.
    $druk->forceFill(['archived_at' => now()])->save();
    expect(refusedWith(fn () => app(SubmitBill::class)->handle($bill)))->toBe('supplier_id|payables.bill.supplier_archived');
    $tashi = Bills::supplier('Tashi Hardware');
    expect(refusedWith(fn () => app(SubmitBill::class)->handle(Bills::draft($tashi, billDate: '2026-11-16'))))->toBe('bill_date|payables.bill.date_future')
        ->and(refusedWith(fn () => app(SubmitBill::class)->handle(Bills::draft($tashi, billDate: '2026-10-31', number: 'OLD-1'))))->toBe('bill_date|payables.bill.before_switch_over');

    // Only the accountant writes bills, and only the principal decides them.
    foreach ([Role::Principal, Role::SchoolAdmin, Role::Facilitator] as $role) {
        ActsInSchool::signedIn($school, ActsInSchool::userWithRole($school, $role));
        expect(fn () => Bills::draft($tashi, number: 'X'))->toThrow(AuthorizationException::class)
            ->and(fn () => app(SubmitBill::class)->handle($bill))->toThrow(AuthorizationException::class)
            ->and(fn () => app(CopyBill::class)->handle($bill))->toThrow(AuthorizationException::class);
    }
});

it('writes no draft for an archived supplier, and moves no draft to one (review m1)', function (): void {
    Bills::books();
    $druk = Bills::supplier();
    $old = Bills::supplier('Old Traders');
    app(ArchiveSupplier::class)->handle($old);

    expect(refusedWith(fn () => Bills::draft($old)))->toBe('supplier_id|payables.bill.supplier_archived');

    $draft = Bills::draft($druk);
    expect(refusedWith(fn () => Bills::draft($old, bill: $draft)))->toBe('supplier_id|payables.bill.supplier_archived')
        ->and($draft->refresh()->supplier_id)->toBe($druk->id)
        ->and(Bill::query()->where('supplier_id', $old->id)->count())->toBe(0);
});
