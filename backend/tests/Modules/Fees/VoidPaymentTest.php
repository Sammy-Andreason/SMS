<?php

declare(strict_types=1);

use App\Modules\Fees\Actions\ApplyAdvance;
use App\Modules\Fees\Actions\ReleaseAllocation;
use App\Modules\Fees\Actions\RenderReceipt;
use App\Modules\Fees\Actions\ReprintReceipt;
use App\Modules\Fees\Actions\VoidPayment;
use App\Modules\Fees\Documents\VoidReceiptPdf;
use App\Modules\Fees\DuplicateWarningKind;
use App\Modules\Fees\Jobs\RenderDocumentJob;
use App\Modules\Fees\Models\FeeAllocation;
use App\Modules\Fees\Models\FeeCharge;
use App\Modules\Fees\Models\FeePayment;
use App\Modules\Fees\PaymentMethod;
use App\Modules\Fees\Queries\DuplicateReference;
use App\Modules\Fees\Queries\Outstanding;
use App\Modules\Ledger\Actions\ClosePeriod;
use App\Modules\Ledger\Contracts\PartyBalances;
use App\Modules\Ledger\Contracts\PartyKind;
use App\Modules\Ledger\Contracts\Poster;
use App\Modules\Ledger\Contracts\SourceJournals;
use App\Modules\Ledger\Models\FiscalPeriod;
use App\Modules\Ledger\Models\Journal;
use App\Platform\Audit\Models\AuditEvent;
use App\Platform\Authorization\Role;
use App\Platform\Files\FileStore;
use App\Platform\Files\Models\StoredFile;
use App\Platform\Http\FieldError;
use App\Platform\Tenancy\Models\School;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Smalot\PdfParser\Parser;
use Tests\Support\ActsInSchool;
use Tests\Support\FeeDues;
use Tests\Support\FeePayments;
use Tests\Support\LockOrder;

/*
 * Voiding a payment (design 3.14, 4.4 notes, 5.2; D20, D51: a bounced cheque is a voided payment): every allocation
 * still in force released, every journal of the payment reversed (its P6, each later P8 of its lines, each P9 of a
 * release made while it stood), the void columns set once, together, and `fees.payment.voided` written with the
 * reason. The receipt number is kept; the bank journal number is free again. The accountant may void on the school
 * day it was recorded (fees.payment.record); after it only the principal (fees.payment.void).
 */

beforeEach(function (): void {
    Carbon::setTestNow('2026-11-15 10:00:00');
});

afterEach(function (): void {
    Carbon::setTestNow();
    ActsInSchool::none();
});

/**
 * The journals of a source, as [event, entry date, kind], in the order posted.
 *
 * @return list<array{string, string, string}>
 */
function vpJournals(string $sourceType, string $sourceId): array
{
    return array_values(Journal::query()->where('source_type', $sourceType)->where('source_id', $sourceId)->orderBy('journal_seq')->get()
        ->map(fn (Journal $journal): array => [$journal->source_event, $journal->entry_date->toDateString(), $journal->kind->value])->all());
}

/**
 * What the books say a student owes (receivable) and holds (advance), formatted.
 *
 * @return array{string, string}
 */
function vpBooks(string $studentId): array
{
    $balances = app(PartyBalances::class);

    return [
        $balances->balance('fees.receivable', PartyKind::Student, $studentId)->format(),
        $balances->balance('fees.advance', PartyKind::Student, $studentId)->format(),
    ];
}

/** Signs a principal of $school in. */
function vpPrincipal(School $school): void
{
    ActsInSchool::signedIn($school, ActsInSchool::userWithRole($school, Role::Principal));
}

