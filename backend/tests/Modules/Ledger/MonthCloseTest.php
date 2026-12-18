<?php

declare(strict_types=1);

use App\Modules\Banking\Actions\CompleteReconciliation;
use App\Modules\Banking\Actions\MatchByHand;
use App\Modules\Banking\Actions\VoidMatch;
use App\Modules\Banking\AdjustmentDirection;
use App\Modules\Banking\Models\BankMatch;
use App\Modules\Fees\Ledger\FeesCloseChecks;
use App\Modules\Fees\Models\FeePayment;
use App\Modules\Fees\Models\FeePaymentClaim;
use App\Modules\Ledger\Actions\ApproveJournalDraft;
use App\Modules\Ledger\Actions\ClosePeriod;
use App\Modules\Ledger\Actions\DiscardJournalDraft;
use App\Modules\Ledger\Actions\PostManualJournal;
use App\Modules\Ledger\Actions\PostOpeningJournal;
use App\Modules\Ledger\Actions\RejectJournalDraft;
use App\Modules\Ledger\Actions\ReopenPeriod;
use App\Modules\Ledger\Actions\ReverseJournal;
use App\Modules\Ledger\Actions\SaveOpeningFigures;
use App\Modules\Ledger\Actions\SubmitJournalDraft;
use App\Modules\Ledger\Contracts\CloseCheckResult;
use App\Modules\Ledger\Contracts\Side;
use App\Modules\Ledger\Models\FiscalPeriod;
use App\Modules\Ledger\Models\Journal;
use App\Modules\Ledger\Models\JournalDraft;
use App\Modules\Ledger\Models\LedgerPeriodEvent;
use App\Modules\Ledger\PeriodAction;
use App\Modules\Ledger\PeriodStatus;
use App\Modules\Ledger\Queries\OpeningReads;
use App\Modules\Ledger\Support\CloseChecklist;
use App\Modules\Ledger\Support\LedgerCloseChecks;
use App\Modules\Payables\Actions\RecordCashCount;
use App\Platform\Audit\Models\AuditEvent;
use App\Platform\Authorization\AccessContext;
use App\Platform\Authorization\Role;
use App\Platform\Http\FieldError;
use App\Platform\Identity\Models\User;
use App\Platform\Money\Money;
use App\Platform\Settings\Actions\SaveSetting;
use App\Platform\Settings\Actions\SwitchModule;
use App\Platform\Settings\Models\SchoolModule;
use App\Platform\Settings\SchoolModules;
use App\Platform\Tenancy\Models\School;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Support\ActsInSchool;
use Tests\Support\Banking;
use Tests\Support\BankMatches;
use Tests\Support\BankStatements;
use Tests\Support\FeeDues;
use Tests\Support\FeeEnrolments;
use Tests\Support\FeeRefunds;
use Tests\Support\LedgerChart;
use Tests\Support\ManualJournals;
use Tests\Support\Money\ChecksBooksAfterEach;
use Tests\Support\Postings;

/*
 * The month close (design 3.12, 3.15; plan G4, M13; D43; Review Focus 4): ClosePeriod locks the month FOR UPDATE, then
 * runs the checklist (the Ledger's own checks, then every tagged CloseChecks of a module that is on) inside its
 * transaction. A failed blocking check refuses; a failed warning is closed over only with a reason, kept on the
 * period event and in the audit. Months close in order from the switch-over month and reopen in reverse order, by the
 * principal, with a reason.
 */

beforeEach(function (): void {
    // April: January to March have ended, so each may close (a month closes only after its last day).
    Carbon::setTestNow('2027-04-10 10:00:00');
});

afterEach(function (): void {
    Carbon::setTestNow();
    ActsInSchool::none();
});

/**
 * A school with its 2027 books (switched over on 1 January), its principal, and its accountant signed in; with its
 * months January to March.
 *
 * @return array{School, User, User, FiscalPeriod, FiscalPeriod, FiscalPeriod}
 */
function closeBooks(): array
{
    $school = School::factory()->create();
    $accountant = ActsInSchool::userWithRole($school, Role::Accountant);
    $principal = ActsInSchool::userWithRole($school, Role::Principal);
    [$january, $february] = booksOf($school);
    ActsInSchool::signedIn($school, $accountant);

    return [$school, $accountant, $principal, $january, $february, FiscalPeriod::query()->where('starts_on', '2027-03-01')->sole()];
}

/**
 * The refusal $close throws, as [field|key, its placeholders], or [null, []] when it does not refuse.
 *
 * @return array{?string, array<string, string>}
 */
