<?php

declare(strict_types=1);

use App\Modules\Fees\Actions\ApplyAdvance;
use App\Modules\Fees\Actions\ReleaseAllocation;
use App\Modules\Fees\Actions\VoidPayment;
use App\Modules\Fees\Models\FeeAllocation;
use App\Modules\Fees\Models\FeeCharge;
use App\Modules\Fees\Queries\Outstanding;
use App\Modules\Ledger\Contracts\PartyBalances;
use App\Modules\Ledger\Contracts\PartyKind;
use App\Modules\Ledger\Contracts\SourceJournals;
use App\Platform\Audit\Models\AuditEvent;
use App\Platform\Authorization\AccessContext;
use App\Platform\Authorization\Role;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Tests\Support\ActsInSchool;
use Tests\Support\FeePayments;
use Tests\Support\LockOrder;

/*
 * Releasing one allocation of a standing payment back to the student's advance (design 3.6, 4.4 P9): C10a's cancel
 * of a paid charge uses it. A releasing row (insert-only, once and whole) takes the allocation out of force, and P9
 * moves the money from receivable back to advance, dated today. Its caller checks the permission; a user must be
 * signed in, since the row names who released it.
 */

beforeEach(function (): void {
    Carbon::setTestNow('2026-11-15 10:00:00');
});

afterEach(function (): void {
    Carbon::setTestNow();
    ActsInSchool::none();
});

it('releases an allocation to advance and posts P9', function (): void {
    ['pema' => $pema, 'accountant' => $accountant] = FeePayments::school();
    FeePayments::record([[$pema->student_id, 14_000]]);
    $allocation = FeeAllocation::query()->sole();
    $march = FeeCharge::query()->sole();

    app(ReleaseAllocation::class)->handle($allocation, ' March was cancelled ');

    $release = FeeAllocation::query()->whereNotNull('releases_allocation_id')->sole();
    $journal = app(SourceJournals::class)->journal('fees.allocation', $release->id, 'released');
    $balances = app(PartyBalances::class);
    expect([$release->releases_allocation_id, $release->fee_charge_id, $release->fee_payment_line_id, $release->amount->format(), $release->allocated_on->toDateString(), $release->at_receipt, $release->by_user_id])
        ->toBe([$allocation->id, $march->id, $allocation->fee_payment_line_id, 'Nu. 14,000.00', '2026-11-15', false, $accountant->id])
        ->and($journal?->entryDate->toDateString())->toBe('2026-11-15')
        ->and(Outstanding::of([$march])[$march->id]->format())->toBe('Nu. 14,000.00')
        ->and(Outstanding::advancePerStudent()[$pema->student_id]->format())->toBe('Nu. 14,000.00')
        ->and($balances->balance('fees.receivable', PartyKind::Student, $pema->student_id)->format())->toBe('Nu. 14,000.00')
        ->and($balances->balance('fees.advance', PartyKind::Student, $pema->student_id)->format())->toBe('Nu. 14,000.00');

    $event = AuditEvent::query()->where('action', ReleaseAllocation::AUDIT)->sole();
    expect($event->subject_id)->toBe($allocation->id)
        ->and($event->reason)->toBe('March was cancelled')
        ->and($event->after)->toMatchArray(['release_id' => $release->id, 'amount' => 1_400_000]);

    // The money released is advance again: applied, it settles March once more.
    expect(app(ApplyAdvance::class)->handle($pema->student_id, CarbonImmutable::parse('2026-11-15')))->toBe(1)
        ->and(Outstanding::of([$march])[$march->id]->format())->toBe('Nu. 0.00');
});

