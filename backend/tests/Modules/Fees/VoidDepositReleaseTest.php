<?php

declare(strict_types=1);

use App\Modules\Fees\Actions\ApproveDepositRelease;
use App\Modules\Fees\Actions\RejectDepositRelease;
use App\Modules\Fees\Actions\ReleaseAllocation;
use App\Modules\Fees\Actions\VoidDepositRelease;
use App\Modules\Fees\Actions\VoidPayment;
use App\Modules\Fees\Actions\VoidRefund;
use App\Modules\Fees\DepositReleaseStatus;
use App\Modules\Fees\Models\FeeAllocation;
use App\Modules\Fees\Models\FeeDepositRelease;
use App\Modules\Fees\Models\FeePayment;
use App\Modules\Fees\Posting\AdvanceApplied;
use App\Modules\Fees\Posting\DepositKept;
use App\Modules\Fees\Posting\DepositRefundPaid;
use App\Modules\Fees\Posting\PaymentRecorded;
use App\Modules\Fees\Queries\DepositsHeld;
use App\Modules\Fees\Queries\Outstanding;
use App\Modules\Fees\RefundStatus;
use App\Modules\Ledger\Contracts\SourceJournals;
use App\Modules\Ledger\Models\FiscalPeriod;
use App\Modules\Ledger\Models\Journal;
use App\Platform\Audit\Models\AuditEvent;
use App\Platform\Authorization\Role;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Support\ActsInSchool;
use Tests\Support\DepositReleases;
use Tests\Support\FeeConcessions;
use Tests\Support\FeeRefunds;
use Tests\Support\Periods;

/*
 * A release of a security deposit voided (pilot plan B2.5; spec 4.1; Review Focus 3; plan ruling R37): one waiting is
 * withdrawn; one approved or paid has every journal it made reversed in one pass (P20 as `refund_voided`, P21 as
 * `kept_voided`) and its "From the security deposit" payment voided with it (P22 and each P8 reversed, its
 * allocations released), so the student holds the whole deposit again and owes what the fees part had paid. The
 * held figure never goes below nothing, in the books and in the subledger alike.
 */

beforeEach(function (): void {
    Carbon::setTestNow('2026-11-15 10:00:00');
});

afterEach(function (): void {
    Carbon::setTestNow();
    ActsInSchool::none();
});

function vdrVoid(FeeDepositRelease $release, string $reason = 'Entered by mistake'): void
{
    app(VoidDepositRelease::class)->handle($release, $reason);
}

/**
 * Each journal of $sourceType's $id, as "event on date".
 *
 * @return list<string>
 */
function vdrEvents(string $sourceType, string $id): array
{
    return array_values(Journal::query()->where('source_type', $sourceType)->where('source_id', $id)->orderBy('source_event')->get()
        ->map(fn (Journal $journal): string => "{$journal->source_event} on {$journal->entry_date->toDateString()}")->all());
}

it('withdraws a waiting release: nothing had posted and the deposit is whole again', function (): void {
    ['student' => $student, 'accountant' => $accountant] = DepositReleases::school();
    $release = DepositReleases::ask($student);
    $journals = DB::table('journals')->count();
    expect(DepositsHeld::available($student)->format())->toBe('Nu. 0.00');

    vdrVoid($release, '  Asked by mistake  ');

    expect([$release->status, $release->void_reason, $release->voided_by_user_id])->toBe([DepositReleaseStatus::Void, 'Asked by mistake', $accountant->id])
        ->and(DB::table('journals')->count())->toBe($journals)
        ->and(DepositsHeld::available($student)->format())->toBe('Nu. 12,500.00')
        ->and(AuditEvent::query()->where('action', 'fees.deposit_release.voided')->sole()->reason)->toBe('Asked by mistake');
    // A void row is frozen.
    expectViolation(fn () => DB::table('fee_deposit_releases')->where('id', $release->id)->update(['reason' => 'Changed']), 'fee_deposit_releases_freeze');
    DepositReleases::assertTied($student);
});