function closeRefusal(Closure $close): array
{
    try {
        $close();
    } catch (FieldError $e) {
        expect(__($e->messageKey))->not->toBe($e->messageKey);

        return [$e->field.'|'.$e->messageKey, $e->replace];
    }

    return [null, []];
}

/**
 * The results of $period's checklist by name: [passed, blocks].
 *
 * @return array<string, array{bool, bool}>
 */
function checklistOf(FiscalPeriod $period): array
{
    $results = [];
    foreach (app(CloseChecklist::class)->run($period) as $result) {
        $results[$result->name] = [$result->passed, $result->blocks];
    }

    return $results;
}

function closeCheckLabel(string $name): string
{
    return (string) __("ledger.close.check.{$name}");
}

it('cannot close with a failing check', function (): void {
    [, , , $january] = closeBooks();

    // A month with nothing in it passes every check the Ledger has, and none of another module (all are off).
    expect(checklistOf($january))->toBe([
        LedgerCloseChecks::VERIFIED => [true, true],
        LedgerCloseChecks::NO_DRAFTS => [true, true],
        LedgerCloseChecks::EARLIER_CLOSED => [true, true],
        LedgerCloseChecks::OPENING_SETTLED => [true, true],
        LedgerCloseChecks::CASH_COUNTED => [true, false],
    ]);

    // A draft waiting in January blocks it, by name, and nothing is written.
    $draft = ManualJournals::stationery('2027-01-20');
    [$refusal, $replace] = closeRefusal(fn () => app(ClosePeriod::class)->handle($january));
    expect($refusal)->toBe('form|ledger.close.blocked')
        ->and($replace['checks'])->toBe(closeCheckLabel(LedgerCloseChecks::NO_DRAFTS))
        ->and($january->fresh()?->status)->toBe(PeriodStatus::Open)
        ->and(LedgerPeriodEvent::query()->count())->toBe(0)
        ->and(AuditEvent::query()->where('action', 'ledger.period.closed')->count())->toBe(0);

    // A reason typed for a blocking check never passes it.
    expect(closeRefusal(fn () => app(ClosePeriod::class)->handle($january, [LedgerCloseChecks::NO_DRAFTS => 'The draft is for February really']))[0])->toBe('form|ledger.close.blocked');

    // A journal that breaks the books' own check (an unnumbered one: a gap in the year's numbers) blocks too.
    app(PostManualJournal::class)->handle($draft);
    ChecksBooksAfterEach::leaveUnchecked('a hand-written journal breaks the numbering on purpose');
    Postings::handWritten($january, [['5120', 500, 0], ['1100', 0, 500]], numbered: false);
    expect(checklistOf($january)[LedgerCloseChecks::VERIFIED])->toBe([false, true]);
    [$refusal, $replace] = closeRefusal(fn () => app(ClosePeriod::class)->handle($january));
    expect($refusal)->toBe('form|ledger.close.blocked')
        ->and($replace['checks'])->toBe(closeCheckLabel(LedgerCloseChecks::VERIFIED))
        ->and(collect(app(CloseChecklist::class)->run($january))->firstWhere('name', LedgerCloseChecks::VERIFIED)?->message)->not->toBeNull();
});

it('closes a month that passes, with an event row and an audit event; a second close is refused', function (): void {
    [$school, $accountant, $principal, $january] = closeBooks();

    $closed = app(ClosePeriod::class)->handle($january);

    expect($closed->status)->toBe(PeriodStatus::Closed)
        ->and($closed->fresh()?->status)->toBe(PeriodStatus::Closed)
        ->and($closed->closed_by_user_id)->toBe($accountant->id);
    $event = LedgerPeriodEvent::query()->sole();
    expect([$event->fiscal_period_id, $event->action, $event->reason, $event->overrides, $event->by_user_id])->toBe([$january->id, PeriodAction::Closed, null, null, $accountant->id]);
    $audit = AuditEvent::query()->where('action', 'ledger.period.closed')->sole();
    expect([$audit->subject_id, $audit->actor_user_id, $audit->reason])->toBe([$january->id, $accountant->id, null]);

    expect(closeRefusal(fn () => app(ClosePeriod::class)->handle($january))[0])->toBe('period|ledger.period.already_closed')
        ->and(LedgerPeriodEvent::query()->count())->toBe(1);

    // The principal reopens but may not close (D33); no one signed in (a job, the console) runs neither.
    ActsInSchool::signedIn($school, $principal);
    $february = FiscalPeriod::query()->where('starts_on', '2027-02-01')->sole();
    expect(fn () => app(ClosePeriod::class)->handle($february))->toThrow(AuthorizationException::class);
    ActsInSchool::none();
    inSchool($school, function () use ($january, $february): void {
        app()->forgetInstance(AccessContext::class);
        expect(fn () => app(ClosePeriod::class)->handle($february))->toThrow(AuthorizationException::class)
            ->and(fn () => app(ReopenPeriod::class)->handle($january, 'A late receipt'))->toThrow(AuthorizationException::class);
    });
});