it('voiding reverses the journal and frees the journal number', function (): void {
    ['pema' => $pema, 'accountant' => $accountant] = FeePayments::school();
    $payment = FeePayments::record([[$pema->student_id, 20_000]]);
    $march = FeeCharge::query()->sole();
    expect(Outstanding::of([$march])[$march->id]->format())->toBe('Nu. 0.00')
        ->and(vpBooks($pema->student_id))->toBe(['Nu. 0.00', 'Nu. 6,000.00']);

    app(VoidPayment::class)->handle($payment, '  Entered against the wrong student  ');

    $payment->refresh();
    // The void columns, set together; the receipt number kept.
    expect($payment->voided_at?->toDateTimeString())->toBe('2026-11-15 10:00:00')
        ->and($payment->voided_by_user_id)->toBe($accountant->id)
        ->and($payment->void_reason)->toBe('Entered against the wrong student')
        ->and($payment->receipt_no)->toBe('RCT-2026-000001')
        // The payment's journal reversed, on its own date (March is open), under its own source event.
        ->and(vpJournals('fees.payment', $payment->id))->toBe([['recorded', '2026-03-12', 'normal'], ['voided', '2026-03-12', 'reversal']])
        // Its allocation released, with no journal of its own: March is owed again, and nothing is held.
        ->and(FeeAllocation::query()->whereNotNull('releases_allocation_id')->get()->map(fn (FeeAllocation $a): array => [$a->amount->format(), $a->allocated_on->toDateString(), $a->at_receipt])->all())
        ->toBe([['Nu. 14,000.00', '2026-03-12', false]])
        ->and(Outstanding::of([$march])[$march->id]->format())->toBe('Nu. 14,000.00')
        ->and(Outstanding::advancePerStudent())->toBe([])
        ->and(vpBooks($pema->student_id))->toBe(['Nu. 14,000.00', 'Nu. 0.00']);

    $event = AuditEvent::query()->where('action', VoidPayment::AUDIT)->sole();
    expect($event->subject_id)->toBe($payment->id)
        ->and($event->reason)->toBe('Entered against the wrong student')
        ->and($event->after)->toMatchArray(['receipt_no' => 'RCT-2026-000001', 'amount' => 2_000_000, 'released' => 1, 'reversed' => 1]);

    // MB-1001 on the bank is free again: the same number is recorded, and only warns of the voided one.
    $again = FeePayments::record([[$pema->student_id, 14_000]]);
    expect($again->receipt_no)->toBe('RCT-2026-000002');
});

it('the same number on a voided payment is allowed', function (): void {
    ['pema' => $pema] = FeePayments::school();
    $first = FeePayments::record([[$pema->student_id, 14_000]], ref: 'MB-5005');
    app(VoidPayment::class)->handle($first, 'The parent\'s transfer was reversed');

    $finding = DuplicateReference::lookup(FeePayments::account(), PaymentMethod::Mbob, 'mb 5005');
    expect($finding->refusal)->toBeNull()
        ->and(array_map(fn ($warning) => $warning->kind, $finding->warnings))->toBe([DuplicateWarningKind::Voided]);

    $second = FeePayments::record([[$pema->student_id, 14_000]], ref: 'MB-5005');
    expect($second->voided_at)->toBeNull()
        ->and(FeePayment::query()->where('bank_ref_key', 'MB5005')->count())->toBe(2);
});

it('the accountant cannot void yesterday\'s payment', function (): void {
    ['pema' => $pema] = FeePayments::school();
    $payment = FeePayments::record([[$pema->student_id, 14_000]]);

    Carbon::setTestNow('2026-11-16 10:00:00');
    expect(fn () => app(VoidPayment::class)->handle($payment, 'Entered twice'))->toThrow(AuthorizationException::class)
        ->and($payment->refresh()->voided_at)->toBeNull()
        ->and(app(VoidPayment::class)->allows($payment))->toBeFalse();
});

it('the school day is Thimphu\'s, not the server\'s', function (): void {
    ['pema' => $pema] = FeePayments::school();

    // Recorded at 23:30 in Thimphu (17:30 UTC); half past midnight there is the next school day, though not in UTC.
    Carbon::setTestNow('2026-11-15 17:30:00');
    $late = FeePayments::record([[$pema->student_id, 100]], ref: 'MB-1');
    Carbon::setTestNow('2026-11-15 18:30:00');
    expect(app(VoidPayment::class)->allows($late))->toBeFalse()
        ->and(fn () => app(VoidPayment::class)->handle($late, 'Entered twice'))->toThrow(AuthorizationException::class);

    // Recorded at 01:00 in Thimphu (19:00 UTC the day before) and voided at 11:00 there: the same school day.
    Carbon::setTestNow('2026-11-15 19:00:00');
    $early = FeePayments::record([[$pema->student_id, 100]], ref: 'MB-2');
    Carbon::setTestNow('2026-11-16 05:00:00');
    expect(app(VoidPayment::class)->allows($early))->toBeTrue();
    app(VoidPayment::class)->handle($early, 'Entered twice');
    expect($early->refresh()->voided_at)->not->toBeNull();
});

it('the principal can void a payment of an earlier day', function (): void {
    ['school' => $school, 'pema' => $pema] = FeePayments::school();
    $payment = FeePayments::record([[$pema->student_id, 14_000]]);

    Carbon::setTestNow('2026-11-20 10:00:00');
    vpPrincipal($school);
    expect(app(VoidPayment::class)->allows($payment))->toBeTrue();
    app(VoidPayment::class)->handle($payment, 'The cheque bounced');

    // March is still open: the reversal is dated with the payment, on 12 March.
    expect($payment->refresh()->void_reason)->toBe('The cheque bounced')
        ->and(vpJournals('fees.payment', $payment->id))->toBe([['recorded', '2026-03-12', 'normal'], ['voided', '2026-03-12', 'reversal']]);
});

