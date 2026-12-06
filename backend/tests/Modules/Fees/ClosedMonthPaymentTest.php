<?php

declare(strict_types=1);

use App\Modules\Fees\Actions\RecordPayment;
use App\Modules\Fees\Models\FeeAllocation;
use App\Modules\Fees\Models\FeePayment;
use App\Modules\Fees\Posting\PaymentRecorded;
use App\Modules\Ledger\Actions\ClosePeriod;
use App\Modules\Ledger\Contracts\SourceJournals;
use App\Modules\Ledger\Models\FiscalPeriod;
use App\Modules\Ledger\Models\Journal;
use App\Platform\Audit\Models\AuditEvent;
use Illuminate\Support\Carbon;
use Tests\Support\ActsInSchool;
use Tests\Support\FeePayments;

/*
 * A payment whose bank date falls in a closed month (design 5.4, D19): refused on its date, and, when the clerk asks,
 * entered into the books on today's date, the bank's date kept on the receipt and for matching. A closed month is
 * never posted into (Review Focus 6).
 */

beforeEach(function (): void {
    Carbon::setTestNow('2026-11-15 10:00:00');
});

afterEach(function (): void {
    Carbon::setTestNow();
    ActsInSchool::none();
});

function cmClose(string $month): void
{
    app(ClosePeriod::class)->handle(FiscalPeriod::query()->where('starts_on', $month)->sole());
}

it('a payment dated in a closed month is refused, then posts on today\'s date', function (): void {
    ['pema' => $pema] = FeePayments::school();
    cmClose('2026-03-01');

    // Refused on the bank's date, with nothing written and no receipt number taken.
    expect(refusedWith(fn () => FeePayments::record([[$pema->student_id, 14_000]])))->toBe('received_on|fees.payment.period_closed')
        ->and(FeePayment::query()->count())->toBe(0);

    // "Post on today's date instead": the bank's date on the receipt, today's in the books.
    $payment = FeePayments::record([[$pema->student_id, 14_000]], postOnToday: true);
    $journal = app(SourceJournals::class)->journal(PaymentRecorded::SOURCE_TYPE, $payment->id, PaymentRecorded::EVENT);

    expect($payment->receipt_no)->toBe('RCT-2026-000001')
        ->and([$payment->received_on->toDateString(), $payment->entry_date->toDateString()])->toBe(['2026-03-12', '2026-11-15'])
        ->and(Journal::query()->whereKey($journal?->id)->sole()->entry_date->toDateString())->toBe('2026-11-15')
        // March's tuition settled, on the day the books see the money.
        ->and(FeeAllocation::query()->sole()->allocated_on->toDateString())->toBe('2026-11-15')
        ->and(AuditEvent::query()->where('action', RecordPayment::AUDIT)->sole()->after)->toMatchArray(['received_on' => '2026-03-12', 'entry_date' => '2026-11-15'])
        // Nothing went into March.
        ->and(Journal::query()->where('entry_date', '>=', '2026-03-01')->where('entry_date', '<=', '2026-03-31')->count())->toBe(1);
});

it('posts on the bank\'s date when its month is open, whatever the clerk asked', function (): void {
    ['pema' => $pema] = FeePayments::school();

    $payment = FeePayments::record([[$pema->student_id, 14_000]], postOnToday: true);

    expect([$payment->received_on->toDateString(), $payment->entry_date->toDateString()])->toBe(['2026-03-12', '2026-03-12']);
});

it('refuses on today\'s date when today\'s month is closed too', function (): void {
    ['pema' => $pema] = FeePayments::school();
    Carbon::setTestNow('2026-12-02 10:00:00');
    cmClose('2026-03-01');
    cmClose('2026-12-01');

    // Only the principal reopening a month helps then; the books' own refusal, on the entry date.
    expect(refusedWith(fn () => FeePayments::record([[$pema->student_id, 14_000]], postOnToday: true)))->toBe('entry_date|ledger.period_closed')
        // Dated today itself, with the box ticked: the same, not the message that asks for the box.
        ->and(refusedWith(fn () => FeePayments::record([[$pema->student_id, 14_000]], on: '2026-12-02', postOnToday: true)))->toBe('entry_date|ledger.period_closed')
        // Dated today without it: the bank's month is closed, so the clean message.
        ->and(refusedWith(fn () => FeePayments::record([[$pema->student_id, 14_000]], on: '2026-12-02')))->toBe('received_on|fees.payment.period_closed')
        ->and(FeePayment::query()->count())->toBe(0);
});

it('a double submit after the month closed still returns the receipt', function (): void {
    ['pema' => $pema] = FeePayments::school();
    $in = FeePayments::input([[$pema->student_id, 14_000]]);
    $first = app(RecordPayment::class)->handle($in);
    cmClose('2026-03-01');

    expect(app(RecordPayment::class)->handle($in)->id)->toBe($first->id)
        ->and(FeePayment::query()->count())->toBe(1);
});

it('refuses a date in no month of the books as not yet in them, on the bank\'s date or on today\'s', function (): void {
    ['pema' => $pema] = FeePayments::school();
    $s = $pema->student_id;
    // The books run to December 2027; nobody has made 2028 yet.
    Carbon::setTestNow('2028-01-02 10:00:00');

    // The bank's date in no month: refused on it, whatever the clerk asks; it is no closed month to post past.
    expect(refusedWith(fn () => FeePayments::record([[$s, 100]], on: '2028-01-01', ref: 'MB-1')))->toBe('received_on|fees.payment.period_missing')
        ->and(refusedWith(fn () => FeePayments::record([[$s, 100]], on: '2028-01-01', ref: 'MB-1', postOnToday: true)))->toBe('received_on|fees.payment.period_missing');

    // The bank's month closed and today's not in the books: refused on the entry date, saying so.
    app(ClosePeriod::class)->handle(FiscalPeriod::query()->where('starts_on', '2026-03-01')->sole());
    expect(refusedWith(fn () => FeePayments::record([[$s, 100]], on: '2026-03-12', ref: 'MB-2', postOnToday: true)))->toBe('entry_date|fees.payment.period_missing')
        ->and(FeePayment::query()->count())->toBe(0);
});