it('a month closes only after its last day, by the school\'s clock', function (): void {
    [, , , $january, $february, $march] = closeBooks();
    app(ClosePeriod::class)->handle($january);
    app(ClosePeriod::class)->handle($february);

    // 31 March, 11 pm in Thimphu: March has not ended, though it passes every check. Nothing is written.
    Carbon::setTestNow(CarbonImmutable::parse('2027-03-31 23:00', 'Asia/Thimphu'));
    [$refusal, $replace] = closeRefusal(fn () => app(ClosePeriod::class)->handle($march));
    expect($refusal)->toBe('form|ledger.close.not_ended')
        ->and($replace)->toBe(['month' => 'March 2027', 'day' => '1 Apr 2027'])
        ->and($march->fresh()?->status)->toBe(PeriodStatus::Open)
        ->and(LedgerPeriodEvent::query()->count())->toBe(2);
    // A later month is refused the same way, before its checks are asked (it would be out of order too).
    expect(closeRefusal(fn () => app(ClosePeriod::class)->handle(FiscalPeriod::query()->where('starts_on', '2027-05-01')->sole()))[0])->toBe('form|ledger.close.not_ended');

    // Half past midnight on 1 April in Thimphu (still 31 March in UTC): March has ended and closes.
    Carbon::setTestNow(CarbonImmutable::parse('2027-04-01 00:30', 'Asia/Thimphu'));
    expect(Carbon::now('UTC')->format('Y-m-d'))->toBe('2027-03-31')
        ->and(app(ClosePeriod::class)->handle($march)->status)->toBe(PeriodStatus::Closed);
});

it('a month before the switch-over month is never closed', function (): void {
    Carbon::setTestNow('2026-12-05 10:00:00');
    Banking::books();
    $october = FiscalPeriod::query()->where('starts_on', '2026-10-01')->sole();

    [$refusal, $replace] = closeRefusal(fn () => app(ClosePeriod::class)->handle($october));
    expect($refusal)->toBe('form|ledger.close.before_books')
        ->and($replace)->toBe(['month' => 'October 2026', 'first' => 'November 2026'])
        ->and($october->fresh()?->status)->toBe(PeriodStatus::Open)
        ->and(LedgerPeriodEvent::query()->count())->toBe(0);
});

it('a rejected manual journal draft does not block the close', function (): void {
    [$school, $accountant, $principal, $january] = closeBooks();
    ActsInSchool::signedIn($school, $principal);
    app(SaveSetting::class)->handle(JournalDraft::NEEDS_APPROVAL_SETTING, true);
    ActsInSchool::signedIn($school, $accountant);

    // Rejected (final), discarded (final) and posted (done): none of them waits.
    $rejected = app(SubmitJournalDraft::class)->handle(ManualJournals::stationery('2027-01-20', description: 'Rejected one'));
    ActsInSchool::signedIn($school, $principal);
    app(RejectJournalDraft::class)->handle($rejected, 'Not needed');
    ActsInSchool::signedIn($school, $accountant);
    app(DiscardJournalDraft::class)->handle(ManualJournals::stationery('2027-01-21', description: 'Discarded one'), 'Typed twice');

    // Each status that still waits blocks: a draft, one submitted, one approved.
    $waiting = ManualJournals::stationery('2027-01-22', description: 'Waiting');
    expect(checklistOf($january)[LedgerCloseChecks::NO_DRAFTS])->toBe([false, true]);
    app(SubmitJournalDraft::class)->handle($waiting);
    expect(checklistOf($january)[LedgerCloseChecks::NO_DRAFTS])->toBe([false, true]);
    ActsInSchool::signedIn($school, $principal);
    app(ApproveJournalDraft::class)->handle($waiting);
    ActsInSchool::signedIn($school, $accountant);
    expect(checklistOf($january)[LedgerCloseChecks::NO_DRAFTS])->toBe([false, true]);
    app(PostManualJournal::class)->handle($waiting);

    // A draft dated in February does not hold January.
    ManualJournals::stationery('2027-02-03', description: 'February');

    expect(app(ClosePeriod::class)->handle($january)->status)->toBe(PeriodStatus::Closed);
});