it('voids a paid release that kept damages: P20 is reversed as refund_voided and P21 as kept_voided, two journals, P22 is reversed, the "From the security deposit" payment is void and its allocation released, the charge is owed again, and the student holds Nu. 12,500', function (): void {
    ['school' => $school, 'student' => $student, 'principal' => $principal, 'accountant' => $accountant] = DepositReleases::school();
    $release = DepositReleases::approved($school, $student, $principal, $accountant);
    DepositReleases::markPaid($release);
    $payment = FeePayment::query()->findOrFail($release->fee_payment_id);
    $applied = FeeAllocation::query()->whereIn('fee_payment_line_id', $payment->lines()->select('id'))->sole();
    expect(Outstanding::perStudent()[$student]->format())->toBe('Nu. 10,500.00')
        ->and(DepositsHeld::perStudent())->toBe([]);

    vdrVoid($release);

    expect([$release->status, $release->refund_no, $release->void_reason])->toBe([DepositReleaseStatus::Void, 'RF-2026-000001', 'Entered by mistake'])
        // Two void events on one source (review I1): each journal its own reversal.
        ->and(vdrEvents(DepositRefundPaid::SOURCE_TYPE, $release->id))->toBe(['kept on 2026-11-15', 'kept_voided on 2026-11-15', 'paid on 2026-11-15', 'refund_voided on 2026-11-15'])
        ->and(DepositReleases::journal(DepositRefundPaid::SOURCE_TYPE, $release->id, VoidDepositRelease::REFUND_VOIDED))->toBe([
            ['2400', 'Nu. 0.00', 'Nu. 8,000.00', $student],
            ['1100', 'Nu. 8,000.00', 'Nu. 0.00', null],
        ])
        ->and(DepositReleases::journal(DepositKept::SOURCE_TYPE, $release->id, VoidDepositRelease::KEPT_VOIDED))->toBe([
            ['2400', 'Nu. 0.00', 'Nu. 2,500.00', $student],
            ['4295', 'Nu. 2,500.00', 'Nu. 0.00', null],
        ])
        // P22 reversed as the payment's own, and the P8 of its money on March.
        ->and(DepositReleases::journal(PaymentRecorded::SOURCE_TYPE, $payment->id, VoidPayment::EVENT))->toBe([
            ['2400', 'Nu. 0.00', 'Nu. 2,000.00', $student],
            ['2100', 'Nu. 2,000.00', 'Nu. 0.00', $student],
        ])
        ->and(app(SourceJournals::class)->journal(AdvanceApplied::SOURCE_TYPE, $applied->id, VoidPayment::EVENT))->not->toBeNull()
        ->and($payment->refresh()->voided_at)->not->toBeNull()
        ->and(FeeAllocation::query()->where('releases_allocation_id', $applied->id)->sole()->amount->format())->toBe('Nu. 2,000.00')
        ->and(Outstanding::perStudent()[$student]->format())->toBe('Nu. 12,500.00')
        ->and(DepositsHeld::perStudent()[$student]->format())->toBe('Nu. 12,500.00')
        ->and(DepositsHeld::available($student)->format())->toBe('Nu. 12,500.00')
        ->and(AuditEvent::query()->where('action', 'fees.deposit_release.voided')->sole()->subject_id)->toBe($release->id)
        // The payment's own audit counts its own two reversals (P22 and the P8), and the release's two apart (final
        // review A, m21).
        ->and(AuditEvent::query()->where('action', VoidPayment::AUDIT)->sole()->after)->toMatchArray(['reversed' => 2, 'also_reversed' => 2]);
    DepositReleases::assertTied($student);
});

it('lets the accountant void a paid release on the day it was marked paid, and only the principal on a later day', function (): void {
    ['school' => $school, 'student' => $student, 'principal' => $principal, 'accountant' => $accountant] = DepositReleases::school();
    $release = DepositReleases::approved($school, $student, $principal, $accountant, 12_500, 0, 0);
    DepositReleases::markPaid($release);
    expect(app(VoidDepositRelease::class)->allows($release))->toBeTrue();

    Carbon::setTestNow('2026-11-16 10:00:00');
    expect(app(VoidDepositRelease::class)->allows($release))->toBeFalse()
        ->and(fn () => vdrVoid($release))->toThrow(AuthorizationException::class);
    ActsInSchool::signedIn($school, $principal);
    expect(app(VoidDepositRelease::class)->allows($release))->toBeTrue();
    vdrVoid($release);

    expect([$release->status, $release->voided_by_user_id])->toBe([DepositReleaseStatus::Void, $principal->id])
        ->and(vdrEvents(DepositRefundPaid::SOURCE_TYPE, $release->id))->toBe(['paid on 2026-11-15', 'refund_voided on 2026-11-15'])
        ->and(DepositsHeld::perStudent()[$student]->format())->toBe('Nu. 12,500.00');
    DepositReleases::assertTied($student);
});