it('a payment of a closed month is reversed on today\'s date', function (): void {
    ['school' => $school, 'pema' => $pema] = FeePayments::school();
    $payment = FeePayments::record([[$pema->student_id, 14_000]]);
    app(ClosePeriod::class)->handle(FiscalPeriod::query()->where('starts_on', '2026-03-01')->sole());

    vpPrincipal($school);
    app(VoidPayment::class)->handle($payment, 'The cheque bounced');

    expect(vpJournals('fees.payment', $payment->id))->toBe([['recorded', '2026-03-12', 'normal'], ['voided', '2026-11-15', 'reversal']])
        ->and(FeeAllocation::query()->whereNotNull('releases_allocation_id')->sole()->allocated_on->toDateString())->toBe('2026-11-15')
        ->and(vpBooks($pema->student_id))->toBe(['Nu. 14,000.00', 'Nu. 0.00']);
});

it('a void needs a reason', function (): void {
    ['pema' => $pema] = FeePayments::school();
    $payment = FeePayments::record([[$pema->student_id, 14_000]]);

    // Blank, or longer than any other reason may be (phase C review M15: it prints on the VOID receipt).
    foreach (['', "  \n ", str_repeat('x', 256)] as $blank) {
        expect(refusedWith(fn () => app(VoidPayment::class)->handle($payment, $blank)))->toBe('reason|fees.payment.void.reason_required');
    }
    expect($payment->refresh()->voided_at)->toBeNull()
        ->and(DB::table('journals')->where('kind', 'reversal')->count())->toBe(0);
});

it('a payment is voided once', function (): void {
    ['pema' => $pema] = FeePayments::school();
    $payment = FeePayments::record([[$pema->student_id, 14_000]]);
    $stale = FeePayment::query()->findOrFail($payment->id);
    app(VoidPayment::class)->handle($payment, 'Entered twice');

    // A second void (a second click, or a page that still showed it standing) finds it voided under the lock.
    expect(fn () => app(VoidPayment::class)->handle($stale, 'Entered twice'))->toThrow(FieldError::class, 'fees.payment.void.already_voided')
        ->and(DB::table('journals')->where('kind', 'reversal')->count())->toBe(1)
        ->and(AuditEvent::query()->where('action', VoidPayment::AUDIT)->count())->toBe(1);
});

it('voiding reverses every later advance-applied journal of the payment', function (): void {
    ['pema' => $pema] = FeePayments::school();
    // Nu. 30,000 on 12 March: March's Nu. 14,000, and Nu. 16,000 held. April and May take it later (P8).
    $payment = FeePayments::record([[$pema->student_id, 30_000]]);
    FeeDues::generate($pema, '2026-04-01');
    FeeDues::generate($pema, '2026-05-01');
    $applied = array_values(FeeAllocation::query()->where('at_receipt', false)->orderBy('id')->get()->all());
    expect(array_map(fn (FeeAllocation $a): string => $a->amount->format(), $applied))->toBe(['Nu. 14,000.00', 'Nu. 2,000.00'])
        ->and(vpBooks($pema->student_id))->toBe(['Nu. 12,000.00', 'Nu. 0.00']);

    // April's month is closed meanwhile: its P8 is reversed on today's date, May's on its own.
    app(ClosePeriod::class)->handle(FiscalPeriod::query()->where('starts_on', '2026-04-01')->sole());
    app(VoidPayment::class)->handle($payment, 'The transfer was for another school');

    expect(vpJournals('fees.payment', $payment->id))->toBe([['recorded', '2026-03-12', 'normal'], ['voided', '2026-03-12', 'reversal']])
        ->and(vpJournals('fees.allocation', $applied[0]->id))->toBe([['applied', '2026-04-01', 'normal'], ['voided', '2026-11-15', 'reversal']])
        ->and(vpJournals('fees.allocation', $applied[1]->id))->toBe([['applied', '2026-05-01', 'normal'], ['voided', '2026-05-01', 'reversal']])
        // Each release is dated as the reversal of the journal that made its allocation.
        ->and(FeeAllocation::query()->whereNotNull('releases_allocation_id')->orderBy('id')->get()->map(fn (FeeAllocation $a): array => [$a->amount->format(), $a->allocated_on->toDateString()])->all())
        ->toBe([['Nu. 14,000.00', '2026-03-12'], ['Nu. 14,000.00', '2026-11-15'], ['Nu. 2,000.00', '2026-05-01']])
        // March, April and May are all owed again, and the books say so.
        ->and(Outstanding::totals(Outstanding::openCharges([$pema->student_id]))[$pema->student_id]->format())->toBe('Nu. 42,000.00')
        ->and(vpBooks($pema->student_id))->toBe(['Nu. 42,000.00', 'Nu. 0.00']);

    // The reversals are numbered in the order of their dates: 12 March, 1 May, then today.
    $reversals = DB::select("select entry_date::text as entry_date from journals where kind = 'reversal' order by journal_no");
    expect(array_column($reversals, 'entry_date'))->toBe(['2026-03-12', '2026-05-01', '2026-11-15']);
});