it('cannot close out of order', function (): void {
    [, , , $january, $february, $march] = closeBooks();

    [$refusal, $replace] = closeRefusal(fn () => app(ClosePeriod::class)->handle($february));
    expect($refusal)->toBe('form|ledger.close.blocked')
        ->and($replace['checks'])->toBe(closeCheckLabel(LedgerCloseChecks::EARLIER_CLOSED))
        ->and(checklistOf($march)[LedgerCloseChecks::EARLIER_CLOSED])->toBe([false, true]);

    app(ClosePeriod::class)->handle($january);
    // March still waits for February.
    expect(closeRefusal(fn () => app(ClosePeriod::class)->handle($march))[0])->toBe('form|ledger.close.blocked');
    app(ClosePeriod::class)->handle($february);
    app(ClosePeriod::class)->handle($march);

    expect(FiscalPeriod::query()->where('status', PeriodStatus::Closed)->orderBy('starts_on')->get()->map(fn (FiscalPeriod $month): string => $month->starts_on->toDateString())->all())
        ->toBe(['2027-01-01', '2027-02-01', '2027-03-01'])
        // The switch-over month alone checks the opening.
        ->and(array_key_exists(LedgerCloseChecks::OPENING_SETTLED, checklistOf($february)))->toBeFalse();
});

it('nothing posts into a closed month', function (): void {
    [, , , $january] = closeBooks();
    $draft = ManualJournals::stationery('2027-01-20');
    app(PostManualJournal::class)->handle($draft);
    app(ClosePeriod::class)->handle($january);

    $late = ManualJournals::stationery('2027-01-25', description: 'Too late');
    expect(refusedWith(fn () => Postings::post(Postings::request([Postings::line('5120', Side::Debit, 1_000), Postings::line('1100', Side::Credit, 1_000)], '2027-01-31'))))->toBe('entry_date|ledger.period_closed')
        ->and(refusedWith(fn () => app(PostManualJournal::class)->handle($late)))->toBe('entry_date|ledger.period_closed')
        ->and(Journal::query()->where('fiscal_period_id', $january->id)->count())->toBe(1);
});

it('reopen needs the principal and a reason and is logged', function (): void {
    [$school, $accountant, $principal, $january] = closeBooks();
    app(ClosePeriod::class)->handle($january);

    // The accountant closes but may not reopen.
    expect(fn () => app(ReopenPeriod::class)->handle($january, 'Missed a receipt'))->toThrow(AuthorizationException::class);

    ActsInSchool::signedIn($school, $principal);
    foreach (['', '   '] as $blank) {
        expect(refusedWith(fn () => app(ReopenPeriod::class)->handle($january, $blank)))->toBe('reason|ledger.period.reason_required');
    }
    $reopened = app(ReopenPeriod::class)->handle($january, '  A receipt was missed  ');

    expect([$reopened->status, $reopened->closed_at, $reopened->closed_by_user_id])->toBe([PeriodStatus::Open, null, null])
        ->and($january->fresh()?->status)->toBe(PeriodStatus::Open);
    $event = LedgerPeriodEvent::query()->where('action', PeriodAction::Reopened)->sole();
    expect([$event->reason, $event->by_user_id, $event->overrides])->toBe(['A receipt was missed', $principal->id, null]);
    $audit = AuditEvent::query()->where('action', 'ledger.period.reopened')->sole();
    expect([$audit->subject_id, $audit->actor_user_id, $audit->reason])->toBe([$january->id, $principal->id, 'A receipt was missed'])
        ->and(AuditEvent::query()->where('action', 'ledger.period.updated')->count())->toBe(0);

    // An open month is not reopened.
    expect(refusedWith(fn () => app(ReopenPeriod::class)->handle($january, 'Again')))->toBe('period|ledger.period.not_closed')
        ->and(LedgerPeriodEvent::query()->count())->toBe(2);
});

it('only the latest closed month can be reopened', function (): void {
    [$school, , $principal, $january, $february] = closeBooks();
    app(ClosePeriod::class)->handle($january);
    app(ClosePeriod::class)->handle($february);

    ActsInSchool::signedIn($school, $principal);
    expect(refusedWith(fn () => app(ReopenPeriod::class)->handle($january, 'A receipt was missed')))->toBe('form|ledger.reopen.not_latest')
        ->and($january->fresh()?->status)->toBe(PeriodStatus::Closed);

    app(ReopenPeriod::class)->handle($february, 'A receipt was missed');
    app(ReopenPeriod::class)->handle($january, 'A receipt was missed');

    expect(FiscalPeriod::query()->where('status', PeriodStatus::Closed)->count())->toBe(0);
});