it('lets the accountant void an approved, unpaid release on the day it was decided, and only the principal after (B2.5 review F1, ruling C-8)', function (): void {
    ['school' => $school, 'student' => $student, 'principal' => $principal, 'accountant' => $accountant] = DepositReleases::school();
    $release = DepositReleases::approved($school, $student, $principal, $accountant);

    // The day it was decided: the accountant may (as a paid release's same-day rule, D20, the principal may too).
    expect(app(VoidDepositRelease::class)->allows($release))->toBeTrue();
    ActsInSchool::signedIn($school, $principal);
    expect(app(VoidDepositRelease::class)->allows($release))->toBeTrue();
    ActsInSchool::signedIn($school, $accountant);
    vdrVoid($release);

    expect($release->refresh()->status)->toBe(DepositReleaseStatus::Void)
        ->and($release->refund_no)->toBeNull()
        ->and(vdrEvents(DepositKept::SOURCE_TYPE, $release->id))->toBe(['kept on 2026-11-15', 'kept_voided on 2026-11-15'])
        ->and(FeePayment::query()->findOrFail($release->fee_payment_id)->voided_at)->not->toBeNull()
        ->and(DepositsHeld::perStudent()[$student]->format())->toBe('Nu. 12,500.00')
        ->and(Outstanding::perStudent()[$student]->format())->toBe('Nu. 12,500.00');
    DepositReleases::assertTied($student);
});

it('refuses the accountant an approved, unpaid release the day after it was decided, from a stale copy too, and lets the principal void it (B2.5 review F1)', function (): void {
    ['school' => $school, 'student' => $student, 'principal' => $principal, 'accountant' => $accountant] = DepositReleases::school();
    // Read while it waited: the void decides who may from the row as it is under the lock.
    $stale = DepositReleases::ask($student);
    $release = FeeConcessions::decideAs($school, $principal, $accountant, fn (): FeeDepositRelease => app(ApproveDepositRelease::class)->handle(FeeDepositRelease::query()->findOrFail($stale->id)));

    Carbon::setTestNow('2026-11-16 10:00:00');
    expect(app(VoidDepositRelease::class)->allows($release))->toBeFalse()
        ->and(fn () => vdrVoid($release))->toThrow(AuthorizationException::class)
        ->and(fn () => vdrVoid($stale))->toThrow(AuthorizationException::class)
        ->and($release->refresh()->status)->toBe(DepositReleaseStatus::Approved);

    ActsInSchool::signedIn($school, $principal);
    expect(app(VoidDepositRelease::class)->allows($release))->toBeTrue();
    vdrVoid($release);

    expect([$release->status, $release->voided_by_user_id])->toBe([DepositReleaseStatus::Void, $principal->id])
        ->and(DepositsHeld::perStudent()[$student]->format())->toBe('Nu. 12,500.00');
    DepositReleases::assertTied($student);
});

it('refuses the accountant a release the principal approved on an earlier day, even when she marks it paid and voids it on one day, and lets the principal void it (ruling C-15)', function (): void {
    ['school' => $school, 'student' => $student, 'principal' => $principal, 'accountant' => $accountant] = DepositReleases::school();
    // Approved on the 15th; on the 24th the accountant marks the Nu. 8,000 paid and tries to void it that same day.
    $release = DepositReleases::approved($school, $student, $principal, $accountant);
    Carbon::setTestNow('2026-11-24 10:00:00');
    DepositReleases::markPaid($release, on: '2026-11-24');
    $release->refresh();

    expect($release->status)->toBe(DepositReleaseStatus::Paid)
        ->and(app(VoidDepositRelease::class)->allows($release))->toBeFalse()
        ->and(fn () => vdrVoid($release))->toThrow(AuthorizationException::class)
        ->and($release->refresh()->status)->toBe(DepositReleaseStatus::Paid)
        ->and(Outstanding::perStudent()[$student]->format())->toBe('Nu. 10,500.00');

    ActsInSchool::signedIn($school, $principal);
    expect(app(VoidDepositRelease::class)->allows($release))->toBeTrue();
    vdrVoid($release);

    expect([$release->status, $release->voided_by_user_id])->toBe([DepositReleaseStatus::Void, $principal->id])
        ->and(DepositsHeld::perStudent()[$student]->format())->toBe('Nu. 12,500.00');
    DepositReleases::assertTied($student);
});