it('voiding a payment reverses a release made while it stood', function (): void {
    ['pema' => $pema] = FeePayments::school();
    $payment = FeePayments::record([[$pema->student_id, 20_000]]);
    $atReceipt = FeeAllocation::query()->sole();
    app(ReleaseAllocation::class)->handle($atReceipt, 'March cancelled');
    $release = FeeAllocation::query()->whereNotNull('releases_allocation_id')->sole();
    expect(vpBooks($pema->student_id))->toBe(['Nu. 14,000.00', 'Nu. 20,000.00']);

    app(VoidPayment::class)->handle($payment, 'Entered twice');

    // P6 and the P9 both reversed; the released allocation is released by nothing more.
    expect(vpJournals('fees.allocation', $release->id))->toBe([['released', '2026-11-15', 'normal'], ['voided', '2026-11-15', 'reversal']])
        ->and(FeeAllocation::query()->whereNotNull('releases_allocation_id')->count())->toBe(1)
        ->and(vpBooks($pema->student_id))->toBe(['Nu. 14,000.00', 'Nu. 0.00']);
});

it('takes its locks in the plan\'s order', function (): void {
    ['pema' => $pema] = FeePayments::school();
    $payment = FeePayments::record([[$pema->student_id, 14_000]]);

    $locks = LockOrder::record(fn () => app(VoidPayment::class)->handle($payment, 'Entered twice'));

    // Design 5.5: the student, every fee enrolment, the payment (step 6), then the month (step 7) before any number.
    expect(array_slice($locks, 0, 4))->toBe(['students key share', 'fee_enrolments update', 'fee_payments update', 'fiscal_periods share']);
});

it('a voided receipt reprints marked VOID and keeps its number', function (): void {
    ['pema' => $pema, 'school' => $school] = FeePayments::school();
    $payment = FeePayments::record([[$pema->student_id, 14_000]]);
    app(RenderReceipt::class)->handle($payment);
    $stored = StoredFile::query()->findOrFail($payment->refresh()->receipt_file_id);
    $original = app(FileStore::class)->contents($stored);

    app(VoidPayment::class)->handle($payment, 'Bounced');

    $text = implode("\n", array_map(fn ($page): string => $page->getText(), (new Parser)->parseContent(app(VoidReceiptPdf::class)->render($payment->refresh()))->getPages()));
    expect($text)->toContain('VOID')
        ->and($text)->toContain('RCT-2026-000001')
        ->and($text)->toContain('Voided on 15 Nov 2026')->and($text)->toContain('Bounced')
        ->and($text)->toContain('Tuition, March 2026')
        // The stored original is kept as it was (plan N4): the VOID copy is rendered on demand, never stored.
        ->and($payment->receipt_file_id)->toBe($stored->id)
        ->and(app(FileStore::class)->contents($stored))->toBe($original)
        ->and(StoredFile::query()->count())->toBe(1);

    // The print route serves the VOID copy for a voided payment, not the stored original.
    $response = http()->get(route('fees.payments.print', ['school' => $school, 'payment' => $payment]));
    $response->assertOk()->assertHeader('Content-Type', 'application/pdf');
    $bytes = (string) $response->getContent();
    $printed = implode("\n", array_map(fn ($page): string => $page->getText(), (new Parser)->parseContent($bytes)->getPages()));
    expect($printed)->toContain('VOID')->and($bytes)->not->toBe($original);
});