it('a warning is closed over only with a reason, which is kept', function (): void {
    Carbon::setTestNow('2026-12-05 10:00:00');
    Banking::books();
    $november = FiscalPeriod::query()->where('starts_on', '2026-11-01')->sole();
    // Cash on hand used, and a bank deposit not reconciled: two warnings, from the Ledger and from Banking.
    $deposit = Banking::transfer('1010', '1100', 5_000, on: '2026-11-10');
    $warnings = [LedgerCloseChecks::CASH_COUNTED, 'banking.reconciled'];

    $checks = checklistOf($november);
    foreach ($warnings as $name) {
        expect($checks[$name])->toBe([false, false]);
    }

    [$refusal, $replace] = closeRefusal(fn () => app(ClosePeriod::class)->handle($november));
    expect($refusal)->toBe('form|ledger.close.needs_reason')
        ->and($replace['checks'])->toBe(closeCheckLabel(LedgerCloseChecks::CASH_COUNTED).', '.closeCheckLabel('banking.reconciled'));

    // A reason shorter than ten characters (counted once trimmed) is no reason; one warning passed is not both.
    expect(closeRefusal(fn () => app(ClosePeriod::class)->handle($november, [LedgerCloseChecks::CASH_COUNTED => '   Counted.   ', 'banking.reconciled' => 'Bank later, statement not in yet']))[0])->toBe('form|ledger.close.needs_reason')
        ->and(closeRefusal(fn () => app(ClosePeriod::class)->handle($november, [LedgerCloseChecks::CASH_COUNTED => 'Counted Nu. 12,000 on 30 Nov by Sonam']))[0])->toBe('form|ledger.close.needs_reason')
        ->and($november->fresh()?->status)->toBe(PeriodStatus::Open);

    // Reconciled, then in doubt: a match it leaned on is voided. Banking declares it a warning, so a reason passes it.
    [, [$line]] = BankMatches::statement('2026-11-01', '2026-11-30', 5_000, [[5_000, 0, '2026-11-11']]);
    app(MatchByHand::class)->handle($line, [BankMatches::ledgerLine($deposit->id)->id => Money::ngultrum(5_000)]);
    app(CompleteReconciliation::class)->handle(BankStatements::bank(), CarbonImmutable::parse('2026-11-30'));
    expect(checklistOf($november)['banking.reconciled'])->toBe([true, false]);
    Carbon::setTestNow(Carbon::now()->addMinute());
    app(VoidMatch::class)->handle(BankMatch::query()->sole(), 'Wrong entry');
    expect(checklistOf($november)['banking.reconciled'])->toBe([false, false]);

    $overrides = [
        LedgerCloseChecks::CASH_COUNTED => '  Counted Nu. 12,000 on 30 Nov by Sonam  ',
        'banking.reconciled' => 'The match is being redone in December',
        // A reason for a check that passed, or that does not exist, is not kept.
        LedgerCloseChecks::NO_DRAFTS => 'Nothing waits anyway',
        'no.such_check' => 'Typed by mistake here',
    ];
    $closed = app(ClosePeriod::class)->handle($november, $overrides);

    $kept = [LedgerCloseChecks::CASH_COUNTED => 'Counted Nu. 12,000 on 30 Nov by Sonam', 'banking.reconciled' => 'The match is being redone in December'];
    expect($closed->status)->toBe(PeriodStatus::Closed)
        ->and(LedgerPeriodEvent::query()->sole()->overrides)->toEqual($kept);
    $audit = AuditEvent::query()->where('action', 'ledger.period.closed')->sole();
    expect($audit->reason)->toContain('Counted Nu. 12,000 on 30 Nov by Sonam')
        ->and($audit->reason)->toContain('The match is being redone in December')
        ->and($audit->reason)->toContain(closeCheckLabel('banking.reconciled'));
});