it('decides who may void a paid release from the row under its lock, not from a stale copy read while it was approved', function (): void {
    ['school' => $school, 'student' => $student, 'principal' => $principal, 'accountant' => $accountant] = DepositReleases::school();
    $release = DepositReleases::approved($school, $student, $principal, $accountant, 12_500, 0, 0);
    $stale = FeeDepositRelease::query()->findOrFail($release->id);
    DepositReleases::markPaid($release);

    // Decided and paid yesterday: the accountant's copy still says approved, and the row under the lock says paid; by
    // either only the principal may void it now (ruling C-15). The row is what is read (final review A, m22: the old
    // comment said the copy alone would let her).
    Carbon::setTestNow('2026-11-16 10:00:00');
    expect(fn () => vdrVoid($stale))->toThrow(AuthorizationException::class)
        ->and($release->refresh()->status)->toBe(DepositReleaseStatus::Paid);
});

it('locks the months of all its reversals in date order before it takes any journal number, across two financial years', function (): void {
    ['school' => $school, 'student' => $student, 'principal' => $principal, 'accountant' => $accountant] = DepositReleases::school();
    Carbon::setTestNow('2026-12-20 10:00:00');
    $release = DepositReleases::approved($school, $student, $principal, $accountant);
    Carbon::setTestNow('2027-01-05 10:00:00');
    DepositReleases::markPaid($release, on: '2027-01-05');
    // Approved on an earlier day: the principal voids it (ruling C-15).
    ActsInSchool::signedIn($school, $principal);

    $seen = [];
    DB::listen(function (QueryExecuted $query) use (&$seen): void {
        if (str_contains($query->sql, 'from "fiscal_periods"') && preg_match('/for share\s*$/', $query->sql) === 1) {
            $bound = $query->bindings[0] ?? '';
            $seen[] = 'month '.substr($bound instanceof DateTimeInterface ? $bound->format('Y-m-d') : (is_string($bound) ? $bound : ''), 0, 10);
        } elseif (preg_match('/for (key share|update)\s*$/', $query->sql, $match) === 1 && preg_match('/from "(\w+)"/', $query->sql, $table) === 1) {
            $seen[] = "{$table[1]} {$match[1]}";
        } elseif (str_contains($query->sql, 'insert into document_counters')) {
            $counter = $query->bindings[2] ?? null;
            $seen[] = 'counter '.(is_string($counter) ? $counter : '?');
        }
    });
    vdrVoid($release);
    $locks = [];
    foreach ($seen as $lock) {
        if (end($locks) !== $lock) {
            $locks[] = $lock;
        }
    }
    $firstNumber = array_search('counter journal', $locks, true);
    expect($firstNumber)->toBeInt();
    $before = array_slice($locks, 0, (int) $firstNumber);

    // Design 5.5: the student, the fee enrolments, the release, the payment; then every month of every reversal, in
    // date order, the old year's before the new (review I7: one pass, not two), and only then journal numbers.
    expect(array_slice($before, 0, 4))->toBe(['students key share', 'fee_enrolments update', 'fee_deposit_releases update', 'fee_payments update'])
        ->and(array_values(array_unique(array_filter($before, fn (string $lock): bool => str_starts_with($lock, 'month ')))))->toBe(['month 2026-12-20', 'month 2027-01-05'])
        ->and(vdrEvents(DepositRefundPaid::SOURCE_TYPE, $release->id))->toBe(['kept on 2026-12-20', 'kept_voided on 2026-12-20', 'paid on 2027-01-05', 'refund_voided on 2027-01-05']);
    // The old year's reversals are numbered in 2026, the new year's in 2027.
    $kept = Journal::query()->where('source_id', $release->id)->where('source_event', VoidDepositRelease::KEPT_VOIDED)->sole();
    $refund = Journal::query()->where('source_id', $release->id)->where('source_event', VoidDepositRelease::REFUND_VOIDED)->sole();
    expect([(string) $kept->journal_no, (string) $refund->journal_no])->each->toMatch('/^JV-20(26|27)-/')
        ->and(str_contains((string) $kept->journal_no, '2026'))->toBeTrue()
        ->and(str_contains((string) $refund->journal_no, '2027'))->toBeTrue();
    DepositReleases::assertTied($student);
});