it('support cannot void a payment', function (): void {
    ['school' => $school, 'pema' => $pema] = FeePayments::school();
    $payment = FeePayments::record([[$pema->student_id, 14_000]]);

    // Support (Review Focus 9), the school admin and a facilitator, on the day itself too.
    ActsInSchool::none();
    ActsInSchool::asSupport($school);
    expect(fn () => app(VoidPayment::class)->handle($payment, 'Entered twice'))->toThrow(AuthorizationException::class);
    foreach ([Role::SchoolAdmin, Role::Facilitator] as $role) {
        ActsInSchool::none();
        ActsInSchool::signedIn($school, ActsInSchool::userWithRole($school, $role));
        expect(fn () => app(VoidPayment::class)->handle($payment, 'Entered twice'))->toThrow(AuthorizationException::class)
            ->and(app(VoidPayment::class)->allows($payment))->toBeFalse();
    }
    expect($payment->refresh()->voided_at)->toBeNull()
        ->and(app(SourceJournals::class)->journal('fees.payment', $payment->id, 'voided'))->toBeNull();
});

it('voiding after a release and a new advance applied reverses all three', function (): void {
    ['pema' => $pema] = FeePayments::school();
    $payment = FeePayments::record([[$pema->student_id, 20_000]]);
    app(ReleaseAllocation::class)->handle(FeeAllocation::query()->sole(), 'March cancelled');
    // The released Nu. 14,000 is advance again, and goes back on March (P8).
    app(ApplyAdvance::class)->handle($pema->student_id, CarbonImmutable::parse('2026-11-15'));
    expect(vpBooks($pema->student_id))->toBe(['Nu. 0.00', 'Nu. 6,000.00']);

    app(VoidPayment::class)->handle($payment, 'Entered twice');

    expect(DB::table('journals')->where('kind', 'reversal')->count())->toBe(3)
        ->and(vpBooks($pema->student_id))->toBe(['Nu. 14,000.00', 'Nu. 0.00']);
});

it('voiding after advance applied and that allocation released reverses all three', function (): void {
    ['pema' => $pema] = FeePayments::school();
    $payment = FeePayments::record([[$pema->student_id, 30_000]]);
    FeeDues::generate($pema, '2026-04-01');
    app(ReleaseAllocation::class)->handle(FeeAllocation::query()->where('at_receipt', false)->sole(), 'April cancelled');
    expect(vpBooks($pema->student_id))->toBe(['Nu. 14,000.00', 'Nu. 16,000.00']);

    app(VoidPayment::class)->handle($payment, 'Entered twice');

    expect(DB::table('journals')->where('kind', 'reversal')->count())->toBe(3)
        ->and(vpBooks($pema->student_id))->toBe(['Nu. 28,000.00', 'Nu. 0.00']);
});

it('locks the months of its reversals in date order, today\'s last', function (): void {
    ['pema' => $pema] = FeePayments::school();
    $payment = FeePayments::record([[$pema->student_id, 30_000]]);
    FeeDues::generate($pema, '2026-04-01');
    FeeDues::generate($pema, '2026-05-01');
    app(ClosePeriod::class)->handle(FiscalPeriod::query()->where('starts_on', '2026-04-01')->sole());

    // The day each share lock on a month asks for, in the order taken (design 5.5 step 7, before step 8; carry C7b N2).
    $days = [];
    DB::listen(function (QueryExecuted $query) use (&$days): void {
        if (str_contains($query->sql, 'from "fiscal_periods"') && preg_match('/for share\s*$/', $query->sql) === 1) {
            $bound = $query->bindings[0] ?? '';
            $day = substr($bound instanceof DateTimeInterface ? $bound->format('Y-m-d') : (is_string($bound) ? $bound : ''), 0, 10);
            if (end($days) !== $day) {
                $days[] = $day;
            }
        }
    });
    app(VoidPayment::class)->handle($payment, 'Entered twice');

    // March and May (open) on their own days, April's reversal on today's: never back to an earlier month.
    // The first locks are the void's own; after them the Poster locks each reversal's month again as it posts it.
    expect(array_slice($days, 0, 3))->toBe(['2026-03-12', '2026-05-01', '2026-11-15']);
});

it('a voided payment stores no unmarked original, and its reprint is the VOID copy', function (): void {
    ['pema' => $pema] = FeePayments::school();
    // Its in-request render failed (none is stored), then it is voided.
    $payment = FeePayments::record([[$pema->student_id, 14_000]]);
    app(VoidPayment::class)->handle($payment, 'Bounced');

    (new RenderDocumentJob($payment->id))->handle(app(RenderReceipt::class));
    expect(app(RenderReceipt::class)->store($payment->refresh()))->toBeNull()
        ->and(app(ReprintReceipt::class)->handle($payment))->toBeNull()
        ->and($payment->refresh()->receipt_file_id)->toBeNull()
        ->and(StoredFile::query()->count())->toBe(0)
        ->and(AuditEvent::query()->where('action', ReprintReceipt::AUDIT)->sole()->after)->toEqual(['receipt_no' => 'RCT-2026-000001', 'void' => true]);
});