it('cash on hand counted at the month\'s end and agreeing with the books passes; Payables fills the answer', function (): void {
    Carbon::setTestNow('2026-12-05 10:00:00');
    Banking::books();
    $november = FiscalPeriod::query()->where('starts_on', '2026-11-01')->sole();
    // Nu. 5,000 drawn from the bank into cash on hand in November.
    Banking::transfer('1100', '1010', 5_000, on: '2026-11-10');
    $cash = fn (): CloseCheckResult => collect(app(CloseChecklist::class)->run($november))->firstWhere('name', LedgerCloseChecks::CASH_COUNTED) ?? throw new LogicException('No cash check.');

    // No count: a warning, as before.
    expect([$cash()->passed, $cash()->blocks])->toBe([false, false])
        ->and($cash()->message)->toContain('has not been reported counted');

    // A count on another day than the month's last is no count of the month's end.
    app(RecordCashCount::class)->handle(LedgerChart::account('1010')->id, CarbonImmutable::parse('2026-11-29'), Money::ngultrum(5_000), null);
    expect($cash()->passed)->toBeFalse();

    // A count on the last day that differs from the books: still a warning, with both figures.
    app(RecordCashCount::class)->handle(LedgerChart::account('1010')->id, CarbonImmutable::parse('2026-11-30'), Money::ngultrum(4_900), 'Short by a hundred');
    expect($cash()->passed)->toBeFalse()
        ->and($cash()->message)->toBe(__('ledger.close.cash_differs', ['account' => LedgerChart::account('1010')->name, 'counted' => 'Nu. 4,900.00', 'ledger' => 'Nu. 5,000.00', 'day' => '30 Nov 2026']));

    // Counted again that day, agreeing: the latest count stands, and the check passes.
    Carbon::setTestNow(Carbon::now()->addMinute());
    app(RecordCashCount::class)->handle(LedgerChart::account('1010')->id, CarbonImmutable::parse('2026-11-30'), Money::ngultrum(5_000), 'Found the hundred');
    expect([$cash()->passed, $cash()->message])->toBe([true, null]);

    // With Payables switched off after use, the counts it recorded still count (final review I-3: a module switched
    // off is still asked, as the subledger ties ask it).
    SchoolModule::query()->where('module_key', 'payables')->update(['enabled_at' => null]);
    app(SchoolModules::class)->forget();
    expect([app(SchoolModules::class)->isOn('payables'), $cash()->passed])->toBe([false, true]);

    // A module never switched on (no row) is not asked: the warning stands as it did.
    SchoolModule::query()->where('module_key', 'payables')->delete();
    app(SchoolModules::class)->forget();
    expect($cash()->passed)->toBeFalse()
        ->and($cash()->message)->toContain('has not been reported counted');
});

it('a statement imported after a completion holds the month in doubt at the close, through Banking\'s check', function (): void {
    Carbon::setTestNow('2026-12-05 10:00:00');
    Banking::books();
    $november = FiscalPeriod::query()->where('starts_on', '2026-11-01')->sole();
    // Bank interest of Nu. 5,000 in November, on the statement, matched and the month reconciled: the check passes.
    $interest = Banking::adjustment(AdjustmentDirection::MoneyIn, 5_000, on: '2026-11-10', description: 'Interest');
    [, [$line]] = BankMatches::statement('2026-11-01', '2026-11-30', 5_000, [[5_000, 0, '2026-11-10']]);
    app(MatchByHand::class)->handle($line, [BankMatches::ledgerLine($interest->id)->id => Money::ngultrum(5_000)]);
    app(CompleteReconciliation::class)->handle(BankStatements::bank(), CarbonImmutable::parse('2026-11-30'));
    expect(checklistOf($november)['banking.reconciled'])->toBe([true, false]);

    // Then another statement ending on 30 Nov brings a charge of 25 Nov the first did not have: in doubt again.
    Carbon::setTestNow(Carbon::now()->addMinute());
    BankMatches::statement('2026-11-20', '2026-11-30', 4_950, [[0, 50, '2026-11-25']], opening: 5_000);
    expect(checklistOf($november)['banking.reconciled'])->toBe([false, false]);

    // A warning, as Banking declares it: refused without a reason, closed over with one, which is kept.
    [$refusal, $replace] = closeRefusal(fn () => app(ClosePeriod::class)->handle($november));
    expect($refusal)->toBe('form|ledger.close.needs_reason')
        ->and($replace['checks'])->toBe(closeCheckLabel('banking.reconciled'));
    app(ClosePeriod::class)->handle($november, ['banking.reconciled' => 'The late charge is entered in December']);
    expect(LedgerPeriodEvent::query()->sole()->overrides)->toBe(['banking.reconciled' => 'The late charge is entered in December']);
});

it('the first month closes only once the opening check is settled', function (): void {
    [, , , $january] = closeBooks();
    // The old books' trial balance typed out by Nu. 10,000: the opening journal leaves it on 3900.
    app(SaveOpeningFigures::class)->handle([
        ['account_id' => LedgerChart::account('1100')->id, 'side' => Side::Debit, 'amount' => Money::ngultrum(100_000)],
        ['account_id' => LedgerChart::account('3100')->id, 'side' => Side::Credit, 'amount' => Money::ngultrum(90_000)],
    ]);
    app(PostOpeningJournal::class)->handle();

    [$refusal, $replace] = closeRefusal(fn () => app(ClosePeriod::class)->handle($january));
    expect($refusal)->toBe('form|ledger.close.blocked')
        ->and($replace['checks'])->toBe(closeCheckLabel(LedgerCloseChecks::OPENING_SETTLED));

    // Reversed, typed again to balance and posted: the check settles and January closes.
    app(ReverseJournal::class)->handle(OpeningReads::inForce()['journal_id'] ?? '', 'The figures were typed wrong');
    app(SaveOpeningFigures::class)->handle([
        ['account_id' => LedgerChart::account('1100')->id, 'side' => Side::Debit, 'amount' => Money::ngultrum(100_000)],
        ['account_id' => LedgerChart::account('3100')->id, 'side' => Side::Credit, 'amount' => Money::ngultrum(100_000)],
    ]);
    app(PostOpeningJournal::class)->handle();
    expect(OpeningReads::settled())->toBeTrue()
        ->and(app(ClosePeriod::class)->handle($january)->status)->toBe(PeriodStatus::Closed);
});