it('refuses what is not in force, a voided payment\'s, and a blank reason', function (): void {
    ['pema' => $pema] = FeePayments::school();
    $payment = FeePayments::record([[$pema->student_id, 14_000]]);
    $allocation = FeeAllocation::query()->sole();

    $refusal = fn (FeeAllocation $allocation, string $reason = 'Cancelled'): ?string => refusedWith(fn () => app(ReleaseAllocation::class)->handle($allocation, $reason));

    expect($refusal($allocation, '  '))->toBe('reason|fees.allocation.release.reason_required')
        // As long as any other reason may be, and no longer (phase C review M15).
        ->and($refusal($allocation, str_repeat('x', 256)))->toBe('reason|fees.allocation.release.reason_required');
    app(ReleaseAllocation::class)->handle($allocation, 'Cancelled');
    $release = FeeAllocation::query()->whereNotNull('releases_allocation_id')->sole();
    expect($refusal($allocation))->toBe('allocation|fees.allocation.release.not_in_force')
        ->and($refusal($release))->toBe('allocation|fees.allocation.release.not_in_force');

    // After a void, the payment's allocations are its void's: none is released on its own.
    app(ApplyAdvance::class)->handle($pema->student_id, CarbonImmutable::parse('2026-11-15'));
    $applied = FeeAllocation::query()->where('at_receipt', false)->whereNull('releases_allocation_id')->sole();
    app(VoidPayment::class)->handle($payment, 'Entered twice');
    expect($refusal($applied->refresh()))->toBe('allocation|fees.allocation.release.payment_voided')
        ->and(FeeAllocation::query()->whereNotNull('releases_allocation_id')->count())->toBe(2);
});

it('needs someone signed in', function (): void {
    ['pema' => $pema] = FeePayments::school();
    FeePayments::record([[$pema->student_id, 14_000]]);
    $allocation = FeeAllocation::query()->sole();

    // A job or the console: nobody signed in, and no access bound.
    Auth::guard('web')->forgetUser();
    app()->forgetInstance(AccessContext::class);
    expect(fn () => app(ReleaseAllocation::class)->handle($allocation, 'Cancelled'))->toThrow(AuthorizationException::class)
        ->and(FeeAllocation::query()->count())->toBe(1);
});

it('takes its locks in the plan\'s order', function (): void {
    ['pema' => $pema] = FeePayments::school();
    FeePayments::record([[$pema->student_id, 14_000]]);
    $allocation = FeeAllocation::query()->sole();

    $locks = LockOrder::record(fn () => app(ReleaseAllocation::class)->handle($allocation, 'Cancelled'));

    // Design 5.5: the student, every fee enrolment, the payment (step 6: the line-usage trigger locks it), the month.
    expect(array_slice($locks, 0, 4))->toBe(['students key share', 'fee_enrolments update', 'fee_payments update', 'fiscal_periods share']);
});

it('needs fees.charge.adjust or fees.cancellation.approve of its own', function (): void {
    ['school' => $school, 'pema' => $pema] = FeePayments::school();
    FeePayments::record([[$pema->student_id, 14_000]]);
    $allocation = FeeAllocation::query()->sole();

    // Support (Review Focus 9), the school admin and a facilitator: none may move a paid charge back to owed.
    ActsInSchool::none();
    ActsInSchool::asSupport($school);
    expect(fn () => app(ReleaseAllocation::class)->handle($allocation, 'Cancelled'))->toThrow(AuthorizationException::class);
    foreach ([Role::SchoolAdmin, Role::Facilitator] as $role) {
        ActsInSchool::none();
        ActsInSchool::signedIn($school, ActsInSchool::userWithRole($school, $role));
        expect(fn () => app(ReleaseAllocation::class)->handle($allocation, 'Cancelled'))->toThrow(AuthorizationException::class);
    }
    expect(FeeAllocation::query()->count())->toBe(1);

    // The principal, who approves a cancellation (C10a), may.
    ActsInSchool::signedIn($school, ActsInSchool::userWithRole($school, Role::Principal));
    app(ReleaseAllocation::class)->handle($allocation, 'Cancelled');
    expect(FeeAllocation::query()->count())->toBe(2);
});

it('checks its own permission in the locked step a caller runs (C10a N1)', function (): void {
    ['school' => $school, 'pema' => $pema] = FeePayments::school();
    FeePayments::record([[$pema->student_id, 14_000]]);
    $allocation = FeeAllocation::query()->sole();
    $line = $allocation->line()->firstOrFail();

    // release() is public and needs only a transaction: it asks for fees.charge.adjust or fees.cancellation.approve
    // itself, so a later caller that forgets to check cannot move a paid charge back to owed.
    $facilitator = ActsInSchool::userWithRole($school, Role::Facilitator);
    ActsInSchool::signedIn($school, $facilitator);
    expect(fn () => DB::transaction(fn () => app(ReleaseAllocation::class)->release($allocation, $line, $allocation->charge, CarbonImmutable::parse('2026-11-15'), $facilitator->id, 'Cancelled')))
        ->toThrow(AuthorizationException::class)
        ->and(FeeAllocation::query()->count())->toBe(1);
});