it('refuses the void while a fee refund holds part of the "From the security deposit" payment', function (): void {
    ['school' => $school, 'student' => $student, 'principal' => $principal, 'accountant' => $accountant] = DepositReleases::school();
    $release = DepositReleases::approved($school, $student, $principal, $accountant);
    $payment = FeePayment::query()->findOrFail($release->fee_payment_id);
    // Its money released from March is advance again on its line, and part of it asked back as a fee refund (R120).
    app(ReleaseAllocation::class)->handle(FeeAllocation::query()->whereIn('fee_payment_line_id', $payment->lines()->select('id'))->sole(), 'Put on the wrong month');
    $refund = FeeRefunds::request($payment->lines()->sole(), 500);
    $journals = DB::table('journals')->count();

    expect(refusedWith(fn () => vdrVoid($release)))->toBe('release|fees.deposit.release.void.refund_held')
        ->and($release->refresh()->status)->toBe(DepositReleaseStatus::Approved)
        ->and(DB::table('journals')->count())->toBe($journals);

    // The fee refund voided first, the release then goes.
    app(VoidRefund::class)->handle($refund, 'Asked by mistake');
    vdrVoid($release);
    expect($release->refresh()->status)->toBe(DepositReleaseStatus::Void)
        ->and($refund->refresh()->status)->toBe(RefundStatus::Void)
        ->and(DepositsHeld::perStudent()[$student]->format())->toBe('Nu. 12,500.00');
    DepositReleases::assertTied($student);
});

it('lands each reversal on its original day while that month is open, and on today when it is closed', function (): void {
    ['school' => $school, 'student' => $student, 'principal' => $principal, 'accountant' => $accountant] = DepositReleases::school();
    // Approved on 15 March (P21, P22 and the P8 on March), paid on 10 November (P20).
    Carbon::setTestNow('2026-03-15 10:00:00');
    $release = DepositReleases::approved($school, $student, $principal, $accountant);
    Carbon::setTestNow('2026-11-15 10:00:00');
    DepositReleases::markPaid($release, on: '2026-11-10');
    Periods::close(FiscalPeriod::query()->where('starts_on', '2026-03-01')->sole());
    // Approved in March: the principal voids it (ruling C-15).
    ActsInSchool::signedIn($school, $principal);

    vdrVoid($release);

    $payment = FeePayment::query()->findOrFail($release->fee_payment_id);
    $applied = FeeAllocation::query()->whereIn('fee_payment_line_id', $payment->lines()->select('id'))->whereNull('releases_allocation_id')->sole();
    expect(vdrEvents(DepositRefundPaid::SOURCE_TYPE, $release->id))->toBe(['kept on 2026-03-15', 'kept_voided on 2026-11-15', 'paid on 2026-11-10', 'refund_voided on 2026-11-10'])
        ->and(vdrEvents(PaymentRecorded::SOURCE_TYPE, $payment->id))->toBe(['recorded on 2026-03-15', 'voided on 2026-11-15'])
        ->and(vdrEvents(AdvanceApplied::SOURCE_TYPE, $applied->id))->toBe(['applied on 2026-03-15', 'voided on 2026-11-15'])
        // The release made by the void is dated as the reversal of the journal that made the allocation.
        ->and(FeeAllocation::query()->where('releases_allocation_id', $applied->id)->sole()->allocated_on->toDateString())->toBe('2026-11-15');
    DepositReleases::assertTied($student);
});

it('refuses a second void, a rejected release and a blank reason, and a facilitator at any time', function (): void {
    ['school' => $school, 'student' => $student, 'principal' => $principal, 'accountant' => $accountant] = DepositReleases::school();
    $rejected = DepositReleases::ask($student);
    FeeConcessions::decideAs($school, $principal, $accountant, fn () => app(RejectDepositRelease::class)->handle($rejected, 'Not assessed'));
    $release = DepositReleases::approved($school, $student, $principal, $accountant);

    expect(refusedWith(fn () => vdrVoid($release, '   ')))->toBe('reason|fees.deposit.release.void.reason_required')
        ->and(refusedWith(fn () => vdrVoid($rejected)))->toBe('release|fees.deposit.release.void.rejected');
    vdrVoid($release);
    $journals = DB::table('journals')->count();
    expect(refusedWith(fn () => vdrVoid(FeeDepositRelease::query()->findOrFail($release->id))))->toBe('release|fees.deposit.release.void.already_voided')
        ->and(DB::table('journals')->count())->toBe($journals);

    $waiting = DepositReleases::ask($student, 1_000, 0, 0);
    ActsInSchool::signedIn($school, ActsInSchool::userWithRole($school, Role::Facilitator));
    expect(fn () => vdrVoid($waiting))->toThrow(AuthorizationException::class)
        ->and(app(VoidDepositRelease::class)->allows($waiting))->toBeFalse()
        ->and($waiting->refresh()->status)->toBe(DepositReleaseStatus::Requested);
});