it('a module never switched on adds nothing to the checklist', function (): void {
    [, , , $january] = closeBooks();
    expect(array_filter(array_keys(checklistOf($january)), fn (string $name): bool => str_starts_with($name, 'fees.')))->toBe([]);

    // Switched on, its checks are asked too.
    SchoolModule::query()->create(['module_key' => 'fees', 'enabled_at' => now()]);
    app(SchoolModules::class)->forget();
    expect(array_keys(checklistOf($january)))->toContain(FeesCloseChecks::NAME, FeesCloseChecks::APPROVALS_WAITING, FeesCloseChecks::AWAY_WAITING);
});

it('a module switched off after use still has its blocking checks asked (final review I-3)', function (): void {
    // March 2026, the switch-over month, with Fees on and both students' March tuition not yet generated.
    Carbon::setTestNow('2026-11-15 10:00:00');
    ['school' => $school, 'section' => $section, 'accountant' => $accountant] = FeeDues::school();
    FeeEnrolments::enrol($section);
    FeeEnrolments::enrol($section, 'Karma');
    $march = FiscalPeriod::query()->where('starts_on', '2026-03-01')->sole();
    expect(checklistOf($march)[FeesCloseChecks::NAME])->toBe([false, true]);

    // The school admin switches Fees off; its row stays, with no enabled_at.
    ActsInSchool::signedIn($school, ActsInSchool::setupAdmin($school));
    app(SwitchModule::class)->handle('fees', false);
    ActsInSchool::signedIn($school, $accountant);
    expect(app(SchoolModules::class)->isOn('fees'))->toBeFalse();

    // Fees' blocking items are still asked, and the dues still waiting still hold March.
    $checklist = checklistOf($march);
    expect($checklist[FeesCloseChecks::NAME])->toBe([false, true])
        ->and($checklist[FeesCloseChecks::AWAY_WAITING])->toBe([true, true])
        ->and($checklist)->toHaveKey(FeesCloseChecks::APPROVALS_WAITING);
    [$refusal, $replace] = closeRefusal(fn () => app(ClosePeriod::class)->handle($march));
    expect($refusal)->toBe('form|ledger.close.blocked')
        ->and($replace['checks'])->toBe(closeCheckLabel(FeesCloseChecks::NAME))
        ->and($march->refresh()->status)->toBe(PeriodStatus::Open);
});

it('a refund waiting for approval warns at the close', function (): void {
    Carbon::setTestNow('2026-11-15 10:00:00');
    ['line' => $line] = FeeRefunds::school();
    $november = FiscalPeriod::query()->where('starts_on', '2026-11-01')->sole();
    $october = FiscalPeriod::query()->where('starts_on', '2026-10-01')->sole();
    $approvals = fn (FiscalPeriod $month): CloseCheckResult => collect(app(CloseChecklist::class)->run($month))->firstWhere('name', FeesCloseChecks::APPROVALS_WAITING) ?? throw new LogicException('No approvals check.');

    expect($approvals($november)->passed)->toBeTrue();
    FeeRefunds::request($line);

    // The accountant who asked sees it too (it is not their decision, but it is waiting); a warning, never a block.
    $warning = $approvals($november);
    expect([$warning->passed, $warning->blocks])->toBe([false, false])
        ->and($warning->message)->toBe(trans_choice('fees.close.approvals_waiting', 1, ['count' => 1]))
        // Dated in November (the day it was asked for, in the school's time): October is not held by it.
        ->and($approvals($october)->passed)->toBeTrue();
});