it('answers an approver who retries a void with "voided already", from a fresh copy and a stale one, and a rejected release with its own refusal, before any permission is asked (ruling C-9)', function (): void {
    ['school' => $school, 'student' => $student, 'principal' => $principal, 'accountant' => $accountant] = DepositReleases::school();
    $rejected = DepositReleases::ask($student, 1_000, 0, 0);
    FeeConcessions::decideAs($school, $principal, $accountant, fn () => app(RejectDepositRelease::class)->handle($rejected, 'Not assessed'));
    $release = DepositReleases::approved($school, $student, $principal, $accountant, 12_500, 0, 0);
    DepositReleases::markPaid($release);
    $stale = FeeDepositRelease::query()->findOrFail($release->id);

    // A later day: only the principal may void the paid release, and does.
    Carbon::setTestNow('2026-11-16 10:00:00');
    ActsInSchool::signedIn($school, $principal);
    vdrVoid($release);
    $journals = DB::table('journals')->count();

    // The retry, from the copy the screen held (paid) and from a fresh one (void): "voided already", not a refusal
    // of fees.deposit.record, which a void release would otherwise be asked for.
    expect(refusedWith(fn () => vdrVoid($stale)))->toBe('release|fees.deposit.release.void.already_voided')
        ->and(refusedWith(fn () => vdrVoid(FeeDepositRelease::query()->findOrFail($release->id))))->toBe('release|fees.deposit.release.void.already_voided')
        ->and(refusedWith(fn () => vdrVoid($rejected->refresh())))->toBe('release|fees.deposit.release.void.rejected')
        ->and(DB::table('journals')->count())->toBe($journals);

    // Who may void is unchanged: one with neither void permission is refused before anything, on any release.
    ActsInSchool::signedIn($school, ActsInSchool::userWithRole($school, Role::Facilitator));
    expect(fn () => vdrVoid($release))->toThrow(AuthorizationException::class)
        ->and(fn () => vdrVoid($rejected))->toThrow(AuthorizationException::class);
});

it('keeps the three ties at nothing after the void', function (): void {
    ['school' => $school, 'student' => $student, 'principal' => $principal, 'accountant' => $accountant] = DepositReleases::school();
    $first = DepositReleases::approved($school, $student, $principal, $accountant, 0, 2_500, 0);
    DepositReleases::assertTied($student);
    vdrVoid($first);
    DepositReleases::assertTied($student);
    $second = DepositReleases::approved($school, $student, $principal, $accountant, 500, 2_000, 10_000);
    DepositReleases::assertTied($student);
    DepositReleases::markPaid($second);
    DepositReleases::assertTied($student);
    vdrVoid($second);
    DepositReleases::assertTied($student);
    expect(Outstanding::perStudent()[$student]->format())->toBe('Nu. 12,500.00')
        ->and(DepositsHeld::perStudent()[$student]->format())->toBe('Nu. 12,500.00')
        ->and(Outstanding::advancePerStudent())->toBe([]);
});

it('reads the day a release was decided, not the day it was asked: asked on 14 November, approved on the 15th, the accountant may void it on the 15th and not on the 16th (final review A, m26)', function (): void {
    ['school' => $school, 'student' => $student, 'principal' => $principal, 'accountant' => $accountant] = DepositReleases::school();
    Carbon::setTestNow('2026-11-14 10:00:00');
    $asked = DepositReleases::ask($student);

    Carbon::setTestNow('2026-11-15 10:00:00');
    $release = FeeConcessions::decideAs($school, $principal, $accountant, fn (): FeeDepositRelease => app(ApproveDepositRelease::class)->handle(FeeDepositRelease::query()->findOrFail($asked->id)));
    expect([$release->requested_on->toDateString(), $release->decided_at?->toDateString()])->toBe(['2026-11-14', '2026-11-15'])
        ->and(app(VoidDepositRelease::class)->allows($release))->toBeTrue();

    Carbon::setTestNow('2026-11-16 10:00:00');
    expect(app(VoidDepositRelease::class)->allows($release))->toBeFalse();
});