it('payment proof dated in the month and still waiting warns at the close, never blocks (owner decision D6)', function (): void {
    Carbon::setTestNow('2026-11-15 10:00:00');
    FeeDues::school();
    $march = FiscalPeriod::query()->where('starts_on', '2026-03-01')->sole();
    $claims = fn (FiscalPeriod $month): CloseCheckResult => collect(app(CloseChecklist::class)->run($month))->firstWhere('name', FeesCloseChecks::CLAIMS_WAITING) ?? throw new LogicException('No payment proof check.');
    expect($claims($march)->passed)->toBeTrue();

    // Two waiting, paid on the first and the last day of March; one paid on 1 April, one checked already in March.
    FeePaymentClaim::factory()->create(['paid_on' => '2026-03-01']);
    FeePaymentClaim::factory()->create(['paid_on' => '2026-03-31']);
    FeePaymentClaim::factory()->create(['paid_on' => '2026-04-01']);
    FeePaymentClaim::factory()->rejected()->create(['paid_on' => '2026-03-10']);
    // One confirmed in March, and one waiting in March at another school (D1 review M3, M4): neither counts.
    FeePaymentClaim::factory()->confirmed(FeePayment::factory()->createOne())->create(['paid_on' => '2026-03-12']);
    $other = School::factory()->createOne();
    inSchool($other, fn () => FeePaymentClaim::factory()->create(['paid_on' => '2026-03-20']));
    expect(inSchool($other, fn (): int => FeePaymentClaim::query()->where('status', 'waiting')->count()))->toBe(1);
    $warning = $claims($march);
    expect([$warning->passed, $warning->blocks])->toBe([false, false])
        ->and($warning->message)->toBe(trans_choice('fees.close.claims_waiting', 2, ['count' => 2]))
        ->and(closeCheckLabel(FeesCloseChecks::CLAIMS_WAITING))->not->toBe('ledger.close.check.'.FeesCloseChecks::CLAIMS_WAITING)
        ->and($claims(FiscalPeriod::query()->where('starts_on', '2026-04-01')->sole())->message)->toBe(trans_choice('fees.close.claims_waiting', 1, ['count' => 1]))
        ->and($claims(FiscalPeriod::query()->where('starts_on', '2026-02-01')->sole())->passed)->toBeTrue();

    // The close asks for a reason, as for any warning, and then goes through with the proof still waiting.
    [$refusal, $replace] = closeRefusal(fn () => app(ClosePeriod::class)->handle($march));
    expect($refusal)->toBe('form|ledger.close.needs_reason')
        ->and($replace['checks'])->toBe(closeCheckLabel(FeesCloseChecks::CLAIMS_WAITING))
        ->and(app(ClosePeriod::class)->handle($march, [FeesCloseChecks::CLAIMS_WAITING => 'Proof checked against the bank next month'])->status)->toBe(PeriodStatus::Closed);
});

it('months before the switch-over month do not block the first close', function (): void {
    Carbon::setTestNow('2026-12-05 10:00:00');
    Banking::books();
    $november = FiscalPeriod::query()->where('starts_on', '2026-11-01')->sole();

    // January to October 2026 are open and hold nothing; November is the first month to close.
    expect(FiscalPeriod::query()->where('starts_on', '<', '2026-11-01')->where('status', PeriodStatus::Open)->count())->toBe(10)
        ->and(checklistOf($november)[LedgerCloseChecks::EARLIER_CLOSED])->toBe([true, true])
        ->and(checklistOf($november)[LedgerCloseChecks::OPENING_SETTLED])->toBe([true, true])
        ->and(app(ClosePeriod::class)->handle($november)->status)->toBe(PeriodStatus::Closed)
        ->and(checklistOf(FiscalPeriod::query()->where('starts_on', '2026-12-01')->sole())[LedgerCloseChecks::EARLIER_CLOSED])->toBe([true, true]);
});

it('the checklist runs after the lock, inside the close', function (): void {
    [, , , $january] = closeBooks();

    // The screen's earlier look passes; a draft saved after it is still seen by the close.
    expect(checklistOf($january)[LedgerCloseChecks::NO_DRAFTS])->toBe([true, true]);
    ManualJournals::stationery('2027-01-20');
    expect(closeRefusal(fn () => app(ClosePeriod::class)->handle($january))[0])->toBe('form|ledger.close.blocked');

    // In the close's own transaction: the period FOR UPDATE first, then the earlier months FOR SHARE, then the checks.
    $queries = [];
    DB::listen(function ($query) use (&$queries): void {
        $queries[] = $query->sql;
    });
    closeRefusal(fn () => app(ClosePeriod::class)->handle($january));
    $lock = array_key_first(array_filter($queries, fn (string $sql): bool => str_contains($sql, 'from "fiscal_periods"') && str_ends_with(rtrim($sql), 'for update')));
    $drafts = array_key_first(array_filter($queries, fn (string $sql): bool => str_contains($sql, 'journal_drafts')));
    expect($lock)->not->toBeNull()
        ->and($drafts)->not->toBeNull()
        ->and($lock)->toBeLessThan($drafts ?? 0);
});
